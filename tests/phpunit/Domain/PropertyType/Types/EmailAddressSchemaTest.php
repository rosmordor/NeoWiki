<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Tests\Domain\PropertyType\Types;

use PHPUnit\Framework\TestCase;
use ProfessionalWiki\NeoWiki\Domain\PropertyType\Types\TextType;
use ProfessionalWiki\NeoWiki\Domain\Schema\PropertyDefinition;
use ProfessionalWiki\NeoWiki\Domain\Value\StringValue;
use ProfessionalWiki\NeoWiki\Tests\Data\TestSources;

/**
 * @coversNothing
 */
class EmailAddressSchemaTest extends TestCase {

	public function testEmailAddressPattern(): void {
		$json = json_decode(
			(string)file_get_contents( dirname( __DIR__, 5 ) . '/KnowledgeBase/Schema/EmailAddress.json' ),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		$property = PropertyDefinition::fromJson(
			$json['propertyDefinitions']['Email address'],
			TestSources::newPropertyTypeRegistry()
		);
		$type = new TextType();

		$valid = [
			'john.doe+tag@example.com',
			"o'brien@example.co.uk",
			'user@sub-domain.example',
			str_repeat( 'a', 64 ) . '@example.com',
			'a@' . str_repeat( 'b', 63 ) . '.com',
			'user@xn--bcher-kva.example',
		];
		$invalid = [
			'a..b@example.com',
			'.ab@example.com',
			'ab.@example.com',
			'a@example..com',
			'a@-example.com',
			'a@example-.com',
			'a@example.c_m',
			'a@example.123',
			'a b@example.com',
			'a@b@c.com',
			'user@example',
			str_repeat( 'a', 65 ) . '@example.com',
			'a@' . str_repeat( 'b', 64 ) . '.com',
			'a@' . str_repeat( str_repeat( 'b', 63 ) . '.', 4 ) . 'com',
			"user@example.com\n",
		];

		foreach ( $valid as $address ) {
			$this->assertSame( [], $type->validate( new StringValue( $address ), $property ), $address );
		}

		foreach ( $invalid as $address ) {
			$violations = $type->validate( new StringValue( $address ), $property );
			$this->assertSame( 'pattern-mismatch', $violations[0]->code ?? null, $address );
		}
	}

}
