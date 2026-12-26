<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Tests\Domain\PropertyType\Types;

use PHPUnit\Framework\TestCase;
use ProfessionalWiki\NeoWiki\Domain\PropertyType\Types\SelectType;
use ProfessionalWiki\NeoWiki\Domain\Schema\Property\SelectProperty;
use ProfessionalWiki\NeoWiki\Domain\Schema\PropertyDefinition;
use ProfessionalWiki\NeoWiki\Domain\Validation\Severity;
use ProfessionalWiki\NeoWiki\Domain\Value\StringValue;
use ProfessionalWiki\NeoWiki\Tests\Data\TestSources;

/**
 * @coversNothing
 */
class FamilyRelationshipSchemaTest extends TestCase {

	public function testRelationshipTypeOffersTheRequiredChoices(): void {
		$json = json_decode(
			(string)file_get_contents( dirname( __DIR__, 5 ) . '/KnowledgeBase/Schema/FamilyRelationship.json' ),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		$property = PropertyDefinition::fromJson(
			$json['propertyDefinitions']['Relationship type'],
			TestSources::newPropertyTypeRegistry()
		);
		$this->assertInstanceOf( SelectProperty::class, $property );
		$this->assertFalse( $property->allowsMultipleValues() );
		$this->assertSame(
			[ 'Parent-Child', 'Marriage', 'Sibling' ],
			array_map( static fn ( string $id ): ?string => $property->getOption( $id )?->getLabel(), $property->getOptionIds() )
		);

		$type = new SelectType();
		foreach ( $property->getOptionIds() as $id ) {
			$this->assertSame( [], $type->validate( new StringValue( $id ), $property ) );
		}
		$this->assertSame( 'invalid-option', $type->validate( new StringValue( 'unknown' ), $property )[0]->code );
		$missing = $type->validate( new StringValue(), $property );
		$this->assertSame( 'required', $missing[0]->code );
		$this->assertSame( Severity::Error, $missing[0]->severity );
	}

}
