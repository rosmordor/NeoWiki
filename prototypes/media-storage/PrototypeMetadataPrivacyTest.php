<?php

use MediaWiki\Api\ApiUsageException;
use MediaWiki\MainConfigNames;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\Title\Title;

/**
 * @group Database
 */
class PrototypeMetadataPrivacyTest extends ApiTestCase {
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
		$readerName = $this->getTestUser()->getUser()->getName();
		$this->setTemporaryHook(
			'getUserPermissionsErrors',
			static function ( Title $title, $user, $action, &$result ) use ( $readerName ) {
				if (
					$title->getPrefixedText() === self::TITLE &&
					$action === 'read' &&
					$user->getName() === $readerName
				) {
					$result = false;
					return false;
				}
				return true;
			}
		);
	}

	public function testReadAndExportRequirePagePermission(): void {
		$params = [
			'action' => 'query',
			'titles' => self::TITLE,
			'prop' => 'revisions',
			'rvprop' => 'content',
			'rvslots' => 'main',
		];
		[ $admin ] = $this->doApiRequest( $params, null, false, $this->getTestSysop()->getAuthority() );
		$this->assertStringContainsString( self::CONTENT, json_encode( $admin ) );
		try {
			$this->doApiRequest( $params, null, false, $this->getTestUser()->getAuthority() );
			$this->fail( 'The restricted revision was readable.' );
		} catch ( ApiUsageException $error ) {
			$this->assertStringNotContainsString( self::CONTENT, $error->getMessage() );
		}

		$params = [ 'action' => 'query', 'titles' => self::TITLE, 'export' => 1 ];
		[ $admin ] = $this->doApiRequest( $params, null, false, $this->getTestSysop()->getAuthority() );
		[ $reader ] = $this->doApiRequest( $params, null, false, $this->getTestUser()->getAuthority() );
		$this->assertStringContainsString( self::CONTENT, $admin['query']['export'] );
		$this->assertStringNotContainsString( self::CONTENT, $reader['query']['export'] );
	}

	public function testPageReadHookDoesNotProtectAllPagesEnumeration(): void {
		$params = [ 'action' => 'query', 'list' => 'allpages', 'apprefix' => self::TITLE ];
		[ $admin ] = $this->doApiRequest( $params, null, false, $this->getTestSysop()->getAuthority() );
		[ $reader ] = $this->doApiRequest( $params, null, false, $this->getTestUser()->getAuthority() );
		$this->assertStringContainsString( self::TITLE, json_encode( $admin ) );
		$this->assertStringContainsString( self::TITLE, json_encode( $reader ) );
	}

	public function testPageReadHookDoesNotFilterIndexedSearchResults(): void {
		$this->overrideConfigValue( MainConfigNames::SearchType, MockSearchEngine::class );
		MockSearchEngine::clearMockResults();
		MockSearchEngine::addMockResults(
			self::CONTENT,
			[ static fn () => new MockSearchResult( Title::newFromText( self::TITLE ) ) ]
		);
		$params = [ 'action' => 'query', 'list' => 'search', 'srsearch' => self::CONTENT ];
		[ $admin ] = $this->doApiRequest( $params, null, false, $this->getTestSysop()->getAuthority() );
		[ $reader ] = $this->doApiRequest( $params, null, false, $this->getTestUser()->getAuthority() );
		$this->assertStringContainsString( self::TITLE, json_encode( $admin ) );
		$this->assertStringContainsString( self::TITLE, json_encode( $reader ) );
	}
}
