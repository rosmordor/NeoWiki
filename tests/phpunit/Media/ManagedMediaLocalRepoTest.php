<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Tests\Media;

use MediaWiki\Api\ApiUsageException;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\TextContent;
use MediaWiki\Rest\RequestData;
use MediaWiki\Tests\Rest\Handler\HandlerTestTrait;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\FileBackend\FileBackendGroup;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use ProfessionalWiki\NeoWiki\EntryPoints\Content\SubjectContent;
use ProfessionalWiki\NeoWiki\EntryPoints\REST\GetManagedMediaApi;
use ProfessionalWiki\NeoWiki\Media\ManagedMediaMetadataReader;
use ProfessionalWiki\NeoWiki\Media\ManagedMediaFileBackend;
use ProfessionalWiki\NeoWiki\Media\ManagedMediaIndex;
use ProfessionalWiki\NeoWiki\Media\ManagedMediaLocalRepo;
use ProfessionalWiki\NeoWiki\Media\LocalMediaStorageRoot;
use ProfessionalWiki\NeoWiki\Persistence\MediaWiki\Subject\MediaWikiSubjectRepository;
use ProfessionalWiki\NeoWiki\Tests\NeoWikiMockAuthorityTrait;
use Wikimedia\FileBackend\FileBackend;
use Wikimedia\Mime\MimeAnalyzer;

/**
 * @group Database
 */
class ManagedMediaLocalRepoTest extends ApiTestCase {

	use HandlerTestTrait;
	use NeoWikiMockAuthorityTrait;

	private string $root;
	private string $mediaRoot;
	private ManagedMediaLocalRepo $repo;

	protected function setUp(): void {
		parent::setUp();

		$this->root = $this->getNewTempDirectory();
		$this->mediaRoot = $this->root . '/private-media';
		mkdir( $this->root . '/web' );
		foreach (
			[
				$this->mediaRoot,
				$this->mediaRoot . '/thumb',
				$this->mediaRoot . '/deleted',
				$this->mediaRoot . '/temp',
				$this->mediaRoot . '/transcoded',
			] as $path
		) {
			mkdir( $path );
		}
		$this->assertSame(
			$this->mediaRoot,
			LocalMediaStorageRoot::resolve( $this->mediaRoot, $this->root . '/web' )
		);

		$id = str_repeat( 'a', 32 );
		( new ManagedMediaIndex( $this->getDb() ) )->rebuild( [ [
			'managedFileId' => $id,
			'fileTitle' => "File:Nwmf-$id.png",
			'schema' => 'persons',
			'originalSubject' => 's12345678901234',
			'mediaId' => 'm456',
			'fileName' => 'photo.png',
		] ] );

		$backend = new ManagedMediaFileBackend( [
			'name' => 'neowiki-managed-media-backend',
			'wikiId' => WikiMap::getCurrentWikiId(),
			'containerPaths' => [
				'local-public' => $this->mediaRoot,
				'local-thumb' => $this->mediaRoot . '/thumb',
				'local-deleted' => $this->mediaRoot . '/deleted',
				'local-temp' => $this->mediaRoot . '/temp',
				'local-transcoded' => $this->mediaRoot . '/transcoded',
			],
		] );

		$group = new \RepoGroup(
			[
				'class' => ManagedMediaLocalRepo::class,
				'name' => 'local',
				'backend' => $backend,
				'directory' => $this->mediaRoot,
				'url' => '/images',
				'hashLevels' => 2,
			],
			[],
			$this->getServiceContainer()->getMainWANObjectCache(),
			$this->createMock( MimeAnalyzer::class )
		);
		$this->setService( 'RepoGroup', $group );
		$backendGroup = $this->createNoOpMock( FileBackendGroup::class, [ 'backendFromPath' ] );
		$backendGroup->method( 'backendFromPath' )->willReturnCallback(
			static fn ( string $path ): ?FileBackend =>
				str_starts_with( $path, 'mwstore://neowiki-managed-media-backend/' ) ? $backend : null
		);
		$this->setService( 'FileBackendGroup', $backendGroup );
		$this->repo = $group->getLocalRepo();
		$this->setTemporaryHook(
			'MovePageIsValidMove',
			[ \ProfessionalWiki\NeoWiki\Media\ManagedMediaMoveGuard::class, 'onMovePageIsValidMove' ]
		);
	}

