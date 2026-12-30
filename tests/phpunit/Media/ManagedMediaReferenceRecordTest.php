<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Tests\Media;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ProfessionalWiki\NeoWiki\Media\ManagedMediaReferenceRecord;

class ManagedMediaReferenceRecordTest extends TestCase {

	public function testValidatesReferenceToPinnedManagedFileVersion(): void {
		$id = str_repeat( 'a', 32 );
		$referenceId = 'reference_123';
		$record = [
			'managedFileId' => $id,
			'version' => '20261230123456',
			'fingerprint' => 'sha256:' . str_repeat( 'b', 64 ),
		];

		$this->assertSame(
			[
				'referenceId' => $referenceId,
				'managedFileId' => $id,
				'version' => '20261230123456',
				'fingerprint' => 'sha256:' . str_repeat( 'b', 64 ),
			],
			ManagedMediaReferenceRecord::validate( $referenceId, $record )
		);
	}

	public function testRejectsInvalidReferenceVersionOrFingerprint(): void {
		$record = [
			'managedFileId' => str_repeat( 'a', 32 ),
			'version' => 'latest',
			'fingerprint' => 'sha256:' . str_repeat( 'b', 64 ),
		];

		$this->expectException( InvalidArgumentException::class );
		ManagedMediaReferenceRecord::validate( 'reference_123', $record );
	}

}
