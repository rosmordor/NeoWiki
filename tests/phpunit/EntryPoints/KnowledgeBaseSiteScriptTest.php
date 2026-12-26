<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Tests\EntryPoints;

use Peast\Peast;
use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
class KnowledgeBaseSiteScriptTest extends TestCase {

	public function testSiteScriptPassesResourceLoaderValidation(): void {
		$script = file_get_contents( dirname( __DIR__, 3 ) . '/KnowledgeBase/MediaWiki/Common.js' );
		$this->assertIsString( $script );
		$this->assertNotNull( Peast::ES2016( $script )->parse() );
	}

}
