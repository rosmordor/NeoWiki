<?php

declare( strict_types = 1 );

use FileFetcher\FileFetcher;
use FileFetcher\SimpleFileFetcher;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use ProfessionalWiki\NeoWiki\Application\Actions\ImportPages\ImportPagesAction;
use ProfessionalWiki\NeoWiki\Application\Actions\ImportPages\ImportPresenter;
use ProfessionalWiki\NeoWiki\Application\Actions\ImportPages\LayoutContentSource;
use ProfessionalWiki\NeoWiki\Application\Actions\ImportPages\MappingContentSource;
use ProfessionalWiki\NeoWiki\Application\Actions\ImportPages\PageContentSource;
use ProfessionalWiki\NeoWiki\Application\Actions\ImportPages\SchemaContentSource;
use ProfessionalWiki\NeoWiki\Application\Actions\ImportPages\SubjectPageData;
use ProfessionalWiki\NeoWiki\Application\Actions\ImportPages\SubjectPageSource;
use ProfessionalWiki\NeoWiki\Domain\Subject\SubjectId;
use ProfessionalWiki\NeoWiki\NeoWikiExtension;
use ProfessionalWiki\NeoWiki\EntryPoints\Content\SubjectContent;
use ProfessionalWiki\NeoWiki\Persistence\ImportedPageTitlesLookup;
use ProfessionalWiki\NeoWiki\Persistence\MediaWiki\FirstRevisionAuthorPageTitlesLookup;
use ProfessionalWiki\NeoWiki\Persistence\MediaWiki\DatabaseSubjectPageIndex;
use ProfessionalWiki\NeoWiki\Persistence\MediaWiki\MediaWikiPageDeleter;
use ProfessionalWiki\NeoWiki\Persistence\MediaWiki\PageContentSaver;
use ProfessionalWiki\NeoWiki\Persistence\MediaWiki\PageContentSavingStatus;

$basePath = getenv( 'MW_INSTALL_PATH' ) ?: __DIR__ . '/../../..';
require_once $basePath . '/maintenance/Maintenance.php';

class ImportKnowledgeBase extends Maintenance implements ImportPresenter {

