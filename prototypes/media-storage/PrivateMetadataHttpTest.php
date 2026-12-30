<?php

if ( getenv( 'NEOWIKI_PRIVATE_METADATA_HTTP_TEST' ) !== '1' ) {
	throw new RuntimeException( 'Run only inside the isolated metadata prototype.' );
}

$password = getenv( 'NEOWIKI_PROTOTYPE_PASSWORD' );
if ( !$password ) {
	throw new RuntimeException( 'The disposable administrator password is missing.' );
}

function wfPrototypeRequest( string $url, array $params, string $cookie, bool $post = false ): array {
	$params['format'] = 'json';
	$curl = curl_init( $url . ( $post ? '' : '?' . http_build_query( $params ) ) );
	curl_setopt_array( $curl, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_COOKIEFILE => $cookie,
		CURLOPT_COOKIEJAR => $cookie,
		CURLOPT_TIMEOUT => 15,
	] );
	if ( $post ) {
		curl_setopt_array( $curl, [ CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query( $params ) ] );
	}
	$body = curl_exec( $curl );
	if ( $body === false ) {
		throw new RuntimeException( 'API request failed: ' . curl_error( $curl ) );
	}
	$status = curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
	if ( $status !== 200 ) {
		throw new RuntimeException( "Unexpected API HTTP status: $status" );
	}
	try {
		return json_decode( $body, true, 512, JSON_THROW_ON_ERROR );
	} catch ( JsonException $error ) {
		throw new RuntimeException( 'API response was not JSON: ' . substr( $body, 0, 300 ), 0, $error );
	}
}

function wfPrototypeRequire( bool $condition, string $message ): void {
	if ( !$condition ) {
		throw new RuntimeException( $message );
	}
}

function wfPrototypeGetPage( string $url ): string {
	$curl = curl_init( $url );
	curl_setopt_array( $curl, [ CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15 ] );
	$body = curl_exec( $curl );
	if ( $body === false ) {
		throw new RuntimeException( 'Page request failed: ' . curl_error( $curl ) );
	}
	$status = curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
	if ( $status < 200 || $status >= 500 ) {
		throw new RuntimeException( "Unexpected page HTTP status: $status" );
	}
	return $body;
}

function wfPrototypeGetAuthorizedPage( string $url, string $cookie ): array {
	$headers = [];
	$curl = curl_init( $url );
	curl_setopt_array( $curl, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_COOKIEFILE => $cookie,
		CURLOPT_COOKIEJAR => $cookie,
		CURLOPT_TIMEOUT => 15,
		CURLOPT_HEADERFUNCTION => static function ( $curl, string $header ) use ( &$headers ): int {
			$parts = explode( ':', $header, 2 );
			if ( count( $parts ) === 2 ) {
				$headers[strtolower( trim( $parts[0] ) )] = trim( $parts[1] );
			}
			return strlen( $header );
		},
	] );
	$body = curl_exec( $curl );
	if ( $body === false ) {
		throw new RuntimeException( 'Media request failed: ' . curl_error( $curl ) );
	}
	$status = curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
	return [ $status, $headers, $body ];
}

function wfPrototypeLogin(
	string $api,
	string $cookie,
	string $password,
	string $username = 'PrototypeAdmin'
): void {
	$tokens = wfPrototypeRequest( $api, [ 'action' => 'query', 'meta' => 'tokens', 'type' => 'login' ], $cookie );
	$token = $tokens['query']['tokens']['logintoken'] ?? null;
	wfPrototypeRequire( is_string( $token ), 'Login token unavailable.' );
	$result = wfPrototypeRequest( $api, [
		'action' => 'login',
		'lgname' => $username,
		'lgpassword' => $password,
		'lgtoken' => $token,
	], $cookie, true );
	wfPrototypeRequire( ( $result['login']['result'] ?? null ) === 'Success', 'Administrator login failed.' );
}

function wfPrototypeEditPage( string $api, string $cookie, string $title, string $content ): int {
	$tokens = wfPrototypeRequest( $api, [ 'action' => 'query', 'meta' => 'tokens' ], $cookie );
	$token = $tokens['query']['tokens']['csrftoken'] ?? null;
	wfPrototypeRequire( is_string( $token ), 'Edit token unavailable.' );
	$result = wfPrototypeRequest( $api, [
		'action' => 'edit',
		'title' => $title,
		'text' => $content,
		'token' => $token,
	], $cookie, true );
	wfPrototypeRequire(
		( $result['edit']['result'] ?? null ) === 'Success',
		"Could not create $title: " . json_encode( $result, JSON_THROW_ON_ERROR )
	);
	return (int)$result['edit']['newrevid'];
}

