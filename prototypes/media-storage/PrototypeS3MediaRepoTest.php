<?php

use Aws\S3\S3Client;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\FileBackend\FileBackendGroup;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\FileBackend\FileBackend;
use Wikimedia\Mime\MimeAnalyzer;

require_once __DIR__ . '/PrototypeMediaRepo.php';
require_once __DIR__ . '/PrototypeS3MediaBackend.php';

/**
 * @group Database
 * @coversNothing
 */
class PrototypeS3MediaRepoTest extends ApiTestCase {
	private S3Client $client;
	private string $bucket;
	private PrototypeMediaRepo $repo;

	protected function setUp(): void {
		parent::setUp();
		if (
			getenv( 'NEOWIKI_MEDIA_S3_PROTOTYPE' ) !== '1' ||
			getenv( 'NEOWIKI_MEDIA_S3_ENDPOINT' ) !== 'http://s3:9090' ||
			!getenv( 'NEOWIKI_MEDIA_S3_KEY' ) || !getenv( 'NEOWIKI_MEDIA_S3_SECRET' ) ||
			!str_starts_with( realpath( MW_CONFIG_FILE ) ?: '', '/tmp/neowiki-media-prototype-' ) ||
			$this->getDb()->getType() !== 'sqlite'
		) {
			$this->markTestSkipped( 'Run only against the isolated S3 prototype wiki and test server.' );
		}

		$credentials = [ 'key' => getenv( 'NEOWIKI_MEDIA_S3_KEY' ), 'secret' => getenv( 'NEOWIKI_MEDIA_S3_SECRET' ) ];
		$this->client = new S3Client( [
			'version' => '2006-03-01',
			'region' => 'us-east-1',
			'endpoint' => 'http://s3:9090',
			'use_path_style_endpoint' => true,
			'credentials' => $credentials,
		] );
		$this->bucket = 'neowiki-prototype-' . bin2hex( random_bytes( 8 ) );
		$this->client->createBucket( [ 'Bucket' => $this->bucket ] );
		$wikiId = WikiMap::getCurrentWikiId();
		$backend = new PrototypeS3MediaBackend( [
			'name' => 'prototype-s3',
			'wikiId' => $wikiId,
			'awsKey' => $credentials['key'],
			'awsSecret' => $credentials['secret'],
			'awsRegion' => 'us-east-1',
			'awsHttps' => false,
			'endpoint' => 'http://s3:9090',
			'use_path_style_endpoint' => true,
			'privateWiki' => true,
			'useACL' => false,
			'containerPaths' => [
				"$wikiId-prototype-public" => $this->bucket,
				"$wikiId-prototype-thumb" => $this->bucket . '/thumb',
				"$wikiId-prototype-deleted" => $this->bucket . '/deleted',
				"$wikiId-prototype-temp" => $this->bucket . '/temp',
				"$wikiId-prototype-transcoded" => $this->bucket . '/transcoded',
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
				str_starts_with( $path, 'mwstore://prototype-s3/' ) ? $backend : null
		);
		$this->setService( 'FileBackendGroup', $backendGroup );
		$this->repo = $group->getLocalRepo();
		$this->setTemporaryHook( 'MovePageIsValidMove', [ PrototypeMediaMoveGuard::class, 'onMovePageIsValidMove' ] );
	}

	public function testSubjectAndOrdinaryObjectKeys(): void {
		$first = $this->upload( 'Nwp-persons-s123-m456-photo.png', 'rgb-png.png' );
		$this->upload( 'Nwp-persons-s999-m789-photo.png', 'greyscale-png.png' );
		$this->upload( 'Nwp-persons-s123-m789-photo.png', 'greyscale-png.png' );
		$this->upload( 'Nwp-organizations-s123-m456-photo.png', 'rgb-png.png' );
		$ordinary = $this->upload( 'Ordinary.png', 'rgb-png.png' );

		$this->assertSame( '/prototype/persons/s123/m456/photo.png', $first->getUrl() );
		$this->assertObjectBytes( 'persons/s123/m456/photo.png', 'rgb-png.png' );
		$this->assertObjectBytes( 'persons/s999/m789/photo.png', 'greyscale-png.png' );
		$this->assertObjectBytes( 'persons/s123/m789/photo.png', 'greyscale-png.png' );
		$this->assertObjectBytes( 'organizations/s123/m456/photo.png', 'rgb-png.png' );
		$this->assertObjectBytes( $ordinary->getRel(), 'rgb-png.png' );
	}

	public function testOpaqueFileTitleUsesDerivedManagedFileIndex(): void {
		$managedFileId = str_repeat( 'd', 32 );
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
		$this->assertObjectBytes( 'persons/s12345678901234/m456/photo.png', 'rgb-png.png' );
	}

	public function testThumbnailVersionsDeletionAndRestoration(): void {
		$file = $this->upload( 'Nwp-persons-s123-m456-photo.png', 'Png-native-test.png' );
		$thumb = $file->transform( [ 'width' => 80 ], File::RENDER_NOW | File::RENDER_FORCE );
		$this->assertFalse( $thumb->isError() );
		$this->assertStringStartsWith( '/prototype/thumb/', $thumb->getUrl() );
		$thumbKey = rawurldecode( substr( $thumb->getUrl(), strlen( '/prototype/' ) ) );
		$this->assertTrue( $this->client->doesObjectExistV2( $this->bucket, $thumbKey ) );
		$thumbnail = $this->client->getObject( [ 'Bucket' => $this->bucket, 'Key' => $thumbKey ] );
		$dimensions = getimagesizefromstring( (string)$thumbnail['Body'] );
		$this->assertIsArray( $dimensions );
		$this->assertSame( [ 80, 57 ], array_slice( $dimensions, 0, 2 ) );
		$file->purgeThumbnails();
		$this->assertFalse( $this->client->doesObjectExistV2( $this->bucket, $thumbKey ) );

		$file = $this->upload( 'Nwp-persons-s123-m456-photo.png', 'greyscale-png.png' );
		$archives = $this->keys( 'archive/persons/s123/m456/' );
		$this->assertCount( 1, $archives );
		$this->assertStringEndsWith( '!photo.png', $archives[0] );
		$this->assertObjectBytes( $archives[0], 'Png-native-test.png' );
		$this->assertObjectBytes( 'persons/s123/m456/photo.png', 'greyscale-png.png' );
		$archiveName = $this->getDb()->newSelectQueryBuilder()
			->select( 'oi_archive_name' )
			->from( 'oldimage' )
			->where( [ 'oi_name' => $file->getName() ] )
			->caller( __METHOD__ )->fetchField();
		$oldFile = $this->repo->newFromArchiveName( $file->getTitle(), $archiveName );
		$this->assertSame( '/prototype/' . $archives[0], rawurldecode( $oldFile->getUrl() ) );
		$this->assertSame(
			file_get_contents( MW_INSTALL_PATH . '/tests/phpunit/data/media/Png-native-test.png' ),
			file_get_contents( $oldFile->getLocalRefPath() )
		);

		$this->assertStatusGood( $file->deleteFile( 'test', $this->getTestUser()->getUser() ) );
		$this->assertFalse( $this->client->doesObjectExistV2( $this->bucket, 'persons/s123/m456/photo.png' ) );
		$this->assertSame( [], $this->keys( 'archive/persons/s123/m456/' ) );
		$deletedKeys = $this->getDb()->newSelectQueryBuilder()
			->select( 'fa_storage_key' )
			->from( 'filearchive' )
			->where( [ 'fa_name' => $file->getName(), 'fa_storage_group' => 'deleted' ] )
			->caller( __METHOD__ )->fetchFieldValues();
		$this->assertCount( 2, $deletedKeys );
		$deletedBytes = [];
		foreach ( $deletedKeys as $key ) {
			$result = $this->client->getObject( [
				'Bucket' => $this->bucket,
				'Key' => 'deleted/' . $this->repo->getDeletedHashPath( $key ) . $key,
			] );
			$deletedBytes[] = (string)$result['Body'];
		}
		$this->assertEqualsCanonicalizing( [
			file_get_contents( MW_INSTALL_PATH . '/tests/phpunit/data/media/Png-native-test.png' ),
			file_get_contents( MW_INSTALL_PATH . '/tests/phpunit/data/media/greyscale-png.png' ),
		], $deletedBytes );
		$this->assertStatusGood( $file->restore() );
		$this->assertObjectBytes( 'persons/s123/m456/photo.png', 'greyscale-png.png' );
		$archives = $this->keys( 'archive/persons/s123/m456/' );
		$this->assertCount( 1, $archives );
		$this->assertObjectBytes( $archives[0], 'Png-native-test.png' );
	}

	public function testRenameGuardAndOrdinaryApiRename(): void {
		$file = $this->upload( 'Nwp-persons-s123-m456-photo.png', 'rgb-png.png' );
		$this->assertFalse( $file->move( Title::makeTitle( NS_FILE, 'Renamed.png' ) )->isOK() );
		try {
			$this->doApiRequestWithToken( [
				'action' => 'move',
				'from' => $file->getTitle()->getPrefixedText(),
				'to' => 'File:Renamed.png',
			] );
			$this->fail( 'The API accepted a Subject-associated file rename.' );
		} catch ( ApiUsageException $error ) {
			$this->assertStringContainsString(
				'Subject-associated files cannot be renamed',
				$error->getStatusValue()->getMessages()[0]->text()
			);
		}
		$this->assertObjectBytes( 'persons/s123/m456/photo.png', 'rgb-png.png' );

		$ordinary = $this->upload( 'Ordinary.png', 'rgb-png.png' );
		$oldKey = $ordinary->getRel();
		[ $result ] = $this->doApiRequestWithToken( [
			'action' => 'move',
			'from' => $ordinary->getTitle()->getPrefixedText(),
			'to' => 'File:Ordinary renamed.png',
		] );
		$this->assertSame( 'File:Ordinary renamed.png', $result['move']['to'] );
		$renamed = $this->repo->newFile( Title::makeTitle( NS_FILE, 'Ordinary renamed.png' ) );
		$this->assertObjectBytes( $renamed->getRel(), 'rgb-png.png' );
		$this->assertFalse( $this->client->doesObjectExistV2( $this->bucket, $oldKey ) );
	}

	private function upload( string $title, string $fixture ): LocalFile {
		$file = $this->repo->newFile( Title::makeTitle( NS_FILE, $title ) );
		$source = MW_INSTALL_PATH . '/tests/phpunit/data/media/' . $fixture;
		$this->assertStatusGood(
			$file->upload( $source, 'upload', 'photo', 0, false, false, $this->getTestUser()->getUser() )
		);
		return $file;
	}

	private function assertObjectBytes( string $key, string $fixture ): void {
		$result = $this->client->getObject( [ 'Bucket' => $this->bucket, 'Key' => $key ] );
		$this->assertSame( file_get_contents( MW_INSTALL_PATH . '/tests/phpunit/data/media/' . $fixture ),
			(string)$result['Body'] );
	}

	private function keys( string $prefix ): array {
		$result = $this->client->listObjectsV2( [ 'Bucket' => $this->bucket, 'Prefix' => $prefix ] );
		return array_column( $result['Contents'] ?? [], 'Key' );
	}
}
