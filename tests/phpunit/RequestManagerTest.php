<?php

namespace Miraheze\RequestCustomDomain\Tests;

use MediaWiki\Context\RequestContext;
use MediaWiki\Logging\LogEntryBase;
use MediaWiki\MainConfigNames;
use MediaWikiIntegrationTestCase;
use Miraheze\CreateWiki\Redirects\RedirectType;
use Miraheze\CreateWiki\Services\RedirectManager;
use Miraheze\ManageWiki\Helpers\Factories\ModuleFactory;
use Miraheze\ManageWiki\ICoreModule;
use Miraheze\RequestCustomDomain\RequestManager;
use Miraheze\RequestCustomDomain\RequestType;
use StatusValue;
use stdClass;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @group RequestCustomDomain
 * @group Database
 * @group Medium
 * @coversDefaultClass \Miraheze\RequestCustomDomain\RequestManager
 */
class RequestManagerTest extends MediaWikiIntegrationTestCase {

	public function addDBDataOnce(): void {
		$this->setMwGlobals( MainConfigNames::VirtualDomainsMapping, [
			'virtual-requestcustomdomain' => [ 'db' => 'wikidb' ],
		] );

		ConvertibleTimestamp::setFakeTime( ConvertibleTimestamp::now() );

		$connectionProvider = $this->getServiceContainer()->getConnectionProvider();
		$dbw = $connectionProvider->getPrimaryDatabase( 'virtual-requestcustomdomain' );

		$dbw->newInsertQueryBuilder()
			->insertInto( 'customdomain_requests' )
			->ignore()
			->row( [
				'request_customdomain' => 'https://requestcustomdomaintest.com',
				'request_target' => 'requestcustomdomaintest',
				'request_reason' => 'test',
				'request_status' => 'pending',
				'request_actor' => $this->getTestUser()->getUser()->getActorId(),
				'request_timestamp' => $this->db->timestamp(),
			] )
			->caller( __METHOD__ )
			->execute();
	}

	private function getRequestManager( int $id ): RequestManager {
		$manager = $this->getServiceContainer()->getService( 'RequestCustomDomainManager' );
		'@phan-var RequestManager $manager';
		$manager->loadFromID( $id );
		return $manager;
	}

	/**
	 * @covers ::__construct
	 */
	public function testConstructor(): void {
		$manager = $this->getServiceContainer()->getService( 'RequestCustomDomainManager' );
		$this->assertInstanceOf( RequestManager::class, $manager );
	}

	/**
	 * @covers ::loadFromID
	 */
	public function testLoadFromID(): void {
		$manager = $this->getRequestManager( id: 1 );
		$this->assertInstanceOf( RequestManager::class, $manager );
	}

	/**
	 * @covers ::exists
	 */
	public function testExists(): void {
		$manager = $this->getRequestManager( id: 1 );
		$this->assertTrue( $manager->exists() );

		$manager = $this->getRequestManager( id: 2 );
		$this->assertFalse( $manager->exists() );
	}

	private function getManagerForApply(
		RequestType $type,
		?ModuleFactory $moduleFactory,
		?RedirectManager $redirectManager
	): RequestManager {
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'customdomain_requests' )
			->set( [
				'request_customdomain' => 'https://Old.example.net',
				'request_type' => $type->value,
			] )
			->where( [ 'request_id' => 1 ] )
			->caller( __METHOD__ )
			->execute();

		$services = $this->getServiceContainer();
		$manager = new RequestManager(
			$services->getActorStoreFactory(),
			$services->getConnectionProvider(),
			$services->getJobQueueGroupFactory(),
			$services->getRepoGroup(),
			RequestContext::getMain(),
			$services->getUserFactory(),
			$services->getUserGroupManagerFactory(),
			$moduleFactory,
			$redirectManager
		);

