<?php

$basePath = getenv( 'MW_INSTALL_PATH' ) ?: '/var/www/html/w';
require_once $basePath . '/maintenance/Maintenance.php';
require_once __DIR__ . '/PrototypeMediaRepo.php';
require_once __DIR__ . '/PrototypeManagedFileRecords.php';
require_once __DIR__ . '/PrototypeMetadataApiClient.php';

class RebuildPrototypeManagedFileIndex extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription(
			'Rebuilds the prototype Subject-wiki index from protected managed-file records.'
		);
	}

	public function execute(): bool {
		$endpoint = getenv( 'NEOWIKI_METADATA_API_URL' );
		$username = getenv( 'NEOWIKI_METADATA_SERVICE_USERNAME' );
		$password = getenv( 'NEOWIKI_METADATA_SERVICE_PASSWORD' );
		if ( !$endpoint || !$username || !$password ) {
			$this->error(
				'Set NEOWIKI_METADATA_API_URL, NEOWIKI_METADATA_SERVICE_USERNAME and ' .
				'NEOWIKI_METADATA_SERVICE_PASSWORD.'
			);
			return false;
		}

		try {
			$client = new PrototypeMetadataApiClient( $endpoint );
			$client->login( $username, $password );
			$records = PrototypeManagedFileRecords::fromApi( [ $client, 'request' ] );
			PrototypeManagedFileIndex::rebuild( $records );
			foreach ( $records as $record ) {
				$fileTitle = substr( $record['fileTitle'], strlen( 'File:' ) );
				if ( PrototypeManagedFileIndex::getByFileTitle( $fileTitle ) !== $record ) {
					throw new RuntimeException( 'A rebuilt managed-file record could not be read back.' );
				}
			}
		} catch ( Throwable $error ) {
			$this->error( 'Could not rebuild the managed-file index: ' . $error->getMessage() );
			return false;
		}

		$this->outputChanneled( 'Rebuilt and verified ' . count( $records ) . ' protected managed-file records.' );
		return true;
	}
}

$maintClass = RebuildPrototypeManagedFileIndex::class;
require_once RUN_MAINTENANCE_IF_MAIN;
