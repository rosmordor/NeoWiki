<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Tests\Media;

use PHPUnit\Framework\TestCase;
use ProfessionalWiki\NeoWiki\Media\SubjectMediaReferenceChecker;

class SubjectMediaReferenceCheckerTest extends TestCase {

	public function testFindsAReferenceInAMediaStatement(): void {
		$content = json_encode( [
			'subjects' => [
				's12345678901234' => [
					'statements' => [
						'portrait' => [
							'propertyType' => 'media',
							'value' => [
								[ 'referenceId' => 'ref_123' ],
							],
						],
					],
				],
			],
		], JSON_THROW_ON_ERROR );

		$this->assertTrue( SubjectMediaReferenceChecker::contains( $content, 'ref_123' ) );
	}

	public function testDoesNotAcceptReferencesOutsideMediaStatements(): void {
		$content = json_encode( [
			'subjects' => [
				's12345678901234' => [
					'statements' => [
						'notes' => [
							'propertyType' => 'string',
							'value' => [ [ 'referenceId' => 'ref_123' ] ],
						],
					],
				],
			],
		], JSON_THROW_ON_ERROR );

		$this->assertFalse( SubjectMediaReferenceChecker::contains( $content, 'ref_123' ) );
		$this->assertFalse( SubjectMediaReferenceChecker::contains( '{invalid json', 'ref_123' ) );
	}

}