		$manager->loadFromID( 1 );
		return $manager;
	}

	/**
	 * @covers ::apply
	 * @covers ::canRedirect
	 * @covers ::getHostname
	 * @covers ::getType
	 */
	public function testApplyRedirect(): void {
		$this->markTestSkippedIfExtensionNotLoaded( 'CreateWiki' );
		$this->markTestSkippedIfExtensionNotLoaded( 'ManageWiki' );

		$user = $this->getTestUser()->getUser();
		$redirectManager = $this->createMock( RedirectManager::class );
		$redirectManager->expects( $this->once() )->method( 'add' )->with(
			'old.example.net', '', 'requestcustomdomaintest', RedirectType::Manual, 'infinity',
			$user->getName(), '[[Special:RequestCustomDomainQueue/1|Requested]]'
		)->willReturn( StatusValue::newGood() );

		$moduleFactory = $this->createNoOpMock( ModuleFactory::class );
		$manager = $this->getManagerForApply( RequestType::Redirect, $moduleFactory, $redirectManager );
		$this->assertTrue( $manager->canRedirect() );
		$this->assertStatusGood( $manager->apply( $user ) );
	}

	/**
	 * @covers ::apply
	 */
	public function testApplyRedirectWithoutCreateWiki(): void {
		$manager = $this->getManagerForApply( RequestType::Redirect, null, null );
		$this->assertFalse( $manager->canRedirect() );
		$this->assertStatusError(
			'requestcustomdomain-redirects-unavailable', $manager->apply( $this->getTestUser()->getUser() )
		);
	}

	/**
	 * @covers ::apply
	 */
	public function testApplyDomainInUse(): void {
		$this->markTestSkippedIfExtensionNotLoaded( 'CreateWiki' );
		$this->markTestSkippedIfExtensionNotLoaded( 'ManageWiki' );

		$redirectManager = $this->createMock( RedirectManager::class );
		$redirectManager->method( 'getWikiUsingDomain' )->willReturn( 'othertest' );
		$redirectManager->expects( $this->never() )->method( 'remove' );

		$moduleFactory = $this->createNoOpMock( ModuleFactory::class );
		$manager = $this->getManagerForApply( RequestType::Domain, $moduleFactory, $redirectManager );
		$this->assertStatusError(
			'requestcustomdomain-domain-in-use', $manager->apply( $this->getTestUser()->getUser() )
		);
	}

	/**
	 * @covers ::apply
	 * @covers ::logToManageWiki
	 */
	public function testApplyDomain(): void {
		$this->markTestSkippedIfExtensionNotLoaded( 'CreateWiki' );
		$this->markTestSkippedIfExtensionNotLoaded( 'ManageWiki' );

		$redirectManager = $this->createMock( RedirectManager::class );
		$redirectManager->method( 'getWikiUsingDomain' )->willReturn( null );
		$redirectManager->method( 'get' )->willReturn( (object)[ 'cr_source' => 'old.example.net' ] );
		$redirectManager->expects( $this->never() )->method( 'add' );
		$redirectManager->expects( $this->once() )->method( 'remove' )
			->willReturn( StatusValue::newGood() );

		$core = $this->createMock( ICoreModule::class );
		$core->expects( $this->once() )->method( 'setServerName' )->with( 'https://old.example.net' );
		$core->expects( $this->once() )->method( 'commit' );

		$moduleFactory = $this->createMock( ModuleFactory::class );
		$moduleFactory->method( 'core' )->with( 'requestcustomdomaintest' )->willReturn( $core );

		$manager = $this->getManagerForApply( RequestType::Domain, $moduleFactory, $redirectManager );
		$this->assertStatusGood( $manager->apply( $this->getTestUser()->getUser() ) );
	}

	/**
	 * @covers ::logStatusUpdate
	 */
	public function testLogStoresRequestDataInsteadOfRenderedText(): void {
		$manager = $this->getRequestManager( id: 1 );
		$manager->logStatusUpdate( 'Done', 'complete', $this->getTestUser()->getUser() );

		$rows = $this->getDb()->newSelectQueryBuilder()
			->select( [ 'log_action', 'log_params' ] )
			->from( 'logging' )
			->where( [ 'log_type' => 'requestcustomdomain' ] )
			->caller( __METHOD__ )
			->fetchResultSet();

		$params = [];
		foreach ( $rows as $row ) {
			'@phan-var stdClass $row';
			// @phan-suppress-next-line SecurityCheck-PHPSerializeInjection Classes are not allowed
			$params[$row->log_action] = LogEntryBase::extractParams( $row->log_params );
		}

		$this->assertSame( [
			'4:request-link:requestID' => 1,
			'5:request-status:requestStatus' => 'complete',
		], $params['statusupdate'] );
	}
}