	public function testManagedFilesUsePrivateStorageAndOpaqueUrls(): void {
		$file = $this->upload( 'Animated_PNG_example_bouncing_beach_ball.png' );
		$thumbnail = $file->transform( [ 'width' => 80 ], \File::RENDER_NOW | \File::RENDER_FORCE );

		$this->assertFalse( $thumbnail->isError() );
		$this->assertFileExists( $thumbnail->getLocalCopyPath() );
		$this->assertStringStartsWith( '/images/thumb/', $thumbnail->getUrl() );
		$this->assertStringNotContainsString( 's12345678901234', $thumbnail->getUrl() );
		$this->assertCount(
			1,
			glob( $this->mediaRoot . '/thumb/managed/' . str_repeat( 'a', 32 ) . '/*' )
		);

		$file = $this->upload( 'greyscale-png.png' );

		$this->assertFileExists( $this->mediaRoot . '/persons/s12345678901234/m456/photo.png' );
		$this->assertCount(
			1,
			glob( $this->mediaRoot . '/archive/persons/s12345678901234/m456/*' )
		);
		$this->assertStringContainsString( 'Nwmf-' . str_repeat( 'a', 32 ), $file->getUrl() );
		$this->assertStringNotContainsString( 's12345678901234', $file->getUrl() );
	}

	public function testOrdinaryFilesKeepTheExistingRepositoryStorage(): void {
		$file = $this->repo->newFile( Title::makeTitle( NS_FILE, 'Ordinary.png' ) );
		$source = $this->fixtureCopy( 'rgb-na-png.png' );
		$status = $file->upload( $source, 'upload', 'photo', 0, false, false, $this->getTestUser()->getUser() );

		$this->assertStatusGood( $status );
		$this->assertFileExists( $this->mediaRoot . '/' . $file->getRel() );
		$this->assertFileDoesNotExist( $this->root . '/web/' . $file->getRel() );
	}

	public function testMoveIsRejectedForManagedFilesAndAllowedForOrdinaryFiles(): void {
		$managedFile = $this->upload( 'rgb-na-png.png' );

		try {
			$this->doApiRequestWithToken( [
				'action' => 'move',
				'from' => $managedFile->getTitle()->getPrefixedText(),
				'to' => 'File:Managed media renamed.png',
			] );
			$this->fail( 'The API accepted a managed media rename.' );
		} catch ( ApiUsageException $error ) {
			$this->assertStringContainsString(
				'Managed media files cannot be renamed',
				$error->getStatusValue()->getMessages()[0]->text()
			);
		}

		$ordinaryFile = $this->repo->newFile( Title::makeTitle( NS_FILE, 'Ordinary for rename.png' ) );
		$source = $this->fixtureCopy( 'rgb-na-png.png' );
		$this->assertStatusGood( $ordinaryFile->upload(
			$source,
			'upload',
			'photo',
			0,
			false,
			false,
			$this->getTestUser()->getUser()
		) );
		[ $result ] = $this->doApiRequestWithToken( [
			'action' => 'move',
			'from' => $ordinaryFile->getTitle()->getPrefixedText(),
			'to' => 'File:Ordinary renamed.png',
		] );

		$this->assertSame( 'File:Ordinary renamed.png', $result['move']['to'] );

		try {
			$this->doApiRequestWithToken( [
				'action' => 'move',
				'from' => 'File:Ordinary renamed.png',
				'to' => 'File:Nwmf-' . str_repeat( 'b', 32 ) . '.png',
			] );
			$this->fail( 'The API accepted an ordinary file rename into a reserved managed-media title.' );
		} catch ( ApiUsageException $error ) {
			$this->assertStringContainsString(
				'Managed media files cannot be renamed',
				$error->getStatusValue()->getMessages()[0]->text()
			);
		}
	}

