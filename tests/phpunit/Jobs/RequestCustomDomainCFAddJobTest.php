<?php

namespace Miraheze\RequestCustomDomain\Tests\Jobs;

use MediaWiki\Config\HashConfig;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\MainConfigNames;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestCustomDomain\Jobs\RequestCustomDomainCFAddJob;
use Miraheze\RequestCustomDomain\RequestManager;
use Miraheze\RequestCustomDomain\RequestType;
use Psr\Log\NullLogger;
use StatusValue;
use Wikimedia\Http\MultiHttpClient;

/**
 * @group RequestCustomDomain
 * @group Database
 * @coversDefaultClass \Miraheze\RequestCustomDomain\Jobs\RequestCustomDomainCFAddJob
 */
class RequestCustomDomainCFAddJobTest extends MediaWikiIntegrationTestCase {

	/** @var string[] */
	private array $statuses = [];

	/** @var string[] */
	private array $comments = [];

	/** @var string[] */
	private array $requests = [];

	private function runJob( bool $fromForm, array $responses, ?StatusValue $applyStatus ): void {
		$manager = $this->createMock( RequestManager::class );
		$manager->method( 'getUserGroupsFromTarget' )->willReturn( [ 'bureaucrat' ] );
		$manager->method( 'getCustomDomain' )->willReturn( 'https://old.example.net' );
		$manager->method( 'getType' )->willReturn( RequestType::Redirect );
		$manager->method( 'setStatus' )->willReturnCallback( function ( string $status ): void {
			$this->statuses[] = $status;
		} );
		$manager->method( 'addComment' )->willReturnCallback( function ( string $comment ): void {
			$this->comments[] = $comment;
		} );

		$apply = $manager->expects( $applyStatus ? $this->once() : $this->never() )->method( 'apply' );
		if ( $applyStatus ) {
			$apply->willReturn( $applyStatus );
		}

		$client = $this->createMock( MultiHttpClient::class );
		$client->method( 'run' )->willReturnCallback(
			function ( array $request ) use ( &$responses ): array {
				$this->requests[] = $request['method'] . ' ' . $request['url'];
				[ $code, $body ] = array_shift( $responses );
				return [ 'code' => $code, 'body' => json_encode( $body ) ];
			}
		);

		$httpRequestFactory = $this->createMock( HttpRequestFactory::class );
		$httpRequestFactory->method( 'createMultiClient' )->willReturn( $client );

		$job = new RequestCustomDomainCFAddJob(
			[
				'id' => 1,
				'fromForm' => $fromForm,
			],
			$httpRequestFactory,
			new HashConfig( [
				MainConfigNames::HTTPProxy => '',
				'RequestCustomDomainCloudflareConfig' => [
					'apikey' => 'key',
					'zoneid' => 'zone',
				],
			] ),
			new NullLogger(),
			$manager
		);

		$this->assertTrue( $job->run() );
		$this->assertSame( [], $responses );
	}

	private static function getExisting( string $status ): array {
		return [ 200, [
			'result' => [
				[
					'id' => 'other',
					'hostname' => 'www.old.example.net',
					'status' => 'active',
				],
				[
					'id' => 'hostname',
					'hostname' => 'old.example.net',
					'status' => $status,
				],
			],
			'errors' => [],
		] ];
	}

	/**
	 * A domain that is already active does not prove that the requester has anything to do with it.
	 *
	 * @covers ::getExistingHostname
	 * @covers ::run
	 */
	public function testExistingNeedsReview(): void {
		$this->runJob( fromForm: true, responses: [ self::getExisting( 'active' ) ], applyStatus: null );
		$this->assertSame( [ 'inprogress', 'pending' ], $this->statuses );
		$this->assertStringContainsString( 'already set up in Cloudflare', $this->comments[0] );
		$this->assertCount( 1, $this->requests );
	}

	/**
	 * @covers ::handleOutcome
	 * @covers ::queryCloudflare
	 * @covers ::run
	 */
	public function testExistingFromQueue(): void {
		$this->runJob(
			fromForm: false,
			responses: [ self::getExisting( 'active' ) ],
			applyStatus: StatusValue::newGood()
		);

		$this->assertSame( [ 'inprogress', 'complete' ], $this->statuses );
		$this->assertStringContainsString( 'now redirects to this wiki', $this->comments[0] );
	}

	/**
	 * @covers ::handleOutcome
	 */
	public function testApplyFails(): void {
		$this->runJob(
			fromForm: false,
			responses: [ self::getExisting( 'active' ) ],
			applyStatus: StatusValue::newFatal( 'requestcustomdomain-domain-in-use', 'otherwiki' )
		);

		$this->assertSame( [ 'inprogress', 'pending' ], $this->statuses );
		$this->assertStringContainsString( 'otherwiki', $this->comments[0] );
	}

	/**
	 * @covers ::queryCloudflare
	 */
	public function testPendingIsCheckedAgain(): void {
		$error = [ 400, [
			'result' => null,
			'errors' => [ [ 'message' => 'Something is wrong' ] ],
		] ];

		$this->runJob(
			fromForm: false,
			responses: [ self::getExisting( 'pending' ), $error ],
			applyStatus: null
		);

		$this->assertStringStartsWith( 'PATCH ', $this->requests[1] );
		$this->assertStringEndsWith( '/custom_hostnames/hostname', $this->requests[1] );
		$this->assertSame( [ 'inprogress', 'pending' ], $this->statuses );
		$this->assertStringContainsString( 'Something is wrong', $this->comments[0] );
	}

	/**
	 * @covers ::queryCloudflare
	 */
	public function testNewDomain(): void {
		$error = [ 400, [
			'result' => null,
			'errors' => [ [ 'message' => 'Something is wrong' ] ],
		] ];

		$this->runJob(
			fromForm: true,
			responses: [ [ 200, [ 'result' => [], 'errors' => [] ] ], $error ],
			applyStatus: null
		);

		$this->assertStringStartsWith( 'POST ', $this->requests[1] );
		$this->assertStringEndsWith( '/custom_hostnames', $this->requests[1] );
	}
}
