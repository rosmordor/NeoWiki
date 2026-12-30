<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Media;

use InvalidArgumentException;

final class ManagedMediaReferenceRecord {

	/**
	 * @return array{
	 *     referenceId:string,
	 *     managedFileId:string,
	 *     version:string,
	 *     fingerprint:string
	 * }
	 */
	public static function validate( string $referenceId, array $record ): array {
		$managedFileId = $record['managedFileId'] ?? null;
		$version = $record['version'] ?? null;
		$fingerprint = $record['fingerprint'] ?? null;

		if (
			!preg_match( '/^[A-Za-z0-9_-]{1,128}$/D', $referenceId ) ||
			!is_string( $managedFileId ) || !preg_match( '/^[a-f0-9]{32}$/D', $managedFileId ) ||
			!is_string( $version ) || !preg_match(
				'/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})$/D',
				$version,
				$versionParts
			) ||
			!checkdate( (int)$versionParts[2], (int)$versionParts[3], (int)$versionParts[1] ) ||
			(int)$versionParts[4] > 23 ||
			(int)$versionParts[5] > 59 ||
			(int)$versionParts[6] > 59 ||
			!is_string( $fingerprint ) || !preg_match( '/^sha256:[a-f0-9]{64}$/D', $fingerprint )
		) {
			throw new InvalidArgumentException( 'Managed media reference record is invalid.' );
		}

		return [
			'referenceId' => $referenceId,
			'managedFileId' => $managedFileId,
			'version' => $version,
			'fingerprint' => $fingerprint,
		];
	}

}
