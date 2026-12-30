<?php

class PrototypeManagedFileRecord {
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
			throw new InvalidArgumentException( 'Managed file record contains an invalid path component.' );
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
}
