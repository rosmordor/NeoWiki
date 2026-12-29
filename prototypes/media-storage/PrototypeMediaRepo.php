<?php

class PrototypeMediaMoveGuard {
	public static function isSubjectFileName( string $name ): bool {
		return (bool)preg_match( '/^Nwp-(persons|organizations)-([A-Za-z0-9]+)-([A-Za-z0-9]+)-.+$/D', $name );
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
		if ( preg_match(
			'/^(\d{14}!)?Nwp-(persons|organizations)-([A-Za-z0-9]+)-([A-Za-z0-9]+)-(.+)$/D',
			$name,
			$parts
		) ) {
			return $parts[1] . $parts[5];
		}
		return $name;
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