	private const MARKER = 'MediaWiki:KnowledgeBase/Seeded';
	private array $failures = [];

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'NeoWiki' );
		$this->addDescription( 'Seeds the Knowledge Base and removes the imported demo content' );
		$this->addOption( 'force', 'Reapply the seed and replace the seeded pages' );
	}

	public function execute(): bool {
		$services = MediaWikiServices::getInstance();
		$marker = Title::newFromText( self::MARKER );
		if ( $marker === null ) {
			$this->error( 'Invalid seed marker title' );
			return false;
		}
		$user = User::newSystemUser( 'KnowledgeBase' );
		if ( $user === null ) {
			$this->error( 'The KnowledgeBase account already exists and is not a system user.' );
			return false;
		}
		$demoUser = User::newFromName( 'NeoWiki' );
		if ( $demoUser === null ) {
			$this->error( 'Cannot resolve the NeoWiki demo importer account.' );
			return false;
		}
		$saver = new PageContentSaver( $services->getWikiPageFactory(), $user );
		$deleter = new MediaWikiPageDeleter( $services->getDeletePageFactory(), $user );
		$fetcher = new SimpleFileFetcher();
		$demoRoot = NeoWikiExtension::getInstance()->getNeoWikiRootDirectory() . '/DemoData';
		$schemas = new SchemaContentSource( __DIR__ . '/Schema', $fetcher );
		$subjects = new class( __DIR__ . '/Subject', $fetcher ) extends SubjectPageSource {
			public function __construct( private readonly string $root, private readonly FileFetcher $fetcher ) {
				parent::__construct( $root, $fetcher );
			}

			public function getSubjectPages(): array {
				$seenIds = [];
				$pages = parent::getSubjectPages();
				foreach ( new DirectoryIterator( $this->root ) as $entry ) {
					if ( !$entry->isDot() && $entry->isDir() && !$entry->isLink() ) {
						array_push( $pages, ...( new SubjectPageSource( $entry->getPathname(), $this->fetcher ) )->getSubjectPages() );
					}
				}
				return array_map(
					static function ( SubjectPageData $page ) use ( &$seenIds ): SubjectPageData {
						try {
							$data = json_decode( $page->subjectsJson, true, 512, JSON_THROW_ON_ERROR );
						} catch ( JsonException $exception ) {
							throw new RuntimeException( "Subject seed {$page->pageName}.json: invalid JSON", 0, $exception );
						}
						$id = $data['mainSubject'] ?? null;
						if ( !is_string( $id ) || !SubjectId::isValidLocalId( $id )
							|| !is_array( $data['subjects'][$id] ?? null ) ) {
							throw new RuntimeException( "Subject seed {$page->pageName}.json: invalid or missing mainSubject" );
						}
						if ( isset( $seenIds[$id] ) ) {
							throw new RuntimeException( "Subject seed {$page->pageName}.json: duplicate mainSubject $id" );
						}
						$seenIds[$id] = true;
						$name = 'Subject:' . $id;
						$title = Title::newFromText( $name );
						if ( $title === null ) {
							throw new RuntimeException( "Invalid Subject page title: $name" );
						}
						$revision = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionByTitle( $title );
						$main = $revision?->getContent( 'main', RevisionRecord::RAW );
						if ( $main !== null && !$main instanceof WikitextContent ) {
							throw new RuntimeException( "Cannot preserve non-wikitext content on $name" );
						}
						return new SubjectPageData( $name, $main?->getText() ?? $page->wikitext, $page->subjectsJson );
					},
					$pages
				);
			}
		};
		$pages = new PageContentSource( [ __DIR__ . '/Page' ], $fetcher );
		$mappings = new class( $demoRoot . '/Mapping', $fetcher ) extends MappingContentSource {
			public function getMappings(): array {
				return array_intersect_key( parent::getMappings(), [ 'EDM' => true ] );
			}
		};
		$protected = [ 'MediaWiki:Sidebar', 'Mapping:EDM', self::MARKER ];
		foreach ( array_keys( $schemas->getSchemas() ) as $name ) {
			$protected[] = 'Schema:' . $name;
		}
		foreach ( $subjects->getSubjectPages() as $page ) {
			$protected[] = $page->pageName;
		}
		foreach ( array_keys( $pages->getPageContentStrings() ) as $file ) {
			$protected[] = preg_replace( '/\.wikitext$/', '', $file );
		}
		$protectedKeys = $this->titleKeys( $protected );
		$demoKeys = $this->demoTitleKeys( $demoRoot );
		$lookup = new FirstRevisionAuthorPageTitlesLookup(
			$this->getPrimaryDB(),
			$services->getActorNormalization(),
			$services->getRevisionLookup(),
			$services->getTitleFactory(),
			$demoUser
		);
		$demoTitles = array_filter(
			$lookup->getImportedPageTitles(),
			static fn ( Title $title ): bool => isset( $demoKeys[$title->getPrefixedDBkey()] )
				&& !isset( $protectedKeys[$title->getPrefixedDBkey()] )
		);
		if ( $marker->exists() && !$this->hasOption( 'force' ) ) {
			if ( $demoTitles !== [] ) {
				$this->error( 'Demo content has been imported again. Run make seed-knowledge-base to replace it.' );
				return false;
			}
			$this->output( "Knowledge Base already seeded; preserving existing data.\n" );
			return true;
		}

		$expectedPages = [];
		foreach ( $subjects->getSubjectPages() as $page ) {
			$id = substr( $page->pageName, strlen( 'Subject:' ) );
			$title = Title::newFromText( $page->pageName );
			if ( $title === null ) {
				$this->error( "Invalid Subject page title: $page->pageName" );
				return false;
			}
			$expectedPages[$id] = $title->getArticleID();
			if ( $title->exists() ) {
				$revision = $services->getRevisionLookup()->getRevisionByTitle( $title );
				$content = $revision !== null && $revision->hasSlot( 'neo' )
					? $revision->getContent( 'neo', RevisionRecord::RAW )
					: null;
				if ( !$content instanceof SubjectContent ) {
					$this->error( "Cannot replace $page->pageName: it does not hold the seed Subject." );
					return false;
				}
				$data = json_decode( $content->getText(), true, 512, JSON_THROW_ON_ERROR );
				$ids = array_keys( $data['subjects'] ?? [] );
				if ( $ids !== [ $id ] ) {
					$this->error( "Cannot replace $page->pageName: it has additional Subjects or a different Subject." );
					return false;
				}
			}
		}
		$hosted = $this->getPrimaryDB()->newSelectQueryBuilder()
			->select( [ 'nwsp_subject_id', 'page_id' ] )
			->from( DatabaseSubjectPageIndex::TABLE )
			->join( 'page', null, 'page_id = nwsp_page_id' )
			->where( [ 'nwsp_subject_id' => array_keys( $expectedPages ) ] )
			->caller( __METHOD__ )
			->fetchResultSet();
		foreach ( $hosted as $row ) {
			if ( (int)$row->page_id !== $expectedPages[$row->nwsp_subject_id] ) {
				$this->error( "Subject ID $row->nwsp_subject_id is already hosted on another page." );
				return false;
			}
		}

		$emptyLookup = new class implements ImportedPageTitlesLookup {
			public function getImportedPageTitles(): array {
				return [];
			}
		};
		( new ImportPagesAction(
			presenter: $this,
			pageContentSaver: $saver,
			importedPageTitlesLookup: $emptyLookup,
			pageDeleter: $deleter,
			schemaContentSource: $schemas,
			subjectPageSource: $subjects,
			pageContentSource: $pages,
			moduleContentSource: new PageContentSource( [], $fetcher ),
			mediaWikiContentSource: new PageContentSource( [], $fetcher ),
			layoutContentSource: new LayoutContentSource( __DIR__ . '/NoLayouts', $fetcher ),
			mappingContentSource: $mappings,
			graphStoreProjections: [ 'EDM' ],
		) )->import();

		if ( $this->failures !== [] ) {
			$this->error( "Knowledge Base seed failed:\n" . implode( "\n", $this->failures ) );
			return false;
		}

		foreach ( $demoTitles as $title ) {
			$status = $deleter->deletePage( $title->toPageIdentity(), 'Removing NeoWiki demo content from the Knowledge Base' );
			if ( !$status->succeeded ) {
				$this->failures[] = $title->getPrefixedText() . ': ' . $status->errorMessage;
			}
		}
		if ( $this->failures !== [] ) {
			$this->error( "Could not remove all demo pages:\n" . implode( "\n", $this->failures ) );
			return false;
		}

		$status = $saver->saveContent(
			$marker,
			[ 'main' => new WikitextContent( 'Knowledge Base seed installed.' ) ],
			CommentStoreComment::newUnsavedComment( 'Mark Knowledge Base seed as installed' )
		);
		if ( !in_array( $status->status, [ PageContentSavingStatus::REVISION_CREATED, PageContentSavingStatus::NO_CHANGES ], true ) ) {
			$this->error( 'Could not save Knowledge Base seed marker: ' . $status->errorMessage );
			return false;
		}
		$this->output( "Knowledge Base seed installed.\n" );
		return true;
	}

	private function demoTitleKeys( string $root ): array {
		$directories = [
			'Schema' => 'Schema:', 'Subject' => '', 'Layout' => 'Layout:', 'Mapping' => 'Mapping:',
			'Page' => '', 'SparqlPage' => '', 'EdmSparqlPage' => '', 'Module' => 'Module:', 'MediaWiki' => 'MediaWiki:',
		];
		$titles = [];
		foreach ( $directories as $directory => $prefix ) {
			foreach ( new DirectoryIterator( "$root/$directory" ) as $file ) {
				if ( !$file->isFile() || !in_array( $file->getExtension(), [ 'json', 'wikitext', 'lua', 'css' ], true ) ) {
					continue;
				}
				$name = preg_replace( '/\.(json|wikitext|lua)$/', '', $file->getFilename() );
				$titles[] = $prefix . $name;
			}
		}
		return $this->titleKeys( $titles );
	}

	private function titleKeys( array $titles ): array {
		$keys = [];
		foreach ( $titles as $text ) {
			$title = Title::newFromText( $text );
			if ( $title === null ) {
				throw new RuntimeException( "Invalid seed title: $text" );
			}
			$keys[$title->getPrefixedDBkey()] = true;
		}
		return $keys;
	}

	public function presentDone(): void {}
	public function presentImportStarted( string $pageTitle ): void {}
	public function presentCreatedRevision( string $pageTitle ): void {}
	public function presentNoChanges( string $pageTitle ): void {}
	public function presentDeletionStarted( string $pageTitle ): void {}
	public function presentDeleted( string $pageTitle ): void {}
	public function presentImportFailed( string $pageTitle, string $errorMessage ): void {
		$this->failures[] = "$pageTitle: $errorMessage";
	}
	public function presentDeletionFailed( string $pageTitle, string $errorMessage ): void {
		$this->failures[] = "$pageTitle: $errorMessage";
	}
}

$maintClass = ImportKnowledgeBase::class;
require_once RUN_MAINTENANCE_IF_MAIN;
