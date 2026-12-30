<?php

use MediaWiki\FileBackend\FileBackendGroup;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\FileBackend\FileBackend;
use Wikimedia\Mime\MimeAnalyzer;

require_once __DIR__ . '/PrototypeMediaRepo.php';
require_once __DIR__ . '/PrototypeManagedFileRecords.php';
require_once __DIR__ . '/PrototypeMetadataApiClient.php';

/**
 * @group Database
 * @coversNothing
 */
class PrototypeMediaRepoTest extends ApiTestCase {
	private string $root;
	private PrototypeMediaRepo $repo;

	protected function setUp(): void {
		parent::setUp();
		if (
			getenv( 'NEOWIKI_MEDIA_PROTOTYPE' ) !== '1' ||
			!str_starts_with( realpath( MW_CONFIG_FILE ) ?: '', '/tmp/neowiki-media-prototype-' ) ||
			$this->getDb()->getType() !== 'sqlite'
		) {
			$this->markTestSkipped( 'Run only against the isolated SQLite prototype wiki.' );
		}

		$this->root = $this->getNewTempDirectory();
		$backend = new PrototypeMediaBackend( [
			'name' => 'prototype-backend',
			'wikiId' => WikiMap::getCurrentWikiId(),
			'containerPaths' => [
				'prototype-public' => $this->root . '/public',
				'prototype-thumb' => $this->root . '/thumb',
				'prototype-deleted' => $this->root . '/deleted',
				'prototype-temp' => $this->root . '/temp',
				'prototype-transcoded' => $this->root . '/transcoded',
			],
		] );
		$group = new RepoGroup( [
			'class' => PrototypeMediaRepo::class,
			'name' => 'prototype',
			'backend' => $backend,
			'url' => '/prototype',
			'hashLevels' => 2,
		], [], $this->getServiceContainer()->getMainWANObjectCache(), $this->createMock( MimeAnalyzer::class ) );
		$this->setService( 'RepoGroup', $group );
		$backendGroup = $this->createNoOpMock( FileBackendGroup::class, [ 'backendFromPath' ] );
		$backendGroup->method( 'backendFromPath' )->willReturnCallback(
			static fn ( string $path ): ?FileBackend =>
				str_starts_with( $path, 'mwstore://prototype-backend/' ) ? $backend : null
		);
		$this->setService( 'FileBackendGroup', $backendGroup );
		$this->repo = $group->getLocalRepo();
		$this->setTemporaryHook( 'MovePageIsValidMove', [ PrototypeMediaMoveGuard::class, 'onMovePageIsValidMove' ] );
	}

	public function testUploadUsesSubjectPath(): void {
		$file = $this->repo->newFile( Title::makeTitle( NS_FILE, 'Nwp-persons-s123-m456-photo.png' ) );
		$source = MW_INSTALL_PATH . '/tests/phpunit/data/media/rgb-png.png';
		$this->assertFileExists( $source );
		$status = $file->upload( $source, 'upload', 'photo', 0, false, false, $this->getTestUser()->getUser() );
		$this->assertStatusGood( $status );
		$this->assertFileExists( $this->root . '/public/persons/s123/m456/photo.png' );
		$this->assertSame( file_get_contents( $source ), file_get_contents( $this->root . '/public/persons/s123/m456/photo.png' ) );
	}

	public function testOpaqueFileTitleUsesDerivedManagedFileIndex(): void {
		$managedFileId = str_repeat( 'a', 32 );
		$fileTitle = "Nwmf-$managedFileId.png";
		PrototypeManagedFileIndex::rebuild( [ [
			'managedFileId' => $managedFileId,
			'fileTitle' => "File:$fileTitle",
			'schema' => 'persons',
			'originalSubject' => 's12345678901234',
			'mediaId' => 'm456',
			'fileName' => 'photo.png',
		] ] );

		$file = $this->upload( $fileTitle, 'rgb-png.png' );

		$this->assertStringNotContainsString( 's12345678901234', $file->getTitle()->getPrefixedText() );
		$this->assertSame( '/prototype/persons/s12345678901234/m456/photo.png', $file->getUrl() );
		$this->assertFileExists( $this->root . '/public/persons/s12345678901234/m456/photo.png' );
	}

