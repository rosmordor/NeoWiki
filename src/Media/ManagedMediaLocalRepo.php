<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Media;

use RuntimeException;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IMaintainableDatabase;

final class ManagedMediaLocalRepo extends \LocalRepo {

	public function getHashPath( $name ): string {
		if ( str_starts_with( $name, 'Nwmf-' ) ) {
			$record = $this->newIndex()->getByFileTitle( $name );
			return 'managed/' . $record['managedFileId'] . '/';
		}

		return parent::getHashPath( $name );
	}

	private function newIndex(): ManagedMediaIndex {
		$services = MediaWikiServices::getInstance();
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		if (
			!( $db instanceof IMaintainableDatabase ) ||
			!$db->tableExists( ManagedMediaIndex::TABLE, __METHOD__ )
		) {
			throw new RuntimeException( 'Managed media index table is unavailable.' );
		}

		return new ManagedMediaIndex( $db );
	}

}
