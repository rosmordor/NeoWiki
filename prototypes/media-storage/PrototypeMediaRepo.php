<?php

require_once __DIR__ . '/PrototypeManagedFileRecord.php';

class PrototypeManagedFileIndex {
	private const TABLE = 'prototype_managed_file_index';

	public static function rebuild( array $records ): void {
		$validatedRecords = [];
		$managedIds = [];
		$fileTitles = [];
		$storagePaths = [];
		foreach ( $records as $record ) {
			$validated = PrototypeManagedFileRecord::validate( $record );
			$storagePath = implode( '/', [
				$validated['schema'],
				$validated['originalSubject'],
				$validated['mediaId'],
				$validated['fileName'],
			] );
			if ( isset( $managedIds[$validated['managedFileId']] ) ||
				isset( $fileTitles[$validated['fileTitle']] ) ||
				isset( $storagePaths[$storagePath] ) ) {
				throw new InvalidArgumentException( 'Managed file records must have unique IDs, titles and paths.' );
			}
			$managedIds[$validated['managedFileId']] = true;
			$fileTitles[$validated['fileTitle']] = true;
			$storagePaths[$storagePath] = true;
			$validatedRecords[] = $validated;
		}

		$db = MediaWiki\MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		self::ensureTable( $db );
		$db->startAtomic( __METHOD__ );
		try {
			$db->delete( self::TABLE, '*', __METHOD__ );
			foreach ( $validatedRecords as $record ) {
				$db->insert( self::TABLE, [
					'pmfi_managed_id' => $record['managedFileId'],
					'pmfi_file_title' => $record['fileTitle'],
					'pmfi_schema' => $record['schema'],
					'pmfi_subject_id' => $record['originalSubject'],
					'pmfi_media_id' => $record['mediaId'],
					'pmfi_file_name' => $record['fileName'],
				], __METHOD__ );
			}
			$db->endAtomic( __METHOD__ );
		} catch ( Throwable $error ) {
			$db->cancelAtomic( __METHOD__ );
			throw $error;
		}
	}

	public static function getByFileTitle( string $fileTitle ): array {
		if ( !preg_match( '/^Nwmf-([a-f0-9]{32})\.[A-Za-z0-9]{1,10}$/D', $fileTitle, $matches ) ) {
			throw new RuntimeException( 'Managed file title is invalid.' );
		}
		$db = MediaWiki\MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		$prefixedFileTitle = "File:$fileTitle";
		$row = $db->selectRow(
			self::TABLE,
			'*',
			[
				'pmfi_managed_id' => $matches[1],
				'pmfi_file_title' => $prefixedFileTitle,
			],
			__METHOD__
		);
		if ( !$row ) {
			throw new RuntimeException( 'Managed file record is missing from the derived index.' );
		}

		return [
			'managedFileId' => $row->pmfi_managed_id,
			'fileTitle' => $row->pmfi_file_title,
			'schema' => $row->pmfi_schema,
			'originalSubject' => $row->pmfi_subject_id,
			'mediaId' => $row->pmfi_media_id,
			'fileName' => $row->pmfi_file_name,
		];
	}

	private static function ensureTable( Wikimedia\Rdbms\IDatabase $db ): void {
		if ( $db->tableExists( self::TABLE, __METHOD__ ) ) {
			return;
		}
		$db->query(
			'CREATE TABLE ' . $db->tableName( self::TABLE ) . ' (' .
			'pmfi_managed_id VARCHAR(32) NOT NULL PRIMARY KEY, ' .
			'pmfi_file_title VARCHAR(255) NOT NULL UNIQUE, ' .
			'pmfi_schema VARCHAR(64) NOT NULL, ' .
			'pmfi_subject_id VARCHAR(64) NOT NULL, ' .
			'pmfi_media_id VARCHAR(64) NOT NULL, ' .
			'pmfi_file_name VARCHAR(255) NOT NULL, ' .
			'UNIQUE (pmfi_schema, pmfi_subject_id, pmfi_media_id, pmfi_file_name))',
			__METHOD__
		);
	}

}

class PrototypeMediaMoveGuard {
	public static function isSubjectFileName( string $name ): bool {
		return str_starts_with( $name, 'Nwmf-' ) ||
			(bool)preg_match( '/^Nwp-(persons|organizations)-([A-Za-z0-9]+)-([A-Za-z0-9]+)-.+$/D', $name );
	}

	public static function onMovePageIsValidMove( $oldTitle, $newTitle, $status ): void {
		if ( $oldTitle->inNamespace( NS_FILE ) && self::isSubjectFileName( $oldTitle->getDBkey() ) ) {
			$status->fatal( self::renameError() );
		}
	}

	public static function renameError(): MediaWiki\Language\RawMessage {
		return new MediaWiki\Language\RawMessage( 'Subject-associated files cannot be renamed.' );
	}
}

class PrototypeMediaRepo extends LocalRepo {
	protected $fileFactory = [ PrototypeLocalFile::class, 'newFromTitle' ];
	protected $fileFactoryKey = [ PrototypeLocalFile::class, 'newFromKey' ];
	protected $fileFromRowFactory = [ PrototypeLocalFile::class, 'newFromRow' ];
	protected $oldFileFactory = [ PrototypeOldLocalFile::class, 'newFromTitle' ];
	protected $oldFileFactoryKey = [ PrototypeOldLocalFile::class, 'newFromKey' ];
	protected $oldFileFromRowFactory = [ PrototypeOldLocalFile::class, 'newFromRow' ];