function wfPrototypeImport( string $api, string $cookie, string $xml ): void {
	$tokens = wfPrototypeRequest( $api, [ 'action' => 'query', 'meta' => 'tokens' ], $cookie );
	$token = $tokens['query']['tokens']['csrftoken'] ?? null;
	wfPrototypeRequire( is_string( $token ), 'Import token unavailable.' );
	$path = '/tmp/neowiki-media-prototype-metadata-export.xml';
	if ( file_put_contents( $path, $xml ) === false ) {
		throw new RuntimeException( 'Could not write the disposable export.' );
	}
	$curl = curl_init( $api );
	curl_setopt_array( $curl, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_COOKIEFILE => $cookie,
		CURLOPT_COOKIEJAR => $cookie,
		CURLOPT_TIMEOUT => 15,
		CURLOPT_POST => true,
		CURLOPT_POSTFIELDS => [
			'action' => 'import',
			'format' => 'json',
			'interwikiprefix' => 'prototype',
			'token' => $token,
			'xml' => new CURLFile( $path, 'application/xml', 'metadata.xml' ),
		],
	] );
	$body = curl_exec( $curl );
	if ( $body === false ) {
		throw new RuntimeException( 'Import request failed: ' . curl_error( $curl ) );
	}
	wfPrototypeRequire( curl_getinfo( $curl, CURLINFO_RESPONSE_CODE ) === 200, 'Import HTTP request failed.' );
	$result = json_decode( $body, true, 512, JSON_THROW_ON_ERROR );
	wfPrototypeRequire( isset( $result['import'][0] ), 'Metadata import failed: ' . json_encode( $result ) );
}

function wfPrototypeUpload(
	string $api,
	string $cookie,
	string $path,
	string $filename,
	bool $ignoreWarnings = false
): array {
	$tokens = wfPrototypeRequest( $api, [ 'action' => 'query', 'meta' => 'tokens' ], $cookie );
	$token = $tokens['query']['tokens']['csrftoken'] ?? null;
	wfPrototypeRequire( is_string( $token ), 'Upload token unavailable.' );
	$curl = curl_init( $api );
	curl_setopt_array( $curl, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_COOKIEFILE => $cookie,
		CURLOPT_COOKIEJAR => $cookie,
		CURLOPT_TIMEOUT => 15,
		CURLOPT_POST => true,
		CURLOPT_POSTFIELDS => [
			'action' => 'upload',
			'format' => 'json',
			'filename' => $filename,
			'token' => $token,
			'file' => new CURLFile( $path, 'image/png', $filename ),
			'ignorewarnings' => $ignoreWarnings,
		],
	] );
	$body = curl_exec( $curl );
	if ( $body === false ) {
		throw new RuntimeException( 'Upload request failed: ' . curl_error( $curl ) );
	}
	$result = json_decode( $body, true, 512, JSON_THROW_ON_ERROR );
	wfPrototypeRequire( ( $result['upload']['result'] ?? null ) === 'Success',
		'Private file upload failed: ' . json_encode( $result ) );
	return $result['upload']['imageinfo'] ?? [];
}

function wfPrototypeRevisionDelete(
	string $api,
	string $cookie,
	string $title,
	string $timestamp
): void {
	$tokens = wfPrototypeRequest( $api, [ 'action' => 'query', 'meta' => 'tokens' ], $cookie );
	$token = $tokens['query']['tokens']['csrftoken'] ?? null;
	wfPrototypeRequire( is_string( $token ), 'Revision-delete token unavailable.' );
	$result = wfPrototypeRequest( $api, [
		'action' => 'revisiondelete',
		'type' => 'oldimage',
		'target' => $title,
		'ids' => $timestamp,
		'hide' => 'content',
		'suppress' => 'no',
		'token' => $token,
	], $cookie, true );
	wfPrototypeRequire(
		( $result['revisiondelete']['items'][0]['status'] ?? null ) === 'Success',
		'Could not hide the archived file version: ' . json_encode( $result )
	);
}

function wfPrototypeRevisionContent( array $response ): string {
	$pages = $response['query']['pages'] ?? [];
	$page = reset( $pages );
	$content = $page['revisions'][0]['slots']['main']['*'] ?? null;
	wfPrototypeRequire( is_string( $content ), 'Revision content unavailable.' );
	return $content;
}

function wfPrototypeRevisionCount( array $response ): int {
	$pages = $response['query']['pages'] ?? [];
	$page = reset( $pages );
	return count( $page['revisions'] ?? [] );
}