	public function testMediaRouteServesTheAuthorizedPinnedVersion(): void {
		$file = $this->upload( 'rgb-na-png.png' );
		$source = file_get_contents( $file->getLocalRefPath() );
		$this->assertIsString( $source );
		$revision = $this->writeSubjectReference();

		$response = $this->getMediaResponse(
			$revision->getPageId(),
			$revision->getId(),
			'reference_123',
			hash( 'sha256', $source ),
			$file->getTimestamp()
		);

		$this->assertSame( 200, $response->getStatusCode() );
		$this->assertSame( $source, $response->getBody()->getContents() );
		$this->assertSame( 'private, no-store', $response->getHeaderLine( 'Cache-Control' ) );
	}

	public function testMediaRouteHidesReferencesNotInTheRequestedRevision(): void {
		$revision = $this->writeSubjectReference();

		$response = $this->getMediaResponse(
			$revision->getPageId(),
			$revision->getId(),
			'reference_other',
			str_repeat( '0', 64 )
		);

		$this->assertSame( 404, $response->getStatusCode() );
	}

	public function testMediaRouteUsesTheRequestedRevisionNotTheLatestOne(): void {
		$this->writeSubjectReference();
		$revision = $this->writeSubjectReference( includeReference: false );

		$response = $this->getMediaResponse(
			$revision->getPageId(),
			$revision->getId(),
			'reference_123',
			str_repeat( '0', 64 )
		);

		$this->assertSame( 404, $response->getStatusCode() );
	}

	public function testMediaRouteReturnsNotFoundWhenMetadataIsMissing(): void {
		$revision = $this->writeSubjectReference();

		$response = $this->getMediaResponse(
			$revision->getPageId(),
			$revision->getId(),
			'reference_123',
			str_repeat( '0', 64 ),
			metadataMissing: true
		);

		$this->assertSame( 404, $response->getStatusCode() );
	}

	public function testMediaRouteRequiresReadAccessToTheSubjectPage(): void {
		$revision = $this->writeSubjectReference();
		$authority = $this->authorityThatCannotReadPageId( $revision->getPageId() );

		$response = $this->getMediaResponse(
			$revision->getPageId(),
			$revision->getId(),
			'reference_123',
			str_repeat( '0', 64 ),
			authority: $authority
		);

		$this->assertSame( 404, $response->getStatusCode() );
	}

	public function testMediaRouteRequiresReadAccessToTheFilePage(): void {
		$file = $this->upload( 'rgb-na-png.png' );
		$revision = $this->writeSubjectReference();
		$filePageId = $file->getTitle()->getArticleID();
		$authority = $this->mockRegisteredAuthority(
			static fn ( string $permission, ?\MediaWiki\Page\PageIdentity $page = null ): bool =>
				$page === null || $page->getId() !== $filePageId
		);

		$response = $this->getMediaResponse(
			$revision->getPageId(),
			$revision->getId(),
			'reference_123',
			str_repeat( '0', 64 ),
			authority: $authority
		);

		$this->assertSame( 404, $response->getStatusCode() );
	}

	public function testMediaRouteRejectsAFingerprintMismatch(): void {
		$file = $this->upload( 'rgb-na-png.png' );
		$revision = $this->writeSubjectReference();

		$response = $this->getMediaResponse(
			$revision->getPageId(),
			$revision->getId(),
			'reference_123',
			str_repeat( '0', 64 ),
			$file->getTimestamp()
		);

		$this->assertSame( 404, $response->getStatusCode() );
	}

