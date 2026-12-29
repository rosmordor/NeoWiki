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
	return json_decode( $body, true, 512, JSON_THROW_ON_ERROR );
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

function wfPrototypeLogin( string $api, string $cookie, string $password ): void {
	$tokens = wfPrototypeRequest( $api, [ 'action' => 'query', 'meta' => 'tokens', 'type' => 'login' ], $cookie );
	$token = $tokens['query']['tokens']['logintoken'] ?? null;
	wfPrototypeRequire( is_string( $token ), 'Login token unavailable.' );
	$result = wfPrototypeRequest( $api, [
		'action' => 'login',
		'lgname' => 'PrototypeAdmin',
		'lgpassword' => $password,
		'lgtoken' => $token,
	], $cookie, true );
	wfPrototypeRequire( ( $result['login']['result'] ?? null ) === 'Success', 'Administrator login failed.' );
}

function wfPrototypeEditPage( string $api, string $cookie, string $title, string $content ): void {
	$tokens = wfPrototypeRequest( $api, [ 'action' => 'query', 'meta' => 'tokens' ], $cookie );
	$token = $tokens['query']['tokens']['csrftoken'] ?? null;
	wfPrototypeRequire( is_string( $token ), 'Edit token unavailable.' );
	$result = wfPrototypeRequest( $api, [
		'action' => 'edit',
		'title' => $title,
		'text' => $content,
		'token' => $token,
	], $cookie, true );
	wfPrototypeRequire( ( $result['edit']['result'] ?? null ) === 'Success', "Could not create $title." );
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
$metadataCookie = '/tmp/neowiki-media-prototype-metadata-cookie';
$restoreCookie = '/tmp/neowiki-media-prototype-restore-cookie';
$anonymousCookie = '/tmp/neowiki-media-prototype-anonymous-cookie';
$reference = 'opaqueReference123';
$subject = json_encode( [ 'propertyType' => 'media', 'value' => [ [ 'referenceId' => $reference ] ] ],
	JSON_THROW_ON_ERROR );
$mapping = [ 'fileTitle' => 'File:Private-photo.png', 'originalSubject' => 's123',
	'mediaId' => 'm456', 'version' => '20261229000000',
	'fingerprint' => 'sha256:' . hash( 'sha256', 'prototype file bytes' ) ];
$initialMetadata = json_encode( $mapping + [ 'note' => 'Initial metadata' ], JSON_THROW_ON_ERROR );
$metadata = json_encode( $mapping, JSON_THROW_ON_ERROR );
$metadataTitle = "PrototypeMetadata-$reference";

wfPrototypeLogin( $subjectApi, $subjectCookie, $password );
wfPrototypeLogin( $metadataApi, $metadataCookie, $password );
wfPrototypeEditPage( $subjectApi, $subjectCookie, 'Prototype subject', $subject );
wfPrototypeEditPage( $metadataApi, $metadataCookie, $metadataTitle, $initialMetadata );
wfPrototypeEditPage( $metadataApi, $metadataCookie, $metadataTitle, $metadata );

$revisions = [ 'action' => 'query', 'prop' => 'revisions', 'rvprop' => 'content', 'rvslots' => 'main' ];
$publicSubject = wfPrototypeRequest( $subjectApi, $revisions + [ 'titles' => 'Prototype subject' ], $anonymousCookie );
$subjectResponse = json_encode( $publicSubject, JSON_THROW_ON_ERROR );
wfPrototypeRequire( str_contains( $subjectResponse, $reference ), 'Subject reference is not readable.' );
wfPrototypeRequire( !str_contains( $subjectResponse, 'Private-photo.png' ), 'Subject response exposes the file title.' );
$subjectExport = wfPrototypeRequest(
	$subjectApi, [ 'action' => 'query', 'titles' => 'Prototype subject', 'export' => 1 ], $anonymousCookie
);
wfPrototypeRequire( !str_contains( json_encode( $subjectExport, JSON_THROW_ON_ERROR ), 'Private-photo.png' ),
	'Subject-only export unexpectedly contains the separate metadata.' );

$requests = [
	$revisions + [ 'titles' => $metadataTitle ],
	[ 'action' => 'query', 'titles' => $metadataTitle, 'export' => 1 ],
	[ 'action' => 'query', 'list' => 'allpages', 'apprefix' => 'PrototypeMetadata-' ],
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

$metadataWeb = 'http://127.0.0.1:8082/w/index.php?';
$pages = [
	[ 'title' => $metadataTitle, 'action' => 'raw' ],
	[ 'title' => "Special:Export/$metadataTitle" ],
	[ 'title' => 'Special:AllPages', 'from' => 'PrototypeMetadata-' ],
	[ 'title' => 'Special:Search', 'search' => 'PrototypeMetadata' ],
];
foreach ( $pages as $params ) {
	$body = wfPrototypeGetPage( $metadataWeb . http_build_query( $params ) );
	wfPrototypeRequire( !str_contains( $body, 'Private-photo.png' ) && !str_contains( $body, 's123' ),
		'An anonymous page request disclosed metadata content.' );
	if ( str_starts_with( $params['title'], 'Special:AllPages' ) ||
		str_starts_with( $params['title'], 'Special:Search' )
	) {
		wfPrototypeRequire( !str_contains( $body, $reference ), 'An anonymous special page enumerated metadata.' );
	}
}

$adminMetadata = wfPrototypeRequest( $metadataApi, $revisions + [ 'titles' => $metadataTitle ], $metadataCookie );
$export = wfPrototypeRequest(
	$metadataApi, [ 'action' => 'query', 'titles' => $metadataTitle, 'export' => 1 ], $metadataCookie
);
$historyRequest = [
	'action' => 'query', 'titles' => $metadataTitle, 'prop' => 'revisions', 'rvprop' => 'ids|content',
	'rvslots' => 'main', 'rvlimit' => 'max',
];
$sourceHistory = wfPrototypeRequest( $metadataApi, $historyRequest, $metadataCookie );
wfPrototypeRequire( wfPrototypeRevisionCount( $sourceHistory ) === 2, 'Source metadata history is incomplete.' );
wfPrototypeRequire( str_contains( json_encode( $adminMetadata, JSON_THROW_ON_ERROR ), 'Private-photo.png' ),
	'Authorized metadata read failed.' );
wfPrototypeRequire( str_contains( json_encode( $export['query']['export'] ?? null, JSON_THROW_ON_ERROR ), 'Private-photo.png' ),
	'Authorized metadata export failed.' );
$xml = $export['query']['export']['*'] ?? null;
wfPrototypeRequire( is_string( $xml ), 'Export did not contain XML.' );
wfPrototypeRequire( !str_contains( $xml, 'Initial metadata' ), 'Expected a current-only metadata export.' );
wfPrototypeLogin( $restoreApi, $restoreCookie, $password );
$beforeImport = wfPrototypeRequest( $restoreApi, $historyRequest, $restoreCookie );
$pages = $beforeImport['query']['pages'] ?? [];
$page = reset( $pages );
wfPrototypeRequire( isset( $page['missing'] ), 'Metadata destination was not empty before import.' );
wfPrototypeImport( $restoreApi, $restoreCookie, $xml );
$restored = wfPrototypeRequest( $restoreApi, $revisions + [ 'titles' => $metadataTitle ], $restoreCookie );
wfPrototypeRequire( wfPrototypeRevisionContent( $restored ) === $metadata, 'Imported metadata changed.' );
$restoredHistory = wfPrototypeRequest( $restoreApi, $historyRequest, $restoreCookie );
wfPrototypeRequire( !str_contains( json_encode( $restoredHistory, JSON_THROW_ON_ERROR ), 'Initial metadata' ),
	'The current-only export unexpectedly restored the earlier metadata revision.' );
foreach ( $requests as $params ) {
	$deniedRestore = wfPrototypeRequest( $restoreApi, $params, $anonymousCookie );
	wfPrototypeRequire( ( $deniedRestore['error']['code'] ?? null ) === 'readapidenied',
		'Anonymous access to imported metadata was not denied.' );
}

echo "Separate disposable wikis: private metadata access and export/import passed.\n";