$subjectApi = 'http://127.0.0.1:8081/w/api.php';
$metadataApi = 'http://127.0.0.1:8082/w/api.php';
$restoreApi = 'http://127.0.0.1:8083/w/api.php';
$subjectCookie = '/tmp/neowiki-media-prototype-subject-cookie';
$subjectReaderCookie = '/tmp/neowiki-media-prototype-subject-reader-cookie';
$subjectDeniedReaderCookie = '/tmp/neowiki-media-prototype-subject-denied-reader-cookie';
$metadataCookie = '/tmp/neowiki-media-prototype-metadata-cookie';
$metadataServiceCookie = '/tmp/neowiki-media-prototype-metadata-service-cookie';
$restoreCookie = '/tmp/neowiki-media-prototype-restore-cookie';
$anonymousCookie = '/tmp/neowiki-media-prototype-anonymous-cookie';
$reference = 'opaqueReference123';
$managedFileId = str_repeat( 'a', 32 );
$fileTitle = "Nwmf-$managedFileId.png";
$prefixedFileTitle = "File:$fileTitle";
$managedFileMetadataTitle = "PrototypeManagedFile-$managedFileId";
$subject = json_encode( [ 'propertyType' => 'media', 'value' => [ [ 'referenceId' => $reference ] ] ],
	JSON_THROW_ON_ERROR );
$initialSubject = json_encode( [ 'propertyType' => 'media', 'value' => [] ], JSON_THROW_ON_ERROR );
wfPrototypeLogin( $subjectApi, $subjectCookie, $password );
wfPrototypeLogin( $subjectApi, $subjectReaderCookie, $password, 'PrototypeReader' );
wfPrototypeLogin( $metadataApi, $metadataCookie, $password );
wfPrototypeLogin( $metadataApi, $metadataServiceCookie, $password, 'PrototypeMetadataReader' );
$metadataServiceUserInfo = wfPrototypeRequest(
	$metadataApi,
	[ 'action' => 'query', 'meta' => 'userinfo', 'uiprop' => 'groups|rights' ],
	$metadataServiceCookie
);
$metadataServiceRights = $metadataServiceUserInfo['query']['userinfo']['rights'] ?? [];
wfPrototypeRequire( in_array( 'metadata-reader', $metadataServiceUserInfo['query']['userinfo']['groups'] ?? [], true ),
	'Metadata service account is missing its read-only group.' );
wfPrototypeRequire( in_array( 'read', $metadataServiceRights, true ),
	'Metadata service account cannot read protected records.' );
foreach ( [ 'edit', 'writeapi', 'delete', 'deletedtext', 'userrights' ] as $forbiddenRight ) {
	wfPrototypeRequire(
		!in_array( $forbiddenRight, $metadataServiceRights, true ),
		"Metadata service account unexpectedly has the $forbiddenRight right: " .
			json_encode( $metadataServiceUserInfo['query']['userinfo'], JSON_THROW_ON_ERROR )
	);
}
$metadataUserInfo = wfPrototypeRequest(
	$metadataApi,
	[ 'action' => 'query', 'meta' => 'userinfo', 'uiprop' => 'rights' ],
	$metadataCookie
);
wfPrototypeRequire(
	in_array( 'deletedtext', $metadataUserInfo['query']['userinfo']['rights'] ?? [], true ),
	'Metadata test administrator lacks deletedtext.'
);
$fileBytes = file_get_contents( '/var/www/html/w/tests/phpunit/data/media/rgb-png.png' );
wfPrototypeRequire( is_string( $fileBytes ), 'Private image fixture unavailable.' );
$subjectUpload = wfPrototypeUpload(
	$subjectApi,
	$subjectCookie,
	'/var/www/html/w/tests/phpunit/data/media/rgb-png.png',
	$fileTitle
);
wfPrototypeRequire( is_string( $subjectUpload['timestamp'] ?? null ), 'Subject file version unavailable.' );
$subjectImageInfo = wfPrototypeRequest( $subjectApi, [
	'action' => 'query',
	'prop' => 'imageinfo',
	'iiprop' => 'url',
	'titles' => $prefixedFileTitle,
], $subjectCookie );
$subjectImagePages = $subjectImageInfo['query']['pages'] ?? [];
$subjectImagePage = reset( $subjectImagePages );
$subjectMediaUrl = $subjectImagePage['imageinfo'][0]['url'] ?? null;
wfPrototypeRequire( is_string( $subjectMediaUrl ), 'Subject wiki image URL unavailable.' );
[ $publicUrlStatus, , $publicUrlBody ] =
	wfPrototypeGetAuthorizedPage( $subjectMediaUrl, $anonymousCookie );
wfPrototypeRequire(
	$publicUrlStatus === 404 && !str_contains( $publicUrlBody, 'PNG' ),
	'Public Subject wiki img_auth URL bypassed File-page read authorization.'
);
$upload = $subjectUpload;
wfPrototypeRequire( is_string( $upload['timestamp'] ?? null ), 'Uploaded file version unavailable.' );
$mapping = [ 'managedFileId' => $managedFileId, 'version' => $upload['timestamp'],
	'fingerprint' => 'sha256:' . hash( 'sha256', $fileBytes ) ];
