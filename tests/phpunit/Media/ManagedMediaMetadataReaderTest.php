<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Tests\Media;

use PHPUnit\Framework\TestCase;
use ProfessionalWiki\NeoWiki\Media\ManagedMediaMetadataReader;
use RuntimeException;

class ManagedMediaMetadataReaderTest extends TestCase {

	public function testLoadsAndValidatesReferenceAndManagedFileRecords(): void {
		$referenceId = 'reference_123';
		$managedFileId = str_repeat( 'a', 32 );
		$requests = [];
		$reader = new ManagedMediaMetadataReader(
			static function ( array $params ) use ( &$requests, $referenceId, $managedFileId ): array {
				$requests[] = $params;
				if ( str_contains( $params['titles'], 'ManagedMediaReference-' ) ) {
					return self::pageResponse(
						str_replace( '_', ' ', 'ManagedMediaReference-' . $referenceId ),
						json_encode( [
							'managedFileId' => $managedFileId,
							'version' => '20261230123456',
							'fingerprint' => 'sha256:' . str_repeat( 'b', 64 ),
						], JSON_THROW_ON_ERROR )
					);
				}

				return self::pageResponse(
					'ManagedMediaFile-' . $managedFileId,
					json_encode( [
						'managedFileId' => $managedFileId,
						'fileTitle' => "File:Nwmf-$managedFileId.png",
						'schema' => 'persons',
						'originalSubject' => 's12345678901234',
						'mediaId' => 'm456',
						'fileName' => 'photo.png',
					], JSON_THROW_ON_ERROR )
				);
			}
		);

		$records = $reader->read( $referenceId );

		$this->assertSame( $referenceId, $records['reference']['referenceId'] );
		$this->assertSame( $managedFileId, $records['managedFile']['managedFileId'] );
		$this->assertSame( 'ManagedMediaReference-' . $referenceId, $requests[0]['titles'] );
		$this->assertSame( 'ManagedMediaFile-' . $managedFileId, $requests[1]['titles'] );
	}

	public function testReturnsNoRecordsForAMissingReferencePage(): void {
		$reader = new ManagedMediaMetadataReader(
			static fn ( array $params ): array => self::pageResponse(
				$params['titles'],
				null
			)
		);

		$this->assertNull( $reader->read( 'reference_missing' ) );
	}

	public function testRejectsAnUnexpectedReferencePageTitle(): void {
		$reader = new ManagedMediaMetadataReader(
			static fn (): array => self::pageResponse( 'ManagedMediaReference-other reference', null )
		);

		$this->expectException( RuntimeException::class );
		$reader->read( 'reference_missing' );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function pageResponse( string $title, ?string $json ): array {
		if ( $json === null ) {
			return [ 'query' => [ 'pages' => [ [
				'title' => $title,
				'missing' => true,
			] ] ] ];
		}

		return [ 'query' => [ 'pages' => [ [
			'title' => $title,
			'revisions' => [ [
				'slots' => [ 'main' => [ '*' => $json ] ],
			] ],
		] ] ] ];
	}

}
