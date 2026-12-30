<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Tests\Media;

use InvalidArgumentException;
use MediaWikiIntegrationTestCase;
use ProfessionalWiki\NeoWiki\Media\ManagedMediaIndex;

/**
 * @group Database
 */
class ManagedMediaIndexTest extends MediaWikiIntegrationTestCase {

	private ManagedMediaIndex $index;

	protected function setUp(): void {
		parent::setUp();
		$this->index = new ManagedMediaIndex( $this->getDb() );
	}

	public function testRebuildIndexesValidatedManagedRecords(): void {
		$record = self::record( str_repeat( 'a', 32 ), 'photo.png' );

		$this->index->rebuild( [ $record ] );

		$this->assertSame(
			$record,
			$this->index->getByFileTitle( substr( $record['fileTitle'], strlen( 'File:' ) ) )
		);
	}

	public function testLooksUpValidatedManagedRecordById(): void {
		$record = self::record( str_repeat( 'a', 32 ), 'photo.png' );
		$this->index->rebuild( [ $record ] );

		$this->assertSame( $record, $this->index->getByManagedFileId( $record['managedFileId'] ) );
	}

	public function testInvalidRebuildDoesNotReplaceCurrentIndex(): void {
		$record = self::record( str_repeat( 'a', 32 ), 'photo.png' );
		$this->index->rebuild( [ $record ] );

		try {
			$this->index->rebuild( [ self::record( str_repeat( 'b', 32 ), '../photo.png' ) ] );
			$this->fail( 'The index accepted a record with an invalid path.' );
		} catch ( InvalidArgumentException $exception ) {
			$this->assertSame(
				$record,
				$this->index->getByFileTitle( substr( $record['fileTitle'], strlen( 'File:' ) ) )
			);
		}
	}

	private static function record( string $id, string $fileName ): array {
		return [
			'managedFileId' => $id,
			'fileTitle' => "File:Nwmf-$id.png",
			'schema' => 'persons',
			'originalSubject' => 's12345678901234',
			'mediaId' => 'm456',
			'fileName' => $fileName,
		];
	}

}