$managedFileRecord = [
	'managedFileId' => $managedFileId,
	'fileTitle' => $prefixedFileTitle,
	'schema' => 'persons',
	'originalSubject' => 's12345678901234',
	'mediaId' => 'm456',
	'fileName' => 'Private-photo.png',
];
$initialMetadata = json_encode( $mapping + [ 'note' => 'Initial metadata' ], JSON_THROW_ON_ERROR );
$metadata = json_encode( $mapping, JSON_THROW_ON_ERROR );
$metadataTitle = "PrototypeMetadata-$reference";

$historicalSubjectRevision = wfPrototypeEditPage(
	$subjectApi, $subjectCookie, 'Prototype subject', $initialSubject
);
wfPrototypeEditPage( $subjectApi, $subjectCookie, 'Prototype subject', $subject );
wfPrototypeEditPage( $subjectApi, $subjectCookie, 'Prototype restricted subject', $subject );
wfPrototypeEditPage( $subjectApi, $subjectCookie, $prefixedFileTitle, 'Private media file page' );
wfPrototypeEditPage( $metadataApi, $metadataCookie, $metadataTitle, $initialMetadata );
wfPrototypeEditPage( $metadataApi, $metadataCookie, $metadataTitle, $metadata );
wfPrototypeEditPage( $metadataApi, $metadataCookie, $managedFileMetadataTitle,
	json_encode( $managedFileRecord, JSON_THROW_ON_ERROR ) );
$serviceTokenResponse = wfPrototypeRequest(
	$metadataApi, [ 'action' => 'query', 'meta' => 'tokens' ], $metadataServiceCookie
);
$serviceEdit = wfPrototypeRequest( $metadataApi, [
	'action' => 'edit',
	'title' => $managedFileMetadataTitle,
	'text' => '{}',
	'token' => $serviceTokenResponse['query']['tokens']['csrftoken'] ?? '',
], $metadataServiceCookie, true );
wfPrototypeRequire( isset( $serviceEdit['error'] ), 'Metadata service account unexpectedly edited a record.' );
$unchangedManagedFileRecord = wfPrototypeRequest(
	$metadataApi, [
		'action' => 'query', 'prop' => 'revisions', 'rvprop' => 'content', 'rvslots' => 'main',
		'titles' => $managedFileMetadataTitle,
	], $metadataCookie
);
wfPrototypeRequire(
	wfPrototypeRevisionContent( $unchangedManagedFileRecord ) === json_encode( $managedFileRecord, JSON_THROW_ON_ERROR ),
	'Denied metadata service edit changed the managed-file record.'
);
$sourceUserInfo = wfPrototypeRequest(
	$subjectApi,
	[ 'action' => 'query', 'meta' => 'userinfo', 'uiprop' => 'rights' ],
	$subjectCookie
);
wfPrototypeRequire(
	in_array( 'deletedtext', $sourceUserInfo['query']['userinfo']['rights'] ?? [], true ),
	'Subject test administrator lacks deletedtext.'
);
$subjectMediaEndpoint = 'http://127.0.0.1:8081/w/private-media.php?';
$readerMediaUrl = $subjectMediaEndpoint . http_build_query( [
	'title' => $prefixedFileTitle,
	'timestamp' => $upload['timestamp'],
] );
[ $readerStreamStatus, $readerStreamHeaders, $readerStreamBytes ] =
	wfPrototypeGetAuthorizedPage( $readerMediaUrl, $subjectReaderCookie );
wfPrototypeRequire(
	$readerStreamStatus === 200 && $readerStreamBytes === $fileBytes,
	'Authorized Subject reader could not retrieve bytes from the authenticated stream endpoint: ' .
		"HTTP $readerStreamStatus, " . strlen( $readerStreamBytes ) . ' bytes.'
);
[ $anonymousStreamStatus, , $anonymousStreamBody ] =
	wfPrototypeGetAuthorizedPage( $readerMediaUrl, $anonymousCookie );
wfPrototypeRequire(
	$anonymousStreamStatus === 404 && !str_contains( $anonymousStreamBody, 'PNG' ),
	'Anonymous reader accessed the authenticated Subject media endpoint.'
);
$revisions = [ 'action' => 'query', 'prop' => 'revisions', 'rvprop' => 'content', 'rvslots' => 'main' ];
$subjectData = wfPrototypeRequest(
	$subjectApi, $revisions + [ 'titles' => 'Prototype subject' ], $subjectCookie
);
$subjectResponse = json_encode( $subjectData, JSON_THROW_ON_ERROR );
wfPrototypeRequire( str_contains( $subjectResponse, $reference ), 'Authorized Subject read is missing the reference.' );
wfPrototypeRequire( !str_contains( $subjectResponse, $fileTitle ), 'Subject response exposes the file title.' );
wfPrototypeRequire( !str_contains( $subjectResponse, $managedFileId ),
	'Subject response exposes the managed-file ID.' );
