<?php

namespace Miraheze\RequestCustomDomain\HookHandlers;

use MediaWiki\Installer\Hook\LoadExtensionSchemaUpdatesHook;
use Miraheze\RequestCustomDomain\Maintenance\MigrateLogParams;

class Installer implements LoadExtensionSchemaUpdatesHook {

	/** @inheritDoc */
	public function onLoadExtensionSchemaUpdates( $updater ) {
		$dbType = $updater->getDB()->getType();
		$dir = __DIR__ . '/../../sql';

		$updater->addExtensionUpdateOnVirtualDomain( [
			'virtual-requestcustomdomain',
			'addTable',
			'customdomain_requests',
			"$dir/$dbType/tables-generated.sql",
			true,
		] );

		$updater->addExtensionUpdateOnVirtualDomain( [
			'virtual-requestcustomdomain',
			'addField',
			'customdomain_requests',
			'request_type',
			"$dir/$dbType/patch-customdomain_requests-add-request_type.sql",
			true,
		] );

		$updater->addPostDatabaseUpdateMaintenance( MigrateLogParams::class );
	}
}