	public function testOpaqueFileTitleWithoutIndexRecordFailsClosed(): void {
		PrototypeManagedFileIndex::rebuild( [] );
		$file = $this->repo->newFile( Title::makeTitle( NS_FILE, 'Nwmf-' . str_repeat( 'b', 32 ) . '.png' ) );

		$this->expectException( RuntimeException::class );
		$file->getUrl();
	}

	public function testManagedFileIndexRejectsPathTraversal(): void {
		$id = str_repeat( 'c', 32 );

		$this->expectException( InvalidArgumentException::class );
		PrototypeManagedFileIndex::rebuild( [ [
			'managedFileId' => $id,
			'fileTitle' => "File:Nwmf-$id.png",
			'schema' => 'persons',
			'originalSubject' => 's12345678901234',
			'mediaId' => 'm456',
			'fileName' => '../photo.png',
		] ] );
	}

	public function testManagedFileRecordsLoadAcrossMetadataApiContinuations(): void {
		$firstId = str_repeat( 'e', 32 );
		$secondId = str_repeat( 'f', 32 );
		$firstTitle = "PrototypeManagedFile-$firstId";
		$secondTitle = "PrototypeManagedFile-$secondId";
		$record = static function ( string $id ): string {
			return json_encode( [
				'managedFileId' => $id,
				'fileTitle' => "File:Nwmf-$id.png",
				'schema' => 'persons',
				'originalSubject' => 's12345678901234',
				'mediaId' => 'm456',
				'fileName' => 'photo.png',
			], JSON_THROW_ON_ERROR );
		};
		$requests = [];
		$records = PrototypeManagedFileRecords::fromApi(
			static function ( array $params ) use (
				&$requests, $firstTitle, $secondTitle, $firstId, $secondId, $record
			): array {
				$requests[] = $params;
				if ( isset( $params['list'] ) ) {
					if ( isset( $params['apcontinue'] ) ) {
						return [ 'query' => [ 'allpages' => [ [ 'title' => $secondTitle ] ] ] ];
					}
					return [
						'query' => [ 'allpages' => [ [ 'title' => $firstTitle ] ] ],
						'continue' => [ 'continue' => '-||', 'apcontinue' => $secondTitle ],
					];
				}
				return [ 'query' => [ 'pages' => [
					[
						'title' => $firstTitle,
						'revisions' => [ [ 'slots' => [ 'main' => [ '*' => $record( $firstId ) ] ] ] ],
					],
					[
						'title' => $secondTitle,
						'revisions' => [ [ 'slots' => [ 'main' => [ '*' => $record( $secondId ) ] ] ] ],
					],
				] ] ];
			}
		);

		$this->assertSame( [ $firstId, $secondId ], array_column( $records, 'managedFileId' ) );
		$this->assertSame( $secondTitle, $requests[1]['apcontinue'] );
	}

	public function testRepositoryUsesIndexRebuiltFromProtectedMetadata(): void {
		$endpoint = getenv( 'NEOWIKI_METADATA_API_URL' );
		$username = getenv( 'NEOWIKI_METADATA_SERVICE_USERNAME' );
		$password = getenv( 'NEOWIKI_METADATA_SERVICE_PASSWORD' );
		if ( !$endpoint || !$username || !$password ) {
			$this->markTestSkipped( 'Run only when the protected metadata wiki is available.' );
		}

		$client = new PrototypeMetadataApiClient( $endpoint );
		$client->login( $username, $password );
		$records = PrototypeManagedFileRecords::fromApi( [ $client, 'request' ] );
		PrototypeManagedFileIndex::rebuild( $records );

		$managedFileId = str_repeat( 'a', 32 );
		$fileTitle = "Nwmf-$managedFileId.png";
		$record = PrototypeManagedFileIndex::getByFileTitle( $fileTitle );
		$file = $this->upload( $fileTitle, 'rgb-png.png' );
		$expectedPath = implode( '/', [
			$record['schema'],
			$record['originalSubject'],
			$record['mediaId'],
			$record['fileName'],
		] );

		$this->assertSame( '/prototype/' . $expectedPath, $file->getUrl() );
		$this->assertFileExists( $this->root . '/public/' . $expectedPath );
	}

	public function testOriginalUrlMatchesStoredPath(): void {
		$file = $this->upload( 'Nwp-persons-s123-m456-photo.png', 'Png-native-test.png' );
		$this->assertSame( '/prototype/persons/s123/m456/photo.png', $file->getUrl() );
	}