$subjectExport = wfPrototypeRequest(
	$subjectApi, [ 'action' => 'query', 'titles' => 'Prototype subject', 'export' => 1 ], $subjectCookie
);
wfPrototypeRequire( !str_contains( json_encode( $subjectExport, JSON_THROW_ON_ERROR ), $fileTitle ),
	'Subject-only export unexpectedly contains the separate metadata.' );
wfPrototypeRequire( !str_contains( json_encode( $subjectExport, JSON_THROW_ON_ERROR ), $managedFileId ),
	'Subject-only export unexpectedly contains the managed-file ID.' );
$gatewayUrl = 'http://127.0.0.1:8084/w/media-reference.php?' . http_build_query( [
	'page' => 'Prototype subject',
	'reference' => $reference,
] );
[ $gatewayStatus, $gatewayHeaders, $gatewayBytes ] =
	wfPrototypeGetAuthorizedPage( $gatewayUrl, $subjectCookie );
wfPrototypeRequire( $gatewayStatus === 200 && $gatewayBytes === $fileBytes &&
	str_starts_with( $gatewayHeaders['content-type'] ?? '', 'image/png' ),
	'Authorized Subject reader could not retrieve the referenced private media: ' .
		"HTTP $gatewayStatus." );
wfPrototypeRequire( ( $gatewayHeaders['cache-control'] ?? '' ) === 'private, no-store' &&
	( $gatewayHeaders['vary'] ?? '' ) === 'Cookie', 'Gateway media cache headers are unsafe.' );
sleep( 1 );
$secondUpload = wfPrototypeUpload(
	$subjectApi,
	$subjectCookie,
	'/var/www/html/w/tests/phpunit/data/media/rgb-na-png.png',
	$fileTitle,
	true
);
wfPrototypeRequire( is_string( $secondUpload['timestamp'] ?? null ), 'Replacement file version unavailable.' );
wfPrototypeRequire( $secondUpload['timestamp'] !== $upload['timestamp'],
	'Replacement upload did not create a distinct timestamped version.' );
$archivedMediaUrl = $subjectMediaEndpoint . http_build_query( [
	'title' => $prefixedFileTitle,
	'timestamp' => $upload['timestamp'],
] );
[ $readerArchivedStatus, , $readerArchivedBytes ] =
	wfPrototypeGetAuthorizedPage( $archivedMediaUrl, $subjectReaderCookie );
wfPrototypeRequire(
	$readerArchivedStatus === 200 && $readerArchivedBytes === $fileBytes,
	'Authorized Subject reader could not stream the visible archived version: HTTP ' .
		$readerArchivedStatus . ', ' . strlen( $readerArchivedBytes ) . ' bytes.'
);
$beforeRevisionDelete = wfPrototypeGetAuthorizedPage( $gatewayUrl, $subjectReaderCookie );
wfPrototypeRequire(
	$beforeRevisionDelete[0] === 200 && $beforeRevisionDelete[2] === $fileBytes,
	'Gateway could not retrieve a pinned archived version before it was hidden: ' .
		'HTTP ' . $beforeRevisionDelete[0] . ', ' . strlen( $beforeRevisionDelete[2] ) . ' bytes.'
);
wfPrototypeLogin( $subjectApi, $subjectDeniedReaderCookie, $password, 'PrototypeDeniedReader' );
[ $deniedReaderStreamStatus, , $deniedReaderStreamBody ] =
	wfPrototypeGetAuthorizedPage( $readerMediaUrl, $subjectDeniedReaderCookie );
wfPrototypeRequire(
	$deniedReaderStreamStatus === 404 && $deniedReaderStreamBody === 'Media unavailable',
	'Subject reader without File-page permission accessed the authenticated media endpoint.'
);
$fileHistory = wfPrototypeRequest( $subjectApi, [
	'action' => 'query',
	'prop' => 'imageinfo',
	'iiprop' => 'timestamp|archivename|url',
	'iilimit' => 'max',
	'titles' => $prefixedFileTitle,
], $subjectCookie );
$historyPages = $fileHistory['query']['pages'] ?? [];
$historyPage = reset( $historyPages );
$archiveName = null;
$archivedUrl = null;
foreach ( $historyPage['imageinfo'] ?? [] as $historyItem ) {
	if ( ( $historyItem['timestamp'] ?? null ) === $upload['timestamp'] ) {
		$archiveName = $historyItem['archivename'] ?? null;
		$archivedUrl = $historyItem['url'] ?? null;
		break;
	}
}
wfPrototypeRequire(
	is_string( $archiveName ) && is_string( $archivedUrl ),
	'Archived file version identifier or URL unavailable before revision deletion.'
);
$archiveTimestamp = explode( '!', $archiveName, 2 )[0];
wfPrototypeRevisionDelete( $subjectApi, $subjectCookie, $prefixedFileTitle, $archiveTimestamp );
$deletedImageInfo = wfPrototypeRequest( $subjectApi, [
	'action' => 'query',
	'prop' => 'imageinfo',
	'iiprop' => 'timestamp|url',
	'iilimit' => 'max',
	'titles' => $prefixedFileTitle,
], $subjectCookie );
$deletedImageItems = reset( $deletedImageInfo['query']['pages'] )['imageinfo'] ?? [];
$hiddenVersion = null;
foreach ( $deletedImageItems as $imageInfoItem ) {
	if ( ( $imageInfoItem['timestamp'] ?? null ) === $upload['timestamp'] ) {
		$hiddenVersion = $imageInfoItem;
		break;
	}
}
wfPrototypeRequire(
	is_array( $hiddenVersion ) &&
	isset( $hiddenVersion['filehidden'] ),
	'The fixture did not hide the archived version from MediaWiki imageinfo.'
);
wfPrototypeRequire(
	!isset( $hiddenVersion['url'] ),
	'MediaWiki imageinfo exposed a URL for the revision-deleted file version.'
);
[ $deletedGatewayStatus, , $deletedGatewayBody ] =
	wfPrototypeGetAuthorizedPage( $gatewayUrl, $subjectReaderCookie );
