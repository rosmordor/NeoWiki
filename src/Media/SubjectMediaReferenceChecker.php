<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Media;

use JsonException;

final class SubjectMediaReferenceChecker {

	public static function contains( string $subjectSlotJson, string $referenceId ): bool {
		try {
			$data = json_decode( $subjectSlotJson, true, 512, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			return false;
		}

		$subjects = is_array( $data ) ? ( $data['subjects'] ?? null ) : null;
		if ( !is_array( $subjects ) ) {
			return false;
		}

		foreach ( $subjects as $subject ) {
			if ( self::subjectContains( $subject, $referenceId ) ) {
				return true;
			}
		}

		return false;
	}

	private static function subjectContains( mixed $subject, string $referenceId ): bool {
		$statements = is_array( $subject ) ? ( $subject['statements'] ?? null ) : null;
		if ( !is_array( $statements ) ) {
			return false;
		}

		foreach ( $statements as $statement ) {
			if (
				is_array( $statement ) &&
				( $statement['propertyType'] ?? null ) === 'media' &&
				self::valuesContain( $statement['value'] ?? null, $referenceId )
			) {
				return true;
			}
		}

		return false;
	}

	private static function valuesContain( mixed $values, string $referenceId ): bool {
		if ( !is_array( $values ) ) {
			return false;
		}

		foreach ( $values as $value ) {
			if ( is_array( $value ) && ( $value['referenceId'] ?? null ) === $referenceId ) {
				return true;
			}
		}

		return false;
	}

}
