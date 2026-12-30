<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\EntryPoints\REST;

use File;
use InvalidArgumentException;
use JsonException;
use LocalFile;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Permissions\Authority;
use MediaWiki\Rest\Response;
use MediaWiki\Rest\SimpleHandler;
use MediaWiki\Rest\Stream;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use ProfessionalWiki\NeoWiki\Domain\Page\PageId;
use ProfessionalWiki\NeoWiki\EntryPoints\Content\SubjectContent;
use ProfessionalWiki\NeoWiki\Media\ManagedMediaApiClient;
use ProfessionalWiki\NeoWiki\Media\ManagedMediaMetadataReader;
use ProfessionalWiki\NeoWiki\Media\SubjectMediaReferenceChecker;
use ProfessionalWiki\NeoWiki\NeoWikiExtension;
use ProfessionalWiki\NeoWiki\Persistence\MediaWiki\Subject\MediaWikiSubjectRepository;
use RuntimeException;
use Wikimedia\ParamValidator\ParamValidator;

class GetManagedMediaApi extends SimpleHandler {

	use ReadOnlyEndpoint;

	public function run( int $pageId, int $revisionId, string $referenceId ): Response {
		$content = $this->readableSubjectContent( $pageId, $revisionId );
		if ( $content === null || !SubjectMediaReferenceChecker::contains( $content->getText(), $referenceId ) ) {
			return $this->notFoundResponse();
		}

		$records = $this->readMetadataRecords( $referenceId );
		if ( $records instanceof Response ) {
			return $records;
		}
		if ( $records === null ) {
			return $this->notFoundResponse();
		}

		return $this->responseForRecords( $records );
	}

	private function readableSubjectContent( int $pageId, int $revisionId ): ?SubjectContent {
		$revision = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionById( $revisionId );
		if ( $revision === null || $revision->getPageId() !== $pageId ) {
			return null;
		}

		$authority = $this->getAuthority();
		$extension = NeoWikiExtension::getInstance();
		if (
			!$extension->newPageReadAuthorizer( $authority )->authorizeReadByPageId( new PageId( $pageId ) ) ||
			!$extension->getRevisionPolicy()->revisionIsReadableBy( $revision, $authority )
		) {
			return null;
		}

		$content = $revision->getContent(
			MediaWikiSubjectRepository::SLOT_NAME,
			RevisionRecord::FOR_THIS_USER,
			$authority
		);
		return $content instanceof SubjectContent ? $content : null;
	}

	/**
	 * @return array{
	 *     reference: array{referenceId:string,managedFileId:string,version:string,fingerprint:string},
	 *     managedFile: array{managedFileId:string,fileTitle:string,schema:string,originalSubject:string,mediaId:string,fileName:string}
	 * }|Response|null
	 */
	private function readMetadataRecords( string $referenceId ): array|Response|null {
		try {
			$reader = $this->newMetadataReader();
		} catch ( InvalidArgumentException | RuntimeException $exception ) {
			return $this->metadataUnavailableResponse( $exception );
		}

		try {
			return $reader->read( $referenceId );
		} catch ( InvalidArgumentException ) {
			return null;
		} catch ( JsonException | RuntimeException $exception ) {
			return $this->metadataUnavailableResponse( $exception );
		}
	}

	protected function newMetadataReader(): ManagedMediaMetadataReader {
		$endpoint = getenv( 'NEOWIKI_METADATA_API_URL' );
		$username = getenv( 'NEOWIKI_METADATA_SERVICE_USERNAME' );
		$password = getenv( 'NEOWIKI_METADATA_SERVICE_PASSWORD' );
		if ( !is_string( $endpoint ) || !is_string( $username ) || !is_string( $password ) ) {
			throw new RuntimeException( 'Managed media metadata service configuration is incomplete.' );
		}

		$services = MediaWikiServices::getInstance();
		$client = new ManagedMediaApiClient( $endpoint, $services->getHttpRequestFactory() );
		$client->login( $username, $password );

		return new ManagedMediaMetadataReader( [ $client, 'request' ] );
	}