	public function testMediaRouteServesAnAuthorizedArchivedVersion(): void {
		$file = $this->upload( 'rgb-na-png.png', wfTimestamp( TS_MW, time() - 60 ) );
		$version = $file->getTimestamp();
		$source = file_get_contents( $file->getLocalRefPath() );
		$this->upload( 'greyscale-png.png' );
		$archiveFile = $this->repo->newFromArchiveName(
			$file->getTitle(),
			$version . '!' . $file->getName()
		);
		$this->assertTrue( $archiveFile->exists() );
		$this->assertSame( $version, $archiveFile->getTimestamp() );
		$this->assertSame( $source, file_get_contents( $archiveFile->getLocalRefPath() ) );
		$revision = $this->writeSubjectReference();

		$response = $this->getMediaResponse(
			$revision->getPageId(),
			$revision->getId(),
			'reference_123',
			hash( 'sha256', $source ),
			$version
		);

		$this->assertSame( 200, $response->getStatusCode() );
		$this->assertSame( $source, $response->getBody()->getContents() );
	}

	public function testMediaRouteHidesARevisionDeletedArchivedVersion(): void {
		$file = $this->upload( 'rgb-na-png.png', wfTimestamp( TS_MW, time() - 60 ) );
		$version = $file->getTimestamp();
		$this->upload( 'greyscale-png.png' );
		$archiveFile = $this->repo->newFromArchiveName(
			$file->getTitle(),
			$version . '!' . $file->getName()
		);
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'oldimage' )
			->set( [ 'oi_deleted' => \File::DELETED_FILE ] )
			->where( [
				'oi_name' => $file->getName(),
				'oi_archive_name' => $archiveFile->getArchiveName(),
			] )
			->caller( __METHOD__ )
			->execute();
		$revision = $this->writeSubjectReference();
		$authority = $this->mockRegisteredAuthority(
			static fn ( string $permission ): bool => !in_array(
				$permission,
				[ 'deletedtext', 'deletedhistory', 'suppressrevision', 'viewsuppressed' ],
				true
			)
		);

		$response = $this->getMediaResponse(
			$revision->getPageId(),
			$revision->getId(),
			'reference_123',
			str_repeat( '0', 64 ),
			$version,
			authority: $authority
		);