	public function getHashPath( $name ) {
		if ( str_starts_with( $name, 'Nwmf-' ) ) {
			$record = PrototypeManagedFileIndex::getByFileTitle( $name );
			return "{$record['schema']}/{$record['originalSubject']}/{$record['mediaId']}/";
		}
		if ( PrototypeMediaMoveGuard::isSubjectFileName( $name ) ) {
			$parts = explode( '-', $name, 5 );
			return "$parts[1]/$parts[2]/$parts[3]/";
		}

		return parent::getHashPath( $name );
	}

	public function newFromArchiveName( $title, $archiveName ) {
		return PrototypeOldLocalFile::newFromArchiveName( File::normalizeTitle( $title ), $this, $archiveName );
	}
}

trait PrototypeMediaUrls {
	private function prototypePhysicalName( string $name ): string {
		$unmodifiedName = $name;
		$archivePrefix = '';
		$archiveParts = explode( '!', $name, 2 );
		if ( count( $archiveParts ) === 2 && preg_match( '/^\d{14}$/D', $archiveParts[0] ) ) {
			$archivePrefix = $archiveParts[0] . '!';
			$name = $archiveParts[1];
		}
		if ( str_starts_with( $name, 'Nwmf-' ) ) {
			return $archivePrefix . PrototypeManagedFileIndex::getByFileTitle( $name )['fileName'];
		}
		if ( preg_match(
			'/^(\d{14}!)?Nwp-(persons|organizations)-([A-Za-z0-9]+)-([A-Za-z0-9]+)-(.+)$/D',
			$unmodifiedName,
			$parts
		) ) {
			return $parts[1] . $parts[5];
		}
		return $unmodifiedName;
	}

	public function getArchiveUrl( $suffix = false ) {
		$url = $this->repo->getZoneUrl( 'public', $this->getExtension() ) . '/archive/' . $this->getHashPath();
		return $suffix === false ? rtrim( $url, '/' ) : $url . rawurlencode( $this->prototypePhysicalName( $suffix ) );
	}

	public function getArchiveThumbUrl( $archiveName, $suffix = false ) {
		$url = $this->repo->getZoneUrl( 'thumb', $this->getExtension() ) . '/archive/' .
			$this->getHashPath() . rawurlencode( $this->prototypePhysicalName( $archiveName ) );
		return $suffix === false ? $url : $url . '/' . rawurlencode( $suffix );
	}
}

class PrototypeLocalFile extends LocalFile {
	use PrototypeMediaUrls;

	public function move( $target ) {
		if ( PrototypeMediaMoveGuard::isSubjectFileName( $this->getName() ) ) {
			return MediaWiki\Status\Status::newFatal( PrototypeMediaMoveGuard::renameError() );
		}
		return parent::move( $target );
	}

	public function getUrlRel() {
		return $this->getHashPath() . rawurlencode( $this->prototypePhysicalName( $this->getName() ) );
	}
}

class PrototypeOldLocalFile extends OldLocalFile {
	use PrototypeMediaUrls;

	public function getUrlRel() {
		return $this->getArchiveRel( rawurlencode( $this->prototypePhysicalName( $this->getArchiveName() ) ) );
	}
}

trait PrototypeMediaPathMapping {
	protected function resolveContainerPath( $container, $relStoragePath ): ?string {
		$path = parent::resolveContainerPath( $container, $relStoragePath );
		if ( $path === null ) {
			return null;
		}

		$segments = explode( '/', $path );
		foreach ( $segments as $index => $segment ) {
			if ( preg_match(
				'/^(\d{14}!)?(Nwmf-[a-f0-9]{32}\.[A-Za-z0-9]{1,10})$/D',
				$segment,
				$parts
			) ) {
				if ( $index < 3 ) {
					return null;
				}
				$record = PrototypeManagedFileIndex::getByFileTitle( $parts[2] );
				if ( array_slice( $segments, $index - 3, 3 ) !== [
					$record['schema'],
					$record['originalSubject'],
					$record['mediaId'],
				] ) {
					return null;
				}
				$segments[$index] = $parts[1] . $record['fileName'];
				continue;
			}
			if ( $index < 3 || !preg_match(
				'/^(\d{14}!)?Nwp-(persons|organizations)-([A-Za-z0-9]+)-([A-Za-z0-9]+)-(.+)$/D',
				$segment,
				$parts
			) ) {
				continue;
			}
			if ( array_slice( $segments, $index - 3, 3 ) !== [ $parts[2], $parts[3], $parts[4] ] ) {
				continue;
			}
			if ( $parts[5] === '.' || $parts[5] === '..' ) {
				return null;
			}
			$segments[$index] = $parts[1] . $parts[5];
		}

		return parent::resolveContainerPath( $container, implode( '/', $segments ) );
	}
}

class PrototypeMediaBackend extends Wikimedia\FileBackend\FSFileBackend {
	use PrototypeMediaPathMapping;
}
