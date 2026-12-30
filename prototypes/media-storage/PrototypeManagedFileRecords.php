<?php

require_once __DIR__ . '/PrototypeManagedFileRecord.php';

class PrototypeManagedFileRecords {
	private const TITLE_PREFIX = 'PrototypeManagedFile-';

	public static function fromApi( callable $apiRequest ): array {
		$titles = [];
		$continuation = [];
		do {
			$response = $apiRequest( array_merge( [
				'action' => 'query',
				'list' => 'allpages',
				'apnamespace' => 0,
				'apprefix' => self::TITLE_PREFIX,
				'aplimit' => 'max',
			], $continuation ) );
			$pages = $response['query']['allpages'] ?? null;
			if ( !is_array( $pages ) ) {
				throw new RuntimeException( 'Protected managed-file page listing is incomplete.' );
			}
			foreach ( $pages as $page ) {
				$title = $page['title'] ?? null;
				if (
					!is_string( $title ) ||
					!preg_match( '/^' . preg_quote( self::TITLE_PREFIX, '/' ) . '([a-f0-9]{32})$/D', $title, $matches )
				) {
					throw new RuntimeException( 'Protected managed-file page title is invalid.' );
				}
				if ( isset( $titles[$title] ) ) {
					throw new RuntimeException( 'Protected managed-file page listing contains a duplicate.' );
				}
				$titles[$title] = $matches[1];
			}
			$continuation = $response['continue'] ?? [];
			if ( !is_array( $continuation ) ) {
				throw new RuntimeException( 'Protected managed-file page continuation is invalid.' );
			}
		} while ( $continuation !== [] );

		$records = [];
		foreach ( array_chunk( array_keys( $titles ), 50 ) as $titleBatch ) {
			$response = $apiRequest( [
				'action' => 'query',
				'titles' => implode( '|', $titleBatch ),
				'prop' => 'revisions',
				'rvprop' => 'content',
				'rvslots' => 'main',
				'rvlimit' => 1,
			] );
			$pages = $response['query']['pages'] ?? null;
			if ( !is_array( $pages ) ) {
				throw new RuntimeException( 'Protected managed-file records are unavailable.' );
			}
			$foundTitles = [];
			foreach ( $pages as $page ) {
				$title = $page['title'] ?? null;
				if ( !is_string( $title ) || !array_key_exists( $title, $titles ) ) {
					throw new RuntimeException( 'Protected managed-file response contains an unexpected page.' );
				}
				$revision = $page['revisions'][0] ?? null;
				$json = $revision['slots']['main']['*'] ?? $revision['slots']['main']['content'] ?? null;
				if ( !is_string( $json ) ) {
					throw new RuntimeException( 'Protected managed-file record content is unavailable.' );
				}
				$record = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
				if ( !is_array( $record ) ) {
					throw new RuntimeException( 'Protected managed-file record content is invalid.' );
				}
				$record = PrototypeManagedFileRecord::validate( $record );
				if ( $record['managedFileId'] !== $titles[$title] ) {
					throw new RuntimeException( 'Protected managed-file page and record IDs do not match.' );
				}
				$records[] = $record;
				$foundTitles[$title] = true;
			}
			if ( count( $foundTitles ) !== count( $titleBatch ) ) {
				throw new RuntimeException( 'One or more protected managed-file records disappeared during rebuild.' );
			}
		}

		return $records;
	}
}
