<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Tests\Media;

use PHPUnit\Framework\TestCase;
use ProfessionalWiki\NeoWiki\Media\ManagedMediaRecords;
use RuntimeException;

class ManagedMediaRecordsTest extends TestCase {

	public function testReadsValidatedManagedFileRecordsAcrossApiContinuations(): void {
		$firstId = str_repeat( 'a', 32 );
		$secondId = str_repeat( 'b', 32 );
		$firstTitle = "ManagedMediaFile-$firstId";
		$secondTitle = "ManagedMediaFile-$secondId";
		$requests = [];
		$records = ManagedMediaRecords::fromApi(
			static function ( array $params ) use (
				&$requests,
				$firstId,
				$secondId,
				$firstTitle,
				$secondTitle
			): array {
				$requests[] = $params;
				if ( isset( $params['list'] ) ) {
					if ( isset( $params['apcontinue'] ) ) {
						return [
							'query' => [ 'allpages' => [ [ 'title' => $secondTitle ] ] ],
						];
					}

					return [
						'query' => [ 'allpages' => [ [ 'title' => $firstTitle ] ] ],
						'continue' => [ 'continue' => '-||', 'apcontinue' => $secondTitle ],
					];
				}

				return [
					'query' => [ 'pages' => [
						[
							'title' => $firstTitle,
							'revisions' => [ [ 'slots' => [ 'main' => [ '*' => self::recordJson( $firstId ) ] ] ] ],
						],
						[
							'title' => $secondTitle,
							'revisions' => [ [ 'slots' => [ 'main' => [ '*' => self::recordJson( $secondId ) ] ] ] ],
						],
					] ],
				];
			}
		);

		$this->assertSame( [ $firstId, $secondId ], array_column( $records, 'managedFileId' ) );
		$this->assertSame( 'ManagedMediaFile-', $requests[0]['apprefix'] );
		$this->assertSame( $secondTitle, $requests[1]['apcontinue'] );
		$this->assertCount( 3, $requests );
		$this->assertArrayNotHasKey( 'rvlimit', $requests[2] );
	}

	public function testFailsWhenAListedManagedFileRecordIsMissing(): void {
		$id = str_repeat( 'c', 32 );
		$title = "ManagedMediaFile-$id";
		$requestCount = 0;

		$this->expectException( RuntimeException::class );
		ManagedMediaRecords::fromApi(
			static function ( array $params ) use ( &$requestCount, $title ): array {
				$requestCount++;
				if ( isset( $params['list'] ) ) {
					return [ 'query' => [ 'allpages' => [ [ 'title' => $title ] ] ] ];
				}

				return [ 'query' => [ 'pages' => [] ] ];
			}
		);
	}

	private static function recordJson( string $id ): string {
		return json_encode( [
			'managedFileId' => $id,
			'fileTitle' => "File:Nwmf-$id.png",
			'schema' => 'persons',
			'originalSubject' => 's12345678901234',
			'mediaId' => 'm456',
			'fileName' => 'photo.png',
		], JSON_THROW_ON_ERROR );
	}

}
