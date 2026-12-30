<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Media;

use RuntimeException;
use Wikimedia\FileBackend\FSFileBackend;

final class ManagedMediaFileBackend extends FSFileBackend {

	public function __construct( array $config ) {
		parent::__construct( $config );
	}

	protected function resolveContainerPath( $container, $relStoragePath ): ?string {
		$path = parent::resolveContainerPath( $container, $relStoragePath );
		if ( $path === null ) {
			return null;
		}

		$segments = explode( '/', $path );
		$managedDirectoryIndex = array_search( 'managed', $segments, true );
		if ( $managedDirectoryIndex === false ) {
			if ( preg_match( '/(?:^|!)Nwmf-/i', $segments[array_key_last( $segments )] ) ) {
				throw new RuntimeException( 'Managed media path is missing its opaque directory.' );
			}
			return $path;
		}

		$managedFileId = $segments[$managedDirectoryIndex + 1] ?? null;
		if ( !is_string( $managedFileId ) || !preg_match( '/^[a-f0-9]{32}$/D', $managedFileId ) ) {
			throw new RuntimeException( 'Managed media path contains an invalid opaque directory.' );
		}

		if ( in_array( $container, [ 'local-thumb', 'local-transcoded' ], true ) ) {
			$this->newIndex()->getByManagedFileId( $managedFileId );
			return $path;
		}

		$record = $this->newIndex()->getByManagedFileId( $managedFileId );
		array_splice(
			$segments,
			$managedDirectoryIndex,
			2,
			[
				$record['schema'],
				$record['originalSubject'],
				$record['mediaId'],
			]
		);

		$lastIndex = count( $segments ) - 1;
		if (
			preg_match(
				'/^(\d{14}!)?(Nwmf-[a-f0-9]{32}\.[A-Za-z0-9]{1,10})$/D',
				$segments[$lastIndex],
				$matches
			)
		) {
			$fileRecord = $this->newIndex()->getByFileTitle( $matches[2] );
			if ( $fileRecord['managedFileId'] !== $managedFileId ) {
				throw new RuntimeException( 'Managed media title and storage identity do not match.' );
			}
			$segments[$lastIndex] = $matches[1] . $record['fileName'];
		}

		return parent::resolveContainerPath( $container, implode( '/', $segments ) );
	}

	private function newIndex(): ManagedMediaIndex {
		return new ManagedMediaIndex(
			\MediaWiki\MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase()
		);
	}

}
