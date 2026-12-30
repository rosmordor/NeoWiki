<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Tests\Media;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ProfessionalWiki\NeoWiki\Media\ManagedMediaRecord;

class ManagedMediaRecordTest extends TestCase {

	public function testValidateReturnsManagedRecord(): void {
		$record = [
			'managedFileId' => str_repeat( 'a', 32 ),
			'fileTitle' => 'File:Nwmf-' . str_repeat( 'a', 32 ) . '.png',
			'schema' => 'persons',
			'originalSubject' => 's12345678901234',
			'mediaId' => 'm456',
			'fileName' => 'Photo with spaces.png',
		];

		$this->assertSame( $record, ManagedMediaRecord::validate( $record ) );
	}

	/**
	 * @dataProvider invalidRecordProvider
	 */
	public function testValidateRejectsInvalidRecord( array $record ): void {
		$this->expectException( InvalidArgumentException::class );

		ManagedMediaRecord::validate( $record );
	}

	public static function invalidRecordProvider(): iterable {
		$valid = [
			'managedFileId' => str_repeat( 'a', 32 ),
			'fileTitle' => 'File:Nwmf-' . str_repeat( 'a', 32 ) . '.png',
			'schema' => 'persons',
			'originalSubject' => 's12345678901234',
			'mediaId' => 'm456',
			'fileName' => 'Photo.png',
		];

		yield 'title does not match opaque ID' => [
			array_replace( $valid, [ 'fileTitle' => 'File:Nwmf-' . str_repeat( 'b', 32 ) . '.png' ] ),
		];
		yield 'subject is not a NeoWiki Subject ID' => [
			array_replace( $valid, [ 'originalSubject' => '../outside' ] ),
		];
		yield 'filename is a path traversal component' => [
			array_replace( $valid, [ 'fileName' => '..' ] ),
		];
		yield 'filename contains a directory separator' => [
			array_replace( $valid, [ 'fileName' => 'subdir/Photo.png' ] ),
		];
		yield 'filename contains a backslash' => [
			array_replace( $valid, [ 'fileName' => 'subdir\\Photo.png' ] ),
		];
		yield 'filename contains a NUL byte' => [
			array_replace( $valid, [ 'fileName' => "Photo\0.png" ] ),
		];
	}

}