wfPrototypeRequire(
	$deletedGatewayStatus === 404 && $deletedGatewayBody === 'Media unavailable',
	'Gateway exposed a file version hidden by revision deletion.'
);
[ $directArchivedStatus, , $directArchivedBody ] =
	wfPrototypeGetAuthorizedPage( $archivedUrl, $subjectReaderCookie );
wfPrototypeRequire(
	$directArchivedStatus === 404 && !str_contains( $directArchivedBody, 'PNG' ),
	'Subject reader accessed a native archived-file URL instead of the authenticated endpoint.'
);
[ $serviceArchivedStatus, , $serviceArchivedBytes ] =
	wfPrototypeGetAuthorizedPage( $archivedUrl, $subjectCookie );
wfPrototypeRequire(
	$serviceArchivedStatus === 404 && !str_contains( $serviceArchivedBytes, 'PNG' ),
	'Previously issued archived-file URL bypassed the Subject wiki media gate.'
);
[ $publicSubjectStatus, , $publicSubjectBody ] = wfPrototypeGetAuthorizedPage(
	'http://127.0.0.1:8081/w/api.php?' . http_build_query( $revisions + [ 'titles' => 'Prototype subject' ] ),
	$anonymousCookie
);
wfPrototypeRequire( $publicSubjectStatus === 200 && str_contains( $publicSubjectBody, $reference ),
	'The public Subject fixture is not readable by anonymous users.' );
$publicFilePage = wfPrototypeRequest(
	$subjectApi,
	$revisions + [ 'titles' => $prefixedFileTitle ],
	$anonymousCookie
);
wfPrototypeRequire( isset( $publicFilePage['error'] ), 'Anonymous reader unexpectedly read the File page.' );
[ $anonymousGatewayStatus, , $anonymousGatewayBody ] =
	wfPrototypeGetAuthorizedPage( $gatewayUrl, $anonymousCookie );
wfPrototypeRequire( $anonymousGatewayStatus === 404 && $anonymousGatewayBody === 'Media unavailable',
	'Gateway revealed media to a user who cannot read the File page.' );
$restrictedSubjectUrl = 'http://127.0.0.1:8084/w/media-reference.php?' . http_build_query( [
	'page' => 'Prototype restricted subject',
	'reference' => $reference,
] );
[ $restrictedSubjectStatus, , $restrictedSubjectBody ] =
	wfPrototypeGetAuthorizedPage( $restrictedSubjectUrl, $anonymousCookie );
wfPrototypeRequire( $restrictedSubjectStatus === 404 && $restrictedSubjectBody === 'Media unavailable',
	'Gateway revealed media to a user who cannot read the Subject.' );
$historicalGatewayUrl = $gatewayUrl . '&revision=' . $historicalSubjectRevision;
[ $historicalGatewayStatus, , $historicalGatewayBody ] =
	wfPrototypeGetAuthorizedPage( $historicalGatewayUrl, $subjectCookie );
wfPrototypeRequire( $historicalGatewayStatus === 404 && $historicalGatewayBody === 'Media unavailable',
	'Gateway resolved a reference absent from the requested historical Subject revision.' );

$requests = [
	$revisions + [ 'titles' => $metadataTitle ],
	$revisions + [ 'titles' => $managedFileMetadataTitle ],
	[ 'action' => 'query', 'titles' => $metadataTitle, 'export' => 1 ],
	[ 'action' => 'query', 'titles' => $managedFileMetadataTitle, 'export' => 1 ],
	[ 'action' => 'query', 'list' => 'allpages', 'apprefix' => 'PrototypeMetadata-' ],
	[ 'action' => 'query', 'list' => 'allpages', 'apprefix' => 'PrototypeManagedFile-' ],
	[ 'action' => 'query', 'list' => 'search', 'srsearch' => 'Private-photo' ],
];
foreach ( $requests as $params ) {
	$result = wfPrototypeRequest( $metadataApi, $params, $anonymousCookie );
	wfPrototypeRequire( ( $result['error']['code'] ?? null ) === 'readapidenied',
		'Anonymous metadata API request was not denied.' );
	$encoded = json_encode( $result, JSON_THROW_ON_ERROR );
	wfPrototypeRequire( !str_contains( $encoded, $reference ) && !str_contains( $encoded, 'Private-photo' ),
		'Denied metadata response disclosed restricted data.' );
}

