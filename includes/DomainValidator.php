<?php

namespace Miraheze\RequestCustomDomain;

use MediaWiki\Config\Config;
use MediaWiki\Language\MessageLocalizer;
use MediaWiki\Message\Message;

class DomainValidator {

	private const array UNNEEDED_COMPONENTS = [
		'port',
		'user',
		'pass',
		'path',
		'query',
		'fragment',
	];

	public function __construct(
		private readonly Config $config,
		private readonly MessageLocalizer $messageLocalizer,
	) {
	}

	public function validate( ?string $customDomain ): Message|true {
		$parsedURL = $customDomain ? parse_url( $customDomain ) : false;
		if ( !$parsedURL ) {
			return $this->messageLocalizer->msg( 'requestcustomdomain-customdomain-not-a-url' );
		}

		if ( ( $parsedURL['scheme'] ?? '' ) !== 'https' ) {
			return $this->messageLocalizer->msg( 'requestcustomdomain-customdomain-protocol-not-https' );
		}

		if ( !isset( $parsedURL['host'] ) ) {
			return $this->messageLocalizer->msg( 'requestcustomdomain-customdomain-no-hostname' );
		}

		foreach ( self::UNNEEDED_COMPONENTS as $component ) {
			if ( array_key_exists( $component, $parsedURL ) ) {
				return $this->messageLocalizer->msg( 'requestcustomdomain-customdomain-unneeded-component' );
			}
		}

		$hostname = strtolower( $parsedURL['host'] );
		foreach ( $this->config->get( 'RequestCustomDomainDisallowedDomains' ) as $disallowed ) {
			if ( str_ends_with( $hostname, $disallowed ) ) {
				return $this->messageLocalizer->msg( 'requestcustomdomain-customdomain-disallowed' );
			}
		}

		return true;
	}
}