		$this->assertSame( 404, $response->getStatusCode() );
	}

	public function testMediaRouteReturnsNotFoundForAnUnavailableSelectedVersion(): void {
		$this->upload( 'rgb-na-png.png' );
		$revision = $this->writeSubjectReference();

		$response = $this->getMediaResponse(
			$revision->getPageId(),
			$revision->getId(),
			'reference_123',
			str_repeat( '0', 64 ),
			'20250101000000'
		);

		$this->assertSame( 404, $response->getStatusCode() );
	}

	public function testRestoredStorageSnapshotRetainsCurrentAndArchivedBytes(): void {
		$firstFile = $this->upload( 'rgb-na-png.png', wfTimestamp( TS_MW, time() - 60 ) );
		$archivedVersion = $firstFile->getTimestamp();
		$archivedBytes = file_get_contents( $firstFile->getLocalRefPath() );
		$this->upload( 'greyscale-png.png' );
		$currentFile = $this->repo->newFile( $firstFile->getTitle() );
		$currentBytes = file_get_contents( $currentFile->getLocalRefPath() );
		$backupRoot = $this->root . '/media-backup';
		$this->copyDirectory( $this->mediaRoot, $backupRoot );

		$displacedRoot = $this->root . '/media-before-restore';
		$this->assertTrue( rename( $this->mediaRoot, $displacedRoot ) );
		$this->assertTrue( rename( $backupRoot, $this->mediaRoot ) );

		$restoredCurrentFile = $this->repo->newFile( $firstFile->getTitle() );
		$restoredArchivedFile = $this->repo->newFromArchiveName(
			$firstFile->getTitle(),
			$archivedVersion . '!' . $firstFile->getName()
		);
		$this->assertSame( $currentBytes, file_get_contents( $restoredCurrentFile->getLocalRefPath() ) );
		$this->assertSame( $archivedBytes, file_get_contents( $restoredArchivedFile->getLocalRefPath() ) );
	}

	private function writeSubjectReference( bool $includeReference = true ): \MediaWiki\Revision\RevisionRecord {
		$wikiPage = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle(
			Title::newFromText( 'Managed media reference test' )
		);
		$updater = $wikiPage->newPageUpdater( $this->getTestSysop()->getUser() );
		$updater->setContent( 'main', new TextContent( '' ) );
		$statements = $includeReference ? [
			'portrait' => [
				'propertyType' => 'media',
				'value' => [ [ 'referenceId' => 'reference_123' ] ],
			],
		] : [];
		$updater->setContent(
			MediaWikiSubjectRepository::SLOT_NAME,
			new SubjectContent( json_encode( [
				'subjects' => [
					's12345678901234' => [
						'statements' => $statements,
					],
				],
			], JSON_THROW_ON_ERROR ) )
		);

		return $updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Create media test page' ) );
	}

	private function getMediaResponse(
		int $pageId,
		int $revisionId,
		string $referenceId,
		string $fingerprint,
		?string $version = null,
		bool $metadataMissing = false,
		?\MediaWiki\Permissions\Authority $authority = null
	): \MediaWiki\Rest\Response {
		$managedFileId = str_repeat( 'a', 32 );
		$reader = new ManagedMediaMetadataReader(
			static function ( array $params ) use (
				$managedFileId,
				$referenceId,
				$fingerprint,
				$version,
				$metadataMissing
			): array {
				if ( str_starts_with( $params['titles'], 'ManagedMediaReference-' ) ) {
					if ( $metadataMissing ) {
						return [ 'query' => [ 'pages' => [ [
							'title' => $params['titles'],
							'missing' => true,
						] ] ] ];
					}

					return self::metadataPageResponse(
						$params['titles'],
						json_encode( [
							'managedFileId' => $managedFileId,
							'version' => $version ?? '20261230123456',
							'fingerprint' => 'sha256:' . $fingerprint,
						], JSON_THROW_ON_ERROR )
					);
				}

				return self::metadataPageResponse(
					$params['titles'],
					json_encode( [
						'managedFileId' => $managedFileId,
						'fileTitle' => "File:Nwmf-$managedFileId.png",
						'schema' => 'persons',
						'originalSubject' => 's12345678901234',
						'mediaId' => 'm456',
						'fileName' => 'photo.png',
					], JSON_THROW_ON_ERROR )
				);
			}
		);
		$handler = new class( $reader ) extends GetManagedMediaApi {
			public function __construct( private ManagedMediaMetadataReader $reader ) {
			}

			protected function newMetadataReader(): ManagedMediaMetadataReader {
				return $this->reader;
			}
		};

		return $this->executeHandler(
			$handler,
			new RequestData( [
				'method' => 'GET',
				'pathParams' => [
					'pageId' => $pageId,
					'revisionId' => $revisionId,
					'referenceId' => $referenceId,
				],
			] ),
			authority: $authority
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function metadataPageResponse( string $title, string $json ): array {
		return [ 'query' => [ 'pages' => [ [
			'title' => $title,
			'revisions' => [ [
				'slots' => [ 'main' => [ '*' => $json ] ],
			] ],
		] ] ] ];
	}

	private function copyDirectory( string $source, string $destination ): void {
		mkdir( $destination );
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $source, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $items as $item ) {
			$target = $destination . substr( $item->getPathname(), strlen( $source ) );
			if ( $item->isDir() ) {
				mkdir( $target );
			} else {
				$this->assertTrue( copy( $item->getPathname(), $target ) );
			}
		}
	}

	private function upload( string $fixture, int|string $timestamp = 0 ): \LocalFile {
		$file = $this->repo->newFile( Title::makeTitle( NS_FILE, 'Nwmf-' . str_repeat( 'a', 32 ) . '.png' ) );
		$source = $this->fixtureCopy( $fixture );
		$status = $file->upload(
			$source,
			'upload',
			'photo',
			$timestamp,
			false,
			false,
			$this->getTestUser()->getUser()
		);
		$this->assertStatusGood( $status );
		return $file;
	}

	private function fixtureCopy( string $fixture ): string {
		$source = MW_INSTALL_PATH . '/tests/phpunit/data/media/' . $fixture;
		$copy = $this->getNewTempFile();
		$this->assertTrue( copy( $source, $copy ) );

		return $copy;
	}

}
