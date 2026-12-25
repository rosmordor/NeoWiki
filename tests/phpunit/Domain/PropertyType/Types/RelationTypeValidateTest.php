<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Tests\Domain\PropertyType\Types;

use ProfessionalWiki\NeoWiki\Tests\Data\TestSources;
use PHPUnit\Framework\TestCase;
use ProfessionalWiki\NeoWiki\Domain\PropertyType\Types\RelationType;
use ProfessionalWiki\NeoWiki\Domain\Relation\Relation;
use ProfessionalWiki\NeoWiki\Domain\Relation\RelationId;
use ProfessionalWiki\NeoWiki\Domain\Schema\Property\RelationProperty;
use ProfessionalWiki\NeoWiki\Domain\Schema\PropertyCore;
use ProfessionalWiki\NeoWiki\Domain\Schema\PropertyDefinition;
use ProfessionalWiki\NeoWiki\Domain\Subject\SubjectId;
use ProfessionalWiki\NeoWiki\Domain\Validation\Severity;
use ProfessionalWiki\NeoWiki\Domain\Value\NumberValue;
use ProfessionalWiki\NeoWiki\Domain\Value\RelationValue;

/**
 * @covers \ProfessionalWiki\NeoWiki\Domain\PropertyType\Types\RelationType
 */
class RelationTypeValidateTest extends TestCase {

	private RelationType $type;

	protected function setUp(): void {
		$this->type = new RelationType( TestSources::newSchemaReferenceParser() );
	}

	public function testOptionalAndEmptyReturnsNoViolations(): void {
		$violations = $this->type->validate( new RelationValue(), $this->newProperty( required: false ) );

		$this->assertSame( [], $violations );
	}

	public function testRequiredAndEmptyReturnsRequiredViolation(): void {
		$violations = $this->type->validate( new RelationValue(), $this->newProperty( required: true ) );

		$this->assertCount( 1, $violations );
		$this->assertSame( 'required', $violations[0]->code );
		$this->assertNull( $violations[0]->propertyName );
		$this->assertNull( $violations[0]->valuePartIndex );
	}

	public function testRequiredAndNonRelationValueReturnsRequired(): void {
		$violations = $this->type->validate( new NumberValue( 42 ), $this->newProperty( required: true ) );

		$this->assertCount( 1, $violations );
		$this->assertSame( 'required', $violations[0]->code );
	}

	public function testRequiredAndNonEmptyReturnsNoViolations(): void {
		$relation = new Relation(
			id: new RelationId( 'r123456789abcde' ),
			targetId: new SubjectId( 's12345678abcdef' ),
		);

		$violations = $this->type->validate( new RelationValue( $relation ), $this->newProperty( required: true ) );

		$this->assertSame( [], $violations );
	}

	public function testUniqueItemsDetectsRepeatedTargetsRegardlessOfRelationId(): void {
		$definition = PropertyDefinition::fromJson(
			[ 'type' => 'relation', 'targetSchemas' => [ 'PhoneNumber' ], 'multiple' => true,
				'uniqueItems' => [ 'severity' => 'error' ] ],
			TestSources::newPropertyTypeRegistry(),
		);
		$value = new RelationValue(
			new Relation( new RelationId( 'r123456789abcde' ), new SubjectId( 's12345678abcdef' ) ),
			new Relation( new RelationId( 'r223456789abcde' ), new SubjectId( 's12345678abcdef' ) ),
		);

		$violations = $this->type->validate( $value, $definition );

		$this->assertCount( 1, $violations );
		$this->assertSame( 'unique', $violations[0]->code );
		$this->assertSame( Severity::Error, $violations[0]->severity );
	}

	public function testDistinctTargetsAndUnconfiguredDuplicatesAreAllowed(): void {
		$first = new Relation( new RelationId( 'r123456789abcde' ), new SubjectId( 's12345678abcdef' ) );
		$second = new Relation( new RelationId( 'r223456789abcde' ), new SubjectId( 's22345678abcdef' ) );
		$repeat = new Relation( new RelationId( 'r323456789abcde' ), $first->targetId );
		$otherSource = new Relation( new RelationId( 'r423456789abcde' ), new SubjectId( 'otherwiki:s12345678abcdef' ) );
		$base = [ 'type' => 'relation', 'targetSchemas' => [ 'PhoneNumber' ], 'multiple' => true ];
		$types = TestSources::newPropertyTypeRegistry();

		$this->assertSame( [], $this->type->validate(
			new RelationValue( $first, $second ), PropertyDefinition::fromJson( $base + [ 'uniqueItems' => true ], $types )
		) );
		$this->assertSame( [], $this->type->validate(
			new RelationValue( $first, $otherSource ), PropertyDefinition::fromJson( $base + [ 'uniqueItems' => true ], $types )
		) );
		$this->assertSame( [], $this->type->validate(
			new RelationValue( $first, $repeat ), PropertyDefinition::fromJson( $base, $types )
		) );
	}

	private function newProperty( bool $required ): RelationProperty {
		return RelationProperty::fromPartialJson(
			new PropertyCore( description: '', required: $required, default: null ),
			[ 'targetSchemas' => [ 'Person' ], 'multiple' => false ],
			TestSources::newSchemaReferenceParser(),
		);
	}

}
