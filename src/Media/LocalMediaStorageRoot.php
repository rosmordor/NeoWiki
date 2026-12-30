<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Media;

use InvalidArgumentException;

final class LocalMediaStorageRoot {

	public static function resolve( string $path, string $webRoot ): string {
		if ( $path === '' || $path[0] !== '/' ) {
			throw new InvalidArgumentException( 'Managed media storage path must be absolute.' );
		}

		$resolvedPath = realpath( $path );
		$resolvedWebRoot = realpath( $webRoot );
		if (
			$resolvedPath === false ||
			$resolvedWebRoot === false ||
			!is_dir( $resolvedPath ) ||
			!is_dir( $resolvedWebRoot ) ||
			!is_readable( $resolvedPath ) ||
			!is_writable( $resolvedPath ) ||
			$resolvedPath === DIRECTORY_SEPARATOR
		) {
			throw new InvalidArgumentException(
				'Managed media storage path must be an existing readable and writable directory.'
			);
		}

		$resolvedWebRoot = rtrim( $resolvedWebRoot, DIRECTORY_SEPARATOR );
		if (
			$resolvedPath === $resolvedWebRoot ||
			str_starts_with( $resolvedPath, $resolvedWebRoot . DIRECTORY_SEPARATOR )
		) {
			throw new InvalidArgumentException( 'Managed media storage path must be outside the web root.' );
		}

		return $resolvedPath;
	}

}
