<?php

use MediaWiki\Api\ApiUsageException;
use MediaWiki\MainConfigNames;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\Title\Title;

/**
 * @group Database
 */
class PrototypePrivateMetadataWikiTest extends ApiTestCase {
	private const TITLE = 'PrototypeMetadata-opaque-reference';
	private const CONTENT = 'PrototypeSecretFileAndSubject';

	protected function setUp(): void {
		parent::setUp();
		if (
			getenv( 'NEOWIKI_MEDIA_PROTOTYPE' ) !== '1' ||
			!str_starts_with( realpath( MW_CONFIG_FILE ) ?: '', '/tmp/neowiki-media-prototype-' ) ||
			$this->getDb()->getType() !== 'sqlite'
		) {
			$this->markTestSkipped( 'Run only against the isolated SQLite prototype wiki.' );
		}

		$this->assertStatusGood( $this->editPage(
			self::TITLE,
			self::CONTENT,
			'',
			NS_MAIN,
			$this->getTestSysop()->getAuthority()
		) );
		$this->overrideConfigValue( MainConfigNames::SearchType, MockSearchEngine::class );
		MockSearchEngine::clearMockResults();
		MockSearchEngine::addMockResults(
			self::CONTENT,
			[ static fn () => new MockSearchResult( Title::newFromText( self::TITLE ) ) ]
		);
	}

	public function testOnlyAuthorizedUsersCanReadAndEnumerateMetadata(): void {
		$requests = [
			[ 'action' => 'query', 'titles' => self::TITLE, 'prop' => 'revisions',
				'rvprop' => 'content', 'rvslots' => 'main' ],
			[ 'action' => 'query', 'titles' => self::TITLE, 'export' => 1 ],
			[ 'action' => 'query', 'list' => 'allpages', 'apprefix' => self::TITLE ],
			[ 'action' => 'query', 'list' => 'search', 'srsearch' => self::CONTENT ],
		];
		$readers = [
			$this->getTestUser()->getAuthority(),
			$this->getServiceContainer()->getUserFactory()->newAnonymous( '127.0.0.1' ),
		];

		foreach ( $requests as $params ) {
			[ $admin ] = $this->doApiRequest( $params, null, false, $this->getTestSysop()->getAuthority() );
			$this->assertStringContainsString( self::TITLE, json_encode( $admin ) );
			foreach ( $readers as $reader ) {
				try {
					$this->doApiRequest( $params, null, false, $reader );
					$this->fail( 'The metadata API was accessible to an unauthorized reader.' );
				} catch ( ApiUsageException $error ) {
					$this->assertSame( 'apierror-readapidenied', $error->getStatusValue()->getMessages()[0]->getKey() );
				}
			}
		}
	}
}