$imageInfo = wfPrototypeRequest( $subjectApi, [
	'action' => 'query',
	'prop' => 'imageinfo',
	'iiprop' => 'url',
	'titles' => $prefixedFileTitle,
], $subjectCookie );
$imagePages = $imageInfo['query']['pages'] ?? [];
$imagePage = reset( $imagePages );
$mediaUrl = $imagePage['imageinfo'][0]['url'] ?? null;
wfPrototypeRequire( is_string( $mediaUrl ) && str_contains( $mediaUrl, '/w/img_auth.php/' ),
	'Private media URL does not use MediaWiki image authorization.' );
[ $anonMediaStatus, , $anonMediaBody ] = wfPrototypeGetAuthorizedPage( $mediaUrl, $anonymousCookie );
[ $adminMediaStatus, , $adminMediaBody ] =
	wfPrototypeGetAuthorizedPage( $mediaUrl, $subjectCookie );
wfPrototypeRequire(
	$anonMediaStatus === 404 && $adminMediaStatus === 404 &&
	!str_contains( $anonMediaBody, 'PNG' ) && !str_contains( $adminMediaBody, 'PNG' ),
	'Native img_auth URL bypassed the authenticated media endpoint.'
);
$currentMediaUrl = $subjectMediaEndpoint . http_build_query( [
	'title' => $prefixedFileTitle,
	'timestamp' => $secondUpload['timestamp'],
] );
[ $adminMediaStatus, $mediaHeaders, $adminMediaBytes ] =
	wfPrototypeGetAuthorizedPage( $currentMediaUrl, $subjectCookie );
wfPrototypeRequire( $adminMediaStatus === 200 && str_starts_with( $mediaHeaders['content-type'] ?? '', 'image/png' ),
	'Authorized Subject reader could not read current private media: ' . $adminMediaStatus . ' ' .
		json_encode( $mediaHeaders ) );
wfPrototypeRequire(
	$adminMediaBytes === file_get_contents( '/var/www/html/w/tests/phpunit/data/media/rgb-na-png.png' ),
	'Authenticated media endpoint did not return the current file bytes.'
);
wfPrototypeRequire( ( $mediaHeaders['cache-control'] ?? '' ) === 'private, no-store' &&
	( $mediaHeaders['vary'] ?? '' ) === 'Cookie', 'Private media response cache headers are unsafe.' );

$metadataWeb = 'http://127.0.0.1:8082/w/index.php?';
$pages = [
	[ 'title' => $metadataTitle, 'action' => 'raw' ],
	[ 'title' => $managedFileMetadataTitle, 'action' => 'raw' ],
	[ 'title' => "Special:Export/$metadataTitle" ],
	[ 'title' => "Special:Export/$managedFileMetadataTitle" ],
	[ 'title' => 'Special:AllPages', 'from' => 'PrototypeMetadata-' ],
	[ 'title' => 'Special:AllPages', 'from' => 'PrototypeManagedFile-' ],
	[ 'title' => 'Special:Search', 'search' => 'PrototypeMetadata' ],
	[ 'title' => 'Special:Search', 'search' => 'Private-photo' ],
];
foreach ( $pages as $params ) {
	$body = wfPrototypeGetPage( $metadataWeb . http_build_query( $params ) );
	wfPrototypeRequire( !str_contains( $body, 'Private-photo.png' ) && !str_contains( $body, 's12345678901234' ),
		'An anonymous page request disclosed metadata content.' );
	if ( str_starts_with( $params['title'], 'Special:AllPages' ) ||
		str_starts_with( $params['title'], 'Special:Search' )
	) {
		wfPrototypeRequire( !str_contains( $body, $reference ), 'An anonymous special page enumerated metadata.' );
	}
}

