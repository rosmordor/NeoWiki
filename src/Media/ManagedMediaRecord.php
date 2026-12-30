<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Media;

use InvalidArgumentException;

final class ManagedMediaRecord {

	/**
	 * @return array{
	 *     managedFileId:string,
	 *     fileTitle:string,
	 *     schema:string,
	 *     originalSubject:string,
	 *     mediaId:string,
	 *     fileName:string
	 * }
	 */
	public static function validate( array $record ): array {
		$id = $record['managedFileId'] ?? null;
		$title = $record['fileTitle'] ?? null;
		$schema = $record['schema'] ?? null;
		$originalSubject = $record['originalSubject'] ?? null;
		$mediaId = $record['mediaId'] ?? null;
		$fileName = $record['fileName'] ?? null;

		if (
			!is_string( $id ) || !preg_match( '/^[a-f0-9]{32}$/D', $id ) ||
			!is_string( $title ) ||
			!preg_match( '/^File:Nwmf-' . preg_quote( $id, '/' ) . '\.[A-Za-z0-9]{1,10}$/D', $title ) ||
			!is_string( $schema ) || !preg_match( '/^[a-z][a-z0-9_-]{0,63}$/D', $schema ) ||
			!is_string( $originalSubject ) || !preg_match( '/^s[a-z0-9]{14}$/D', $originalSubject ) ||
			!is_string( $mediaId ) || !preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $mediaId ) ||
			!is_string( $fileName ) || $fileName === '' || $fileName === '.' || $fileName === '..' ||
			strlen( $fileName ) > 255 || preg_match( '/[\/\\\\\x00]/', $fileName )
		) {
			throw new InvalidArgumentException( 'Managed media record contains an invalid storage path component.' );
		}

		return [
			'managedFileId' => $id,
			'fileTitle' => $title,
			'schema' => $schema,
			'originalSubject' => $originalSubject,
			'mediaId' => $mediaId,
			'fileName' => $fileName,
		];
	}

	/**
	 * @param array{
	 *     managedFileId:string,
	 *     fileTitle:string,
	 *     schema:string,
	 *     originalSubject:string,
	 *     mediaId:string,
	 *     fileName:string
	 * } $record
	 */
	public static function storagePath( array $record ): string {
		$record = self::validate( $record );

		return implode( '/', [
			$record['schema'],
			$record['originalSubject'],
			$record['mediaId'],
			$record['fileName'],
		] );
	}

}
