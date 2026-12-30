<?php

function wfPrototypeSubjectMediaError( int $status ): never {
	http_response_code( $status );
	header( 'Cache-Control: no-store' );
	header( 'Content-Type: text/plain; charset=utf-8' );
	echo 'Media unavailable';
	exit;
}

if (
	getenv( 'NEOWIKI_SUBJECT_WIKI' ) !== '1' ||
	!str_starts_with(
		realpath( getenv( 'MW_CONFIG_FILE' ) ?: '' ) ?: '',
		'/tmp/neowiki-media-prototype-subject-http/'
	)
) {
	wfPrototypeSubjectMediaError( 404 );
}

require '/var/www/html/w/includes/WebStart.php';

$context = MediaWiki\Context\RequestContext::getMain();
$request = $context->getRequest();
$titleText = $request->getText( 'title' );
$version = $request->getText( 'timestamp' );
$title = Title::newFromText( $titleText );
if (
	$request->getMethod() !== 'GET' ||
	!$title ||
	$title->getNamespace() !== NS_FILE ||
	!preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $version )
) {
	wfPrototypeSubjectMediaError( 404 );
}

$authority = $context->getAuthority();
if ( !$authority->authorizeRead( 'read', $title ) ) {
	wfPrototypeSubjectMediaError( 404 );
}

$versionTimestamp = wfTimestamp( TS_MW, $version );
$repo = MediaWiki\MediaWikiServices::getInstance()->getRepoGroup()->getLocalRepo();
$currentFile = $repo->newFile( $title );
$file = null;
if (
	$currentFile->exists() &&
	wfTimestamp( TS_ISO_8601, $currentFile->getTimestamp() ) === $version
) {
	$file = $currentFile;
} else {
	$db = MediaWiki\MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();
	$archiveName = $db->newSelectQueryBuilder()
		->select( 'oi_archive_name' )
		->from( 'oldimage' )
		->where( [
			'oi_name' => $title->getDBkey(),
			'oi_timestamp' => $versionTimestamp,
		] )
		->caller( __METHOD__ )
		->fetchField();
	if ( is_string( $archiveName ) ) {
		$file = $repo->newFromArchiveName(
			$title,
			$archiveName
		);
	}
}

if (
	!$file ||
	!$file->exists() ||
	$file->isDeleted( File::DELETED_FILE ) ||
	( $file->isOld() && !$file->userCan( File::DELETED_FILE, $authority ) )
) {
	wfPrototypeSubjectMediaError( 404 );
}

$path = $file->getLocalRefPath();
if ( !is_string( $path ) || !is_file( $path ) || !is_readable( $path ) ) {
	wfPrototypeSubjectMediaError( 404 );
}
$bytes = file_get_contents( $path );
if ( $bytes === false ) {
	error_log( 'Prototype Subject media read failed.' );
	wfPrototypeSubjectMediaError( 500 );
}

header( 'Cache-Control: private, no-store' );
header( 'Vary: Cookie' );
header( 'X-Content-Type-Options: nosniff' );
header( 'Content-Type: ' . ( $file->getMimeType() ?: 'application/octet-stream' ) );
header( 'Content-Length: ' . strlen( $bytes ) );
echo $bytes;