$adminMetadata = wfPrototypeRequest( $metadataApi, $revisions + [ 'titles' => $metadataTitle ], $metadataCookie );
$adminManagedFileRecord = wfPrototypeRequest(
	$metadataApi, $revisions + [ 'titles' => $managedFileMetadataTitle ], $metadataCookie
);
$export = wfPrototypeRequest(
	$metadataApi, [ 'action' => 'query', 'titles' => $metadataTitle, 'export' => 1 ], $metadataCookie
);
$managedFileExport = wfPrototypeRequest(
	$metadataApi, [ 'action' => 'query', 'titles' => $managedFileMetadataTitle, 'export' => 1 ], $metadataCookie
);
$historyRequest = [
	'action' => 'query', 'titles' => $metadataTitle, 'prop' => 'revisions', 'rvprop' => 'ids|content',
	'rvslots' => 'main', 'rvlimit' => 'max',
];
$sourceHistory = wfPrototypeRequest( $metadataApi, $historyRequest, $metadataCookie );
wfPrototypeRequire( wfPrototypeRevisionCount( $sourceHistory ) === 2, 'Source metadata history is incomplete.' );
wfPrototypeRequire(
	str_contains( json_encode( $adminMetadata, JSON_THROW_ON_ERROR ), $managedFileId ) &&
	!str_contains( json_encode( $adminMetadata, JSON_THROW_ON_ERROR ), $fileTitle ),
	'Reference record does not separate the managed-file ID from its File title.'
);
wfPrototypeRequire( str_contains( json_encode( $adminManagedFileRecord, JSON_THROW_ON_ERROR ), 'Private-photo.png' ),
	'Authorized managed-file record read failed.' );
wfPrototypeRequire( str_contains( json_encode( $managedFileExport['query']['export'] ?? null, JSON_THROW_ON_ERROR ),
	'Private-photo.png' ), 'Authorized managed-file record export failed.' );
$xml = $export['query']['export']['*'] ?? null;
wfPrototypeRequire( is_string( $xml ), 'Export did not contain XML.' );
wfPrototypeRequire( !str_contains( $xml, 'Initial metadata' ), 'Expected a current-only metadata export.' );
$historyExportUrl = 'http://127.0.0.1:8082/w/index.php?' . http_build_query( [
	'title' => "Special:Export/$metadataTitle",
	'history' => 1,
	'wpDownload' => 1,
] );
[ $historyExportStatus, , $historyXml ] = wfPrototypeGetAuthorizedPage( $historyExportUrl, $metadataCookie );
wfPrototypeRequire( $historyExportStatus === 200 && str_contains( $historyXml, 'Initial metadata' ),
	'Full-history reference metadata export failed.' );
$managedFileHistoryExportUrl = 'http://127.0.0.1:8082/w/index.php?' . http_build_query( [
	'title' => "Special:Export/$managedFileMetadataTitle",
	'history' => 1,
	'wpDownload' => 1,
] );
[ $managedFileHistoryExportStatus, , $managedFileHistoryXml ] =
	wfPrototypeGetAuthorizedPage( $managedFileHistoryExportUrl, $metadataCookie );
wfPrototypeRequire( $managedFileHistoryExportStatus === 200 &&
	str_contains( $managedFileHistoryXml, 'Private-photo.png' ), 'Managed-file metadata export failed.' );
wfPrototypeLogin( $restoreApi, $restoreCookie, $password );
$beforeImport = wfPrototypeRequest( $restoreApi, $historyRequest, $restoreCookie );
$pages = $beforeImport['query']['pages'] ?? [];
$page = reset( $pages );
wfPrototypeRequire( isset( $page['missing'] ), 'Metadata destination was not empty before import.' );
wfPrototypeImport( $restoreApi, $restoreCookie, $historyXml );
wfPrototypeImport( $restoreApi, $restoreCookie, $managedFileHistoryXml );
$restored = wfPrototypeRequest( $restoreApi, $revisions + [ 'titles' => $metadataTitle ], $restoreCookie );
wfPrototypeRequire( wfPrototypeRevisionContent( $restored ) === $metadata, 'Imported metadata changed.' );
$restoredManagedFileRecord = wfPrototypeRequest(
	$restoreApi, $revisions + [ 'titles' => $managedFileMetadataTitle ], $restoreCookie
);
wfPrototypeRequire(
	wfPrototypeRevisionContent( $restoredManagedFileRecord ) === json_encode( $managedFileRecord, JSON_THROW_ON_ERROR ),
	'Imported managed-file record changed.'
);
$restoredHistory = wfPrototypeRequest( $restoreApi, $historyRequest, $restoreCookie );
wfPrototypeRequire( wfPrototypeRevisionCount( $restoredHistory ) >= 2 &&
	str_contains( json_encode( $restoredHistory, JSON_THROW_ON_ERROR ), 'Initial metadata' ) &&
	wfPrototypeRevisionContent( $restoredHistory ) === $metadata,
	'Full-history import did not preserve the metadata revisions.' );
foreach ( $requests as $params ) {
	$deniedRestore = wfPrototypeRequest( $restoreApi, $params, $anonymousCookie );
	wfPrototypeRequire( ( $deniedRestore['error']['code'] ?? null ) === 'readapidenied',
		'Anonymous access to imported metadata was not denied.' );
}

echo "Separate disposable wikis: private metadata access and export/import passed.\n";