	public function testSameFilenameForDifferentSubjects(): void {
		$this->upload( 'Nwp-persons-s123-m456-photo.png', 'rgb-png.png' );
		$this->upload( 'Nwp-persons-s999-m789-photo.png', 'greyscale-png.png' );
		$this->assertFileExists( $this->root . '/public/persons/s123/m456/photo.png' );
		$this->assertFileExists( $this->root . '/public/persons/s999/m789/photo.png' );
		$this->assertNotSame(
			file_get_contents( $this->root . '/public/persons/s123/m456/photo.png' ),
			file_get_contents( $this->root . '/public/persons/s999/m789/photo.png' )
		);
	}

	public function testSameFilenameForDifferentMediaOnOneSubject(): void {
		$this->upload( 'Nwp-persons-s123-m456-photo.png', 'rgb-png.png' );
		$this->upload( 'Nwp-persons-s123-m789-photo.png', 'greyscale-png.png' );
		$this->assertFileExists( $this->root . '/public/persons/s123/m456/photo.png' );
		$this->assertFileExists( $this->root . '/public/persons/s123/m789/photo.png' );
		$this->assertNotSame(
			file_get_contents( $this->root . '/public/persons/s123/m456/photo.png' ),
			file_get_contents( $this->root . '/public/persons/s123/m789/photo.png' )
		);
	}

	public function testOrganizationPath(): void {
		$this->upload( 'Nwp-organizations-s1ab2cd3ef4gh5i-m456-photo.png', 'rgb-png.png' );
		$this->assertFileExists( $this->root . '/public/organizations/s1ab2cd3ef4gh5i/m456/photo.png' );
	}

	public function testThumbnailIsGenerated(): void {
		$file = $this->upload( 'Nwp-persons-s123-m456-photo.png', 'Png-native-test.png' );
		$thumb = $file->transform( [ 'width' => 80 ], File::RENDER_NOW | File::RENDER_FORCE );
		$this->assertFalse( $thumb->isError() );
		$this->assertFileExists( $thumb->getLocalCopyPath() );
		$this->assertStringStartsWith( '/prototype/thumb/', $thumb->getUrl() );
		$physicalPath = $this->root . '/thumb/' . substr( $thumb->getUrl(), strlen( '/prototype/thumb/' ) );
		$this->assertFileExists( $physicalPath );
		$file->purgeThumbnails();
		$this->assertFileDoesNotExist( $physicalPath );
	}

	public function testDirectRenameRejectsSubjectFileAndKeepsVersions(): void {
		$file = $this->upload( 'Nwp-persons-s123-m456-photo.png', 'rgb-png.png' );
		$file = $this->upload( 'Nwp-persons-s123-m456-photo.png', 'greyscale-png.png' );
		$this->assertCount( 1, glob( $this->root . '/public/archive/persons/s123/m456/*' ) );
		$status = $file->move( Title::makeTitle( NS_FILE, 'Nwp-persons-s123-m456-renamed.png' ) );
		$this->assertFalse( $status->isOK() );
		$this->assertFileExists( $this->root . '/public/persons/s123/m456/photo.png' );
		$this->assertFileDoesNotExist( $this->root . '/public/persons/s123/m456/renamed.png' );
		$this->assertCount( 1, glob( $this->root . '/public/archive/persons/s123/m456/*!photo.png' ) );
	}

	public function testApiRejectsSubjectFileRename(): void {
		$file = $this->upload( 'Nwp-persons-s123-m456-photo.png', 'rgb-png.png' );
		$source = $file->getTitle();
		$requests = [
			[ 'from' => $source->getPrefixedText(), 'to' => 'File:Renamed.png' ],
			[ 'from' => $source->getPrefixedText(), 'to' => 'File:Nwp-persons-s123-m456-renamed.png' ],
			[ 'fromid' => $source->getArticleID(), 'to' => 'File:Renamed by id.png' ],
		];
		foreach ( $requests as $request ) {
			try {
				$this->doApiRequestWithToken( [
					'action' => 'move',
				] + $request );
				$this->fail( 'The API accepted a Subject-associated file rename.' );
			} catch ( ApiUsageException $error ) {
				$this->assertStringContainsString(
					'Subject-associated files cannot be renamed',
					$error->getStatusValue()->getMessages()[0]->text()
				);
			}
			$this->assertFileExists( $this->root . '/public/persons/s123/m456/photo.png' );
			$this->assertTrue( $source->exists() );
			$this->assertFalse( Title::newFromText( $request['to'] )->exists() );
		}
	}

