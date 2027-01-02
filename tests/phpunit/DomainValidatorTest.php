<?php

namespace Miraheze\RequestCustomDomain\Tests;

use Generator;
use MediaWiki\Config\HashConfig;
use MediaWiki\Context\RequestContext;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestCustomDomain\DomainValidator;

/**
 * @group RequestCustomDomain
 * @coversDefaultClass \Miraheze\RequestCustomDomain\DomainValidator
 */
class DomainValidatorTest extends MediaWikiIntegrationTestCase {

	/**
	 * @covers ::__construct
	 * @covers ::validate
	 * @dataProvider provideDomains
	 */
	public function testValidate( ?string $customDomain, ?string $error ): void {
		$validator = new DomainValidator(
			new HashConfig( [ 'RequestCustomDomainDisallowedDomains' => [ 'example.org' ] ] ),
			RequestContext::getMain()
		);

		$result = $validator->validate( $customDomain );
		$this->assertSame( $error, $result === true ? null : $result->getKey() );
	}

	public static function provideDomains(): Generator {
		yield 'valid' => [ 'https://wiki.example.com', null ];
		yield 'null' => [ null, 'requestcustomdomain-customdomain-not-a-url' ];
		yield 'empty' => [ '', 'requestcustomdomain-customdomain-not-a-url' ];
		yield 'no protocol' => [ 'example.com', 'requestcustomdomain-customdomain-protocol-not-https' ];
		yield 'http' => [ 'http://example.com', 'requestcustomdomain-customdomain-protocol-not-https' ];
		yield 'no hostname' => [ 'https:example.com', 'requestcustomdomain-customdomain-no-hostname' ];
		yield 'path' => [ 'https://example.com/wiki', 'requestcustomdomain-customdomain-unneeded-component' ];
		yield 'port' => [ 'https://example.com:8080', 'requestcustomdomain-customdomain-unneeded-component' ];
		yield 'disallowed' => [ 'https://wiki.Example.org', 'requestcustomdomain-customdomain-disallowed' ];
	}
}