	/**
	 * @param array{
	 *     reference: array{referenceId:string,managedFileId:string,version:string,fingerprint:string},
	 *     managedFile: array{managedFileId:string,fileTitle:string,schema:string,originalSubject:string,mediaId:string,fileName:string}
	 * } $records
	 */
	private function responseForRecords( array $records ): Response {
		$authority = $this->getAuthority();
		$services = MediaWikiServices::getInstance();
		$title = $services->getTitleFactory()->newFromText( $records['managedFile']['fileTitle'] );
		if (
			$title === null ||
			$title->getNamespace() !== NS_FILE ||
			!$authority->authorizeRead( 'read', $title ) ||
			!$title->exists()
		) {
			return $this->notFoundResponse();
		}

		$file = $this->getSelectedFileVersion(
			$services->getRepoGroup(),
			$title,
			$records['reference']['version'],
			$authority
		);
		if ( $file === null ) {
			return $this->notFoundResponse();
		}

		return $this->verifiedFileResponse( $file, $records['reference']['fingerprint'] )
			?? $this->notFoundResponse();
	}

	private function verifiedFileResponse( LocalFile $file, string $expectedFingerprint ): ?Response {
		$path = $file->getLocalRefPath();
		if ( !is_string( $path ) || !is_file( $path ) ) {
			return null;
		}
		$stream = fopen( $path, 'rb' );
		if ( $stream === false ) {
			return null;
		}

		$stat = fstat( $stream );
		$hashContext = hash_init( 'sha256' );
		if (
			hash_update_stream( $hashContext, $stream ) === false ||
			!rewind( $stream ) ||
			!is_array( $stat ) ||
			!is_int( $stat['size'] ?? null )
		) {
			fclose( $stream );
			return null;
		}
		$fingerprint = 'sha256:' . hash_final( $hashContext );
		if ( !hash_equals( $expectedFingerprint, $fingerprint ) ) {
			fclose( $stream );
			return null;
		}

		$response = new Response( new Stream( $stream ) );
		$response->setHeader( 'Content-Type', $file->getMimeType() ?: 'application/octet-stream' );
		$response->setHeader( 'Content-Length', (string)$stat['size'] );
		$response->setHeader( 'Content-Disposition', 'inline' );
		$response->setHeader( 'Cache-Control', 'private, no-store' );
		$response->setHeader( 'X-Content-Type-Options', 'nosniff' );
		$response->setHeader( 'Content-Security-Policy', "sandbox; default-src 'none'" );

		return $response;
	}

	private function getSelectedFileVersion(
		\RepoGroup $repoGroup,
		Title $title,
		string $version,
		Authority $authority
	): ?LocalFile {
		$currentFile = $repoGroup->findFile( $title );
		if ( $currentFile instanceof LocalFile && $currentFile->exists() && $currentFile->getTimestamp() === $version ) {
			return $currentFile;
		}

		$archiveFile = $repoGroup->getLocalRepo()->newFromArchiveName(
			$title,
			$version . '!' . $title->getDBkey()
		);
		if (
			!$archiveFile->exists() ||
			$archiveFile->getTimestamp() !== $version ||
			!$archiveFile->userCan( File::DELETED_FILE, $authority )
		) {
			return null;
		}

		return $archiveFile;
	}

	private function notFoundResponse(): Response {
		return $this->getResponseFactory()->createHttpError( 404, [
			'message' => 'Media not found.',
		] );
	}

	private function metadataUnavailableResponse(
		RuntimeException|InvalidArgumentException|JsonException $exception
	): Response {
		LoggerFactory::getInstance( 'NeoWiki' )->error(
			'Managed media metadata service is unavailable: {message}',
			[
				'message' => $exception->getMessage(),
				'exception' => $exception,
			]
		);

		return $this->getResponseFactory()->createHttpError( 503, [
			'message' => 'Media is temporarily unavailable.',
		] );
	}

	public function getParamSettings(): array {
		return [
			'pageId' => [
				self::PARAM_SOURCE => 'path',
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_REQUIRED => true,
				self::PARAM_DESCRIPTION => 'MediaWiki page ID containing the Subject.',
			],
			'revisionId' => [
				self::PARAM_SOURCE => 'path',
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_REQUIRED => true,
				self::PARAM_DESCRIPTION => 'Readable Subject page revision that contains the reference.',
			],
			'referenceId' => [
				self::PARAM_SOURCE => 'path',
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true,
				self::PARAM_DESCRIPTION => 'Opaque media reference ID.',
			],
		];
	}

}
