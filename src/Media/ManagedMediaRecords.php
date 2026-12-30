<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Media;

use RuntimeException;

final class ManagedMediaRecords {

	private const string TITLE_PREFIX = 'ManagedMediaFile-';

	/**
	 * @param callable(array<string, mixed>): array<string, mixed> $apiRequest
	 * @return array<array{
	 *     managedFileId:string,
	 *     fileTitle:string,
	 *     schema:string,
	 *     originalSubject:string,
	 *     mediaId:string,
	 *     fileName:string
	 * }>
	 */
	public static function fromApi( callable $apiRequest ): array {
		$titles = self::readTitles( $apiRequest );
		$records = [];
		foreach ( array_chunk( array_keys( $titles ), 50 ) as $titleBatch ) {
			$records = array_merge( $records, self::readRecordBatch( $apiRequest, $titleBatch, $titles ) );
		}

		return $records;
	}

	/**
	 * @param callable(array<string, mixed>): array<string, mixed> $apiRequest
	 * @return array<string, string>
	 */
	private static function readTitles( callable $apiRequest ): array {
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
				$query = $response['query'] ?? null;
				$pages = is_array( $query ) ? ( $query['allpages'] ?? null ) : null;
			if ( !is_array( $pages ) ) {
				throw new RuntimeException( 'Protected managed-file page listing is incomplete.' );
			}
			self::addListedTitles( $pages, $titles );

			$continuation = $response['continue'] ?? [];
			if ( !is_array( $continuation ) ) {
				throw new RuntimeException( 'Protected managed-file page continuation is invalid.' );
			}
		} while ( $continuation !== [] );

		return $titles;
	}

	/**
	 * @param array<mixed> $pages
	 * @param array<string, string> $titles
	 */
	private static function addListedTitles( array $pages, array &$titles ): void {
		foreach ( $pages as $page ) {
			$title = self::managedFileIdFromTitle( is_array( $page ) ? ( $page['title'] ?? null ) : null );
			if ( isset( $titles[$title] ) ) {
				throw new RuntimeException( 'Protected managed-file page listing contains a duplicate.' );
			}

			$titles[$title] = substr( $title, strlen( self::TITLE_PREFIX ) );
		}
	}

	private static function managedFileIdFromTitle( mixed $title ): string {
		if (
			!is_string( $title ) ||
			!preg_match(
				'/^' . preg_quote( self::TITLE_PREFIX, '/' ) . '[a-f0-9]{32}$/D',
				$title
			)
		) {
			throw new RuntimeException( 'Protected managed-file page title is invalid.' );
		}

		return $title;
	}

	/**
	 * @param callable(array<string, mixed>): array<string, mixed> $apiRequest
	 * @param string[] $titleBatch
	 * @param array<string, string> $titles
	 * @return array<array{
	 *     managedFileId:string,
	 *     fileTitle:string,
	 *     schema:string,
	 *     originalSubject:string,
	 *     mediaId:string,
	 *     fileName:string
	 * }>
	 */
	private static function readRecordBatch( callable $apiRequest, array $titleBatch, array $titles ): array {
		$response = $apiRequest( [
			'action' => 'query',
			'titles' => implode( '|', $titleBatch ),
			'prop' => 'revisions',
			'rvprop' => 'content',
			'rvslots' => 'main',
		] );
		$query = $response['query'] ?? null;
		$pages = is_array( $query ) ? ( $query['pages'] ?? null ) : null;
		if ( !is_array( $pages ) ) {
			throw new RuntimeException( 'Protected managed-file records are unavailable.' );
		}

		$records = [];
		$foundTitles = [];
		foreach ( $pages as $page ) {
			if ( !is_array( $page ) ) {
				throw new RuntimeException( 'Protected managed-file response contains an invalid page.' );
			}
			$title = $page['title'] ?? null;
			if ( !is_string( $title ) || !array_key_exists( $title, $titles ) ) {
				throw new RuntimeException( 'Protected managed-file response contains an unexpected page.' );
			}
			$records[] = self::recordFromPage( $page, $titles[$title] );
			$foundTitles[$title] = true;
		}

		if ( count( $foundTitles ) !== count( $titleBatch ) ) {
			throw new RuntimeException( 'One or more protected managed-file records disappeared during rebuild.' );
		}

		return $records;
	}

	/**
	 * @param array<string, mixed> $page
	 * @return array{
	 *     managedFileId:string,
	 *     fileTitle:string,
	 *     schema:string,
	 *     originalSubject:string,
	 *     mediaId:string,
	 *     fileName:string
	 * }
	 */
	private static function recordFromPage( array $page, string $managedFileId ): array {
		$record = json_decode( self::pageContent( $page ), true, 512, JSON_THROW_ON_ERROR );
		if ( !is_array( $record ) ) {
			throw new RuntimeException( 'Protected managed-file record content is invalid.' );
		}

		$record = ManagedMediaRecord::validate( $record );
		if ( $record['managedFileId'] !== $managedFileId ) {
			throw new RuntimeException( 'Protected managed-file page and record IDs do not match.' );
		}

		return $record;
	}

	/**
	 * @param array<string, mixed> $page
	 */
	private static function pageContent( array $page ): string {
		$mainSlot = self::mainSlotFromPage( $page );
		$json = $mainSlot['*'] ?? $mainSlot['content'] ?? null;
		if ( !is_string( $json ) ) {
			throw new RuntimeException( 'Protected managed-file record content is unavailable.' );
		}

		return $json;
	}

	/**
	 * @param array<string, mixed> $page
	 * @return array<string, mixed>
	 */
	private static function mainSlotFromPage( array $page ): array {
		$revisions = $page['revisions'] ?? null;
		$revision = is_array( $revisions ) ? ( $revisions[0] ?? null ) : null;
		$slots = is_array( $revision ) ? ( $revision['slots'] ?? null ) : null;
		$mainSlot = is_array( $slots ) ? ( $slots['main'] ?? null ) : null;
		if ( !is_array( $mainSlot ) ) {
			throw new RuntimeException( 'Protected managed-file record content is unavailable.' );
		}

		return $mainSlot;
	}

}
