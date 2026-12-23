<?php

declare( strict_types = 1 );

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use ProfessionalWiki\NeoWiki\EntryPoints\Content\SubjectContent;
use ProfessionalWiki\NeoWiki\Persistence\MediaWiki\PageContentSaver;
use ProfessionalWiki\NeoWiki\Persistence\MediaWiki\PageContentSavingStatus;

require_once getenv( 'MW_INSTALL_PATH' ) . '/maintenance/Maintenance.php';

class CreateCollision extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addOption( 'extra', 'Put an additional Subject on the seeded Subject page' );
		$this->addOption( 'restore', 'Restore the test Subject page' );
	}

	public function execute(): bool {
		$user = User::newSystemUser( 'KnowledgeBase test' );
		if ( $user === null ) {
			$this->error( 'The KnowledgeBase test account is not a system user.' );
			return false;
		}
		$saver = new PageContentSaver(
			MediaWikiServices::getInstance()->getWikiPageFactory(),
			$user
		);
		$contents = [
			'mainSubject' => 'sF3KxYGDvLFSd3k',
			'subjects' => [
				'sF3KxYGDvLFSd3k' => [ 'schema' => 'Country', 'label' => 'Different country', 'statements' => [] ],
			],
		];
		if ( $this->hasOption( 'extra' ) ) {
			$contents['subjects']['s11111111111111'] = [
				'schema' => 'Country', 'label' => 'Another country', 'statements' => [],
			];
		}
		$title = $this->hasOption( 'extra' ) || $this->hasOption( 'restore' )
			? 'Subject:SF3KxYGDvLFSd3k'
			: 'Collision page';
		$status = $saver->saveContent(
			Title::newFromText( $title ),
			[ 'neo' => new SubjectContent( json_encode( $contents, JSON_THROW_ON_ERROR ) ) ],
			CommentStoreComment::newUnsavedComment( 'Create test collision' )
		);
		return in_array( $status->status, [ PageContentSavingStatus::REVISION_CREATED, PageContentSavingStatus::NO_CHANGES ], true );
	}
}

$maintClass = CreateCollision::class;
require_once RUN_MAINTENANCE_IF_MAIN;
