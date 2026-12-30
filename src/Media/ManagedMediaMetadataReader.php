<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Media;

use Closure;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class ManagedMediaMetadataReader {

	private Closure $apiRequest;

	/**
	 * @param callable(array<string, mixed>): array<string, mixed> $apiRequest
	 */
	public function __construct( callable $apiRequest ) {
		$this->apiRequest = Closure::fromCallable( $apiRequest );
	}

	/**
	 * @return array{
	 *     reference: array{referenceId:string,managedFileId:string,version:string,fingerprint:string},
	 *     managedFile: array{managedFileId:string,fileTitle:string,schema:string,originalSubject:string,mediaId:string,fileName:string}
	 * }|null
	 * @throws InvalidArgumentException|JsonException|RuntimeException
	 */
	public function read( string $referenceId ): ?array {
		if ( !preg_match( '/^[A-Za-z0-9_-]{1,128}$/D', $referenceId ) ) {
			return null;
		}

		$referenceData = $this->readPageJson( 'ManagedMediaReference-' . $referenceId );
		if ( $referenceData === null ) {
			return null;
		}
		$reference = ManagedMediaReferenceRecord::validate( $referenceId, $referenceData );

		$managedFileData = $this->readPageJson(
			'ManagedMediaFile-' . $reference['managedFileId']
		);
		if ( $managedFileData === null ) {
			return null;
		}
		$managedFile = ManagedMediaRecord::validate( $managedFileData );
		if ( $managedFile['managedFileId'] !== $reference['managedFileId'] ) {
			return null;
		}

		return [
			'reference' => $reference,
			'managedFile' => $managedFile,
		];
	}

	/**
	 * @return array<string, mixed>|null
	 * @throws JsonException|RuntimeException
	 */
	private function readPageJson( string $title ): ?array {
		$response = ( $this->apiRequest )( [
			'action' => 'query',
			'titles' => $title,
			'prop' => 'revisions',
			'rvprop' => 'content',
			'rvslots' => 'main',
			'rvlimit' => 1,
		] );
		$pages = $response['query']['pages'] ?? null;
		if ( !is_array( $pages ) || count( $pages ) !== 1 ) {
			throw new RuntimeException( 'Metadata API returned an invalid page response.' );
		}

		$page = reset( $pages );
		if ( !is_array( $page ) || !self::hasExpectedTitle( $page, $title ) ) {
			throw new RuntimeException( 'Metadata API returned an unexpected page.' );
		}
		if ( array_key_exists( 'missing', $page ) ) {
			return null;
		}

		$content = $page['revisions'][0]['slots']['main']['content']
			?? $page['revisions'][0]['slots']['main']['*']
			?? null;
		if ( !is_string( $content ) ) {
			return null;
		}

		$data = json_decode( $content, true, 512, JSON_THROW_ON_ERROR );
		return is_array( $data ) ? $data : null;
	}

	/** @param array<mixed> $page */
	private static function hasExpectedTitle( array $page, string $title ): bool {
		$pageTitle = $page['title'] ?? null;
		return is_string( $pageTitle ) && str_replace( ' ', '_', $pageTitle ) === $title;
	}

}