	public function testMovePageRejectsOrganizationFileRename(): void {
		$file = $this->upload( 'Nwp-organizations-s123-m456-photo.png', 'rgb-png.png' );
		$status = $this->getServiceContainer()->getMovePageFactory()
			->newMovePage( $file->getTitle(), Title::makeTitle( NS_FILE, 'Renamed.png' ) )
			->move( $this->getTestSysop()->getUser() );
		$this->assertFalse( $status->isOK() );
		$this->assertFileExists( $this->root . '/public/organizations/s123/m456/photo.png' );
		$this->assertTrue( $file->getTitle()->exists() );
	}

	public function testApiAllowsUnassociatedFileRename(): void {
		$file = $this->upload( 'Ordinary.png', 'rgb-png.png' );
		[ $result ] = $this->doApiRequestWithToken( [
			'action' => 'move',
			'from' => $file->getTitle()->getPrefixedText(),
			'to' => 'File:Ordinary renamed.png',
		] );
		$this->assertSame( 'File:Ordinary renamed.png', $result['move']['to'] );
		$renamed = $this->repo->newFile( Title::makeTitle( NS_FILE, 'Ordinary renamed.png' ) );
		$this->assertFileExists( $this->root . '/public/' . $renamed->getRel() );
	}

	public function testArchivedFileUrlMatchesStoredPath(): void {
		$this->upload( 'Nwp-persons-s123-m456-photo.png', 'rgb-png.png' );
		$file = $this->upload( 'Nwp-persons-s123-m456-photo.png', 'greyscale-png.png' );
		$archive = $this->getDb()->newSelectQueryBuilder()
			->select( 'oi_archive_name' )
			->from( 'oldimage' )
			->where( [ 'oi_name' => $file->getName() ] )
			->caller( __METHOD__ )->fetchField();
		$oldFile = $this->repo->newFromArchiveName( $file->getTitle(), $archive );
		$this->assertStringStartsWith( '/prototype/', $oldFile->getUrl() );
		$this->assertFileExists(
			$this->root . '/public/' . rawurldecode( substr( $oldFile->getUrl(), strlen( '/prototype/' ) ) )
		);
	}

	public function testUnassociatedFileKeepsMediaWikiLayout(): void {
		$file = $this->upload( 'Ordinary.png', 'rgb-png.png' );
		$this->assertFileExists( $this->root . '/public/' . $file->getRel() );
	}

	public function testDeleteAndRestore(): void {
		$file = $this->upload( 'Nwp-persons-s123-m456-photo.png', 'rgb-png.png' );
		$file = $this->upload( 'Nwp-persons-s123-m456-photo.png', 'greyscale-png.png' );
		$this->assertStatusGood( $file->deleteFile( 'test', $this->getTestUser()->getUser() ) );
		$this->assertFileDoesNotExist( $this->root . '/public/persons/s123/m456/photo.png' );
		$this->assertStatusGood( $file->restore() );
		$this->assertFileExists( $this->root . '/public/persons/s123/m456/photo.png' );
		$archive = glob( $this->root . '/public/archive/persons/s123/m456/*' );
		$this->assertCount( 1, $archive );
		$this->assertSame(
			file_get_contents( MW_INSTALL_PATH . '/tests/phpunit/data/media/greyscale-png.png' ),
			file_get_contents( $this->root . '/public/persons/s123/m456/photo.png' )
		);
		$this->assertSame(
			file_get_contents( MW_INSTALL_PATH . '/tests/phpunit/data/media/rgb-png.png' ),
			file_get_contents( $archive[0] )
		);
	}

	private function upload( string $title, string $fixture ): LocalFile {
		$file = $this->repo->newFile( Title::makeTitle( NS_FILE, $title ) );
		$source = MW_INSTALL_PATH . '/tests/phpunit/data/media/' . $fixture;
		$status = $file->upload( $source, 'upload', 'photo', 0, false, false, $this->getTestUser()->getUser() );
		$this->assertStatusGood( $status );
		return $file;
	}
}
