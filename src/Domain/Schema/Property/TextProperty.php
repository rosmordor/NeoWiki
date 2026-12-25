<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Domain\Schema\Property;

use ErrorException;
use RuntimeException;
use ProfessionalWiki\NeoWiki\Domain\Schema\InvalidFieldException;
use ProfessionalWiki\NeoWiki\Domain\Schema\PropertyCore;
use ProfessionalWiki\NeoWiki\Domain\Schema\PropertyDefinition;
use ProfessionalWiki\NeoWiki\Domain\PropertyType\Types\TextType;

class TextProperty extends PropertyDefinition {

	private const array REGEX_DELIMITERS = [ '~', '#', '%', '!', '`', ';', '@', '=', "\x01", "\x02", "\x03" ];

	public function __construct(
		PropertyCore $core,
		private readonly bool $multiple,
		private readonly bool $uniqueItems,
		private readonly ?int $minLength,
		private readonly ?int $maxLength,
		private readonly ?string $pattern = null,
	) {
		self::validatePattern( $pattern );
		parent::__construct( $core );
	}

	public function getPropertyType(): string {
		return TextType::NAME;
	}

	public function allowsMultipleValues(): bool {
		return $this->multiple;
	}

	public function enforcesUniqueValues(): bool {
		return $this->uniqueItems;
	}

	public function getMinLength(): ?int {
		return $this->minLength;
	}

	public function hasMinLength(): bool {
		return $this->minLength !== null;
	}

	public function getMaxLength(): ?int {
		return $this->maxLength;
	}

	public function hasMaxLength(): bool {
		return $this->maxLength !== null;
	}

	public function getPattern(): ?string {
		return $this->pattern;
	}

	public function matchesPattern( string $value ): bool {
		if ( $this->pattern === null ) {
			return true;
		}

		$result = preg_match( self::regexOf( $this->pattern ), $value );

		if ( $result === false ) {
			throw new RuntimeException( 'Could not match text against its Schema pattern' );
		}

		return $result === 1;
	}

	private static function validatePattern( ?string $pattern ): void {
		if ( $pattern === null ) {
			return;
		}

		set_error_handler( static function ( int $severity, string $message ): never {
			throw new ErrorException( $message, 0, $severity );
		} );

		try {
			$result = preg_match( self::regexOf( $pattern ), '' );
		} catch ( ErrorException ) {
			throw InvalidFieldException::mustBe( 'pattern', 'a valid regular expression', $pattern );
		} finally {
			restore_error_handler();
		}

		if ( $result === false ) {
			throw InvalidFieldException::mustBe( 'pattern', 'a valid regular expression', $pattern );
		}
	}

	private static function regexOf( string $pattern ): string {
		foreach ( self::REGEX_DELIMITERS as $delimiter ) {
			if ( !str_contains( $pattern, $delimiter ) ) {
				return $delimiter . $pattern . $delimiter . 'uD';
			}
		}

		throw InvalidFieldException::mustBe(
			'pattern',
			'a regular expression without unsupported delimiters',
			$pattern
		);
	}

	public static function fromPartialJson( PropertyCore $core, array $property ): self {
		return new self(
			core: $core,
			multiple: $property['multiple'] ?? false,
			uniqueItems: $property['uniqueItems'] ?? false,
			minLength: self::wholeNumberOrNull( $property, 'minLength' ),
			maxLength: self::wholeNumberOrNull( $property, 'maxLength' ),
			pattern: self::stringOrNull( $property, 'pattern', 'a regular expression' ),
		);
	}

	public function nonCoreToJson(): array {
		return [
			'multiple' => $this->allowsMultipleValues(),
			'uniqueItems' => $this->enforcesUniqueValues(),
			'minLength' => $this->getMinLength(),
			'maxLength' => $this->getMaxLength(),
		] + ( $this->getPattern() === null ? [] : [ 'pattern' => $this->getPattern() ] );
	}

	public function toJsonSchema(): array {
		$part = [ 'type' => 'string' ];

		if ( $this->hasMinLength() ) {
			$part['minLength'] = $this->getMinLength();
		}

		if ( $this->hasMaxLength() ) {
			$part['maxLength'] = $this->getMaxLength();
		}

		if ( $this->getPattern() !== null ) {
			$part['pattern'] = $this->getPattern();
		}

		return $this->listValueSchema( $part )
			+ ( $this->enforcesUniqueValues() ? [ 'uniqueItems' => true ] : [] );
	}

}
