<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Maintenance;

use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use ProfessionalWiki\NeoWiki\Media\ManagedMediaApiClient;
use ProfessionalWiki\NeoWiki\Media\ManagedMediaIndex;
use ProfessionalWiki\NeoWiki\Media\ManagedMediaRecords;

$basePath = getenv( 'MW_INSTALL_PATH' ) !== false ? getenv( 'MW_INSTALL_PATH' ) : __DIR__ . '/../../..';

require_once $basePath . '/maintenance/Maintenance.php';

class RebuildManagedMediaIndex extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'NeoWiki' );
		$this->addDescription(
			'Rebuilds the local managed-media lookup index from the protected private-wiki managed-file records.'
		);
	}

	public function execute(): void {
		$endpoint = getenv( 'NEOWIKI_METADATA_API_URL' );
		$username = getenv( 'NEOWIKI_METADATA_SERVICE_USERNAME' );
		$password = getenv( 'NEOWIKI_METADATA_SERVICE_PASSWORD' );
		if ( !$endpoint || !$username || !$password ) {
			$this->fatalError(
				'Set NEOWIKI_METADATA_API_URL, NEOWIKI_METADATA_SERVICE_USERNAME, and ' .
				'NEOWIKI_METADATA_SERVICE_PASSWORD for the read-only metadata BotPassword.'
			);
		}

		$db = $this->getDB( DB_PRIMARY );
		if ( !$db->tableExists( ManagedMediaIndex::TABLE, __METHOD__ ) ) {
			$this->fatalError( 'The NeoWiki managed-media index table does not exist; run update.php first.' );
		}

		$services = MediaWikiServices::getInstance();
		$client = new ManagedMediaApiClient( $endpoint, $services->getHttpRequestFactory() );
		$client->login( $username, $password );
		$records = ManagedMediaRecords::fromApi( [ $client, 'request' ] );

		( new ManagedMediaIndex( $db ) )->rebuild( $records );
		$this->output( 'Rebuilt the NeoWiki managed-media index with ' . count( $records ) . " records.\n" );
	}

}

$maintClass = RebuildManagedMediaIndex::class;
require_once RUN_MAINTENANCE_IF_MAIN;
