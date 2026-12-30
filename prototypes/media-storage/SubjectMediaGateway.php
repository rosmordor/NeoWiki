<?php

require_once __DIR__ . '/PrototypeManagedFileRecord.php';

function wfPrototypeGatewayError( int $status ): never {
	http_response_code( $status );
	header( 'Cache-Control: no-store' );
	header( 'Content-Type: text/plain; charset=utf-8' );
	echo 'Media unavailable';
	exit;
}

function wfPrototypeGatewayApi(
	string $endpoint,
	array $params,
	?string $cookieJar = null,
	?string $requestCookie = null
): array {
	$params['format'] = 'json';
	$curl = curl_init( $endpoint . ( $params['action'] === 'query' ? '?' . http_build_query( $params ) : '' ) );
	$options = [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT => 15,
	];
	if ( $cookieJar !== null ) {
		$options[CURLOPT_COOKIEFILE] = $cookieJar;
		$options[CURLOPT_COOKIEJAR] = $cookieJar;
	}
	if ( $requestCookie !== null ) {
		$options[CURLOPT_HTTPHEADER] = [ 'Cookie: ' . $requestCookie ];
	}
	if ( $params['action'] !== 'query' ) {
		$options[CURLOPT_POST] = true;
		$options[CURLOPT_POSTFIELDS] = http_build_query( $params );
	}
	curl_setopt_array( $curl, $options );
	$body = curl_exec( $curl );
	if ( $body === false || curl_getinfo( $curl, CURLINFO_RESPONSE_CODE ) !== 200 ) {
		throw new RuntimeException( 'MediaWiki API request failed.' );
	}
	return json_decode( $body, true, 512, JSON_THROW_ON_ERROR );
}

function wfPrototypeGatewayMetadataCookie( string $api, string $username, string $password ): string {
	$cookieJar = '/tmp/neowiki-media-prototype-gateway-cookie';
	$tokenResponse = wfPrototypeGatewayApi( $api, [
		'action' => 'query',
		'meta' => 'tokens',
		'type' => 'login',
	], $cookieJar );
	$token = $tokenResponse['query']['tokens']['logintoken'] ?? null;
	if ( !is_string( $token ) ) {
		throw new RuntimeException( 'Metadata service login token unavailable.' );
	}
	$result = wfPrototypeGatewayApi( $api, [
		'action' => 'login',
		'lgname' => $username,
		'lgpassword' => $password,
		'lgtoken' => $token,
	], $cookieJar );
	if ( ( $result['login']['result'] ?? null ) !== 'Success' ) {
		throw new RuntimeException( 'Metadata service login failed.' );
	}
	return $cookieJar;
}

function wfPrototypeGatewayMediaResponse(
	string $url,
	?string $requestCookie,
	string $expectedFingerprint
): ?array {
	$headers = [];
	$curl = curl_init( $url );
	$options = [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT => 30,
		CURLOPT_HEADERFUNCTION => static function ( $curl, string $header ) use ( &$headers ): int {
			$parts = explode( ':', $header, 2 );
			if ( count( $parts ) === 2 ) {
				$headers[strtolower( trim( $parts[0] ) )] = trim( $parts[1] );
			}
			return strlen( $header );
		},
	];
	if ( $requestCookie !== null ) {
		$options[CURLOPT_HTTPHEADER] = [ 'Cookie: ' . $requestCookie ];
	}
	curl_setopt_array( $curl, $options );
	$bytes = curl_exec( $curl );
	if ( $bytes === false ) {
		throw new RuntimeException( 'Private media fetch failed.' );
	}
	$status = curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
	if ( in_array( $status, [ 403, 404 ], true ) ) {
		return null;
	}
	if ( $status !== 200 ) {
		throw new RuntimeException( 'Subject media endpoint returned an unexpected status.' );
	}
	$fingerprint = 'sha256:' . hash( 'sha256', $bytes );
	if ( !hash_equals( $expectedFingerprint, $fingerprint ) ) {
		throw new RuntimeException( 'Private media fingerprint mismatch.' );
	}
	return [ $headers['content-type'] ?? 'application/octet-stream', $bytes ];
}

if (
	PHP_SAPI !== 'cli-server' ||
	getenv( 'NEOWIKI_MEDIA_GATEWAY' ) !== '1' ||
	!preg_match( '/^127\.0\.0\.1:[0-9]+$/D', $_SERVER['HTTP_HOST'] ?? '' )
) {
	throw new RuntimeException( 'The media gateway is only available to its isolated loopback test.' );
}

$queryString = parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY );
$queryParameters = [];
if ( is_string( $queryString ) ) {
	parse_str( $queryString, $queryParameters );
}
$referenceId = $queryParameters['reference'] ?? '';
$subjectTitle = $queryParameters['page'] ?? '';
$revisionId = $queryParameters['revision'] ?? null;
if (
	!is_string( $referenceId ) ||
	!preg_match( '/^[A-Za-z0-9_-]{1,128}$/D', $referenceId ) ||
	!is_string( $subjectTitle ) ||
	$subjectTitle === '' ||
	( $revisionId !== null && ( !is_string( $revisionId ) || !ctype_digit( $revisionId ) ) )
) {
	wfPrototypeGatewayError( 404 );
}

$subjectApi = getenv( 'NEOWIKI_SUBJECT_API_URL' );
$subjectMediaEndpoint = getenv( 'NEOWIKI_SUBJECT_MEDIA_ENDPOINT_URL' );
$metadataApi = getenv( 'NEOWIKI_METADATA_API_URL' );
$serviceUsername = getenv( 'NEOWIKI_METADATA_SERVICE_USERNAME' );
$servicePassword = getenv( 'NEOWIKI_METADATA_SERVICE_PASSWORD' );
if ( !$subjectApi || !$subjectMediaEndpoint || !$metadataApi || !$serviceUsername || !$servicePassword ) {
	wfPrototypeGatewayError( 503 );
}

try {
	$subjectRequest = [
		'action' => 'query',
		'prop' => 'revisions',
		'rvprop' => 'ids|content',
		'rvslots' => 'main',
	];
	if ( $revisionId === null ) {
		$subjectRequest['titles'] = $subjectTitle;
		$subjectRequest['rvlimit'] = 1;
	} else {
		$subjectRequest['revids'] = $revisionId;
	}
	$source = wfPrototypeGatewayApi(
		$subjectApi,
		$subjectRequest,
		null,
		$_SERVER['HTTP_COOKIE'] ?? null
	);
	$pages = $source['query']['pages'] ?? [];
	$page = reset( $pages );
	if (
		!is_array( $page ) ||
		isset( $page['missing'] ) ||
		str_replace( '_', ' ', $page['title'] ?? '' ) !== str_replace( '_', ' ', $subjectTitle )
	) {
		wfPrototypeGatewayError( 404 );
	}
	$revision = $page['revisions'][0] ?? null;
	$subjectJson = $revision['slots']['main']['*'] ?? $revision['slots']['main']['content'] ?? null;
	$data = is_string( $subjectJson ) ? json_decode( $subjectJson, true ) : null;
	$hasReference = false;
	if ( is_array( $data['value'] ?? null ) ) {
		foreach ( $data['value'] as $mediaValue ) {
			if ( is_array( $mediaValue ) && ( $mediaValue['referenceId'] ?? null ) === $referenceId ) {
				$hasReference = true;
				break;
			}
		}
	}
	if ( !$hasReference ) {
		wfPrototypeGatewayError( 404 );
	}

	$metadataCookie = wfPrototypeGatewayMetadataCookie( $metadataApi, $serviceUsername, $servicePassword );
	$metadataResponse = wfPrototypeGatewayApi( $metadataApi, [
		'action' => 'query',
		'titles' => "PrototypeMetadata-$referenceId",
		'prop' => 'revisions',
		'rvprop' => 'content',
		'rvslots' => 'main',
	], $metadataCookie );
	$metadataPages = $metadataResponse['query']['pages'] ?? [];
	$metadataPage = reset( $metadataPages );
	$metadataJson = $metadataPage['revisions'][0]['slots']['main']['*'] ??
		$metadataPage['revisions'][0]['slots']['main']['content'] ?? null;
	$metadata = is_string( $metadataJson ) ? json_decode( $metadataJson, true ) : null;
	if (
		!is_array( $metadata ) ||
		!is_string( $metadata['managedFileId'] ?? null ) ||
		!preg_match( '/^[a-f0-9]{32}$/D', $metadata['managedFileId'] ) ||
		!is_string( $metadata['version'] ?? null ) ||
		!is_string( $metadata['fingerprint'] ?? null ) ||
		!preg_match( '/^sha256:[a-f0-9]{64}$/D', $metadata['fingerprint'] )
	) {
		wfPrototypeGatewayError( 404 );
	}
	$managedFileResponse = wfPrototypeGatewayApi( $metadataApi, [
		'action' => 'query',
		'titles' => 'PrototypeManagedFile-' . $metadata['managedFileId'],
		'prop' => 'revisions',
		'rvprop' => 'content',
		'rvslots' => 'main',
	], $metadataCookie );
	$managedFilePages = $managedFileResponse['query']['pages'] ?? [];
	$managedFilePage = reset( $managedFilePages );
	$managedFileJson = $managedFilePage['revisions'][0]['slots']['main']['*'] ??
		$managedFilePage['revisions'][0]['slots']['main']['content'] ?? null;
	$managedFileRecord = is_string( $managedFileJson ) ? json_decode( $managedFileJson, true ) : null;
	try {
		if ( !is_array( $managedFileRecord ) ) {
			wfPrototypeGatewayError( 404 );
		}
		$managedFileRecord = PrototypeManagedFileRecord::validate( $managedFileRecord );
	} catch ( InvalidArgumentException $error ) {
		wfPrototypeGatewayError( 404 );
	}
	if ( $managedFileRecord['managedFileId'] !== $metadata['managedFileId'] ) {
		wfPrototypeGatewayError( 404 );
	}

	$filePageResponse = wfPrototypeGatewayApi(
		$subjectApi,
		[
			'action' => 'query',
			'titles' => $managedFileRecord['fileTitle'],
			'prop' => 'revisions',
			'rvprop' => 'content',
			'rvslots' => 'main',
		],
		null,
		$_SERVER['HTTP_COOKIE'] ?? null
	);
	$filePages = $filePageResponse['query']['pages'] ?? [];
	$sourceFilePage = reset( $filePages );
	if (
		!is_array( $sourceFilePage ) ||
		isset( $sourceFilePage['missing'] ) ||
		empty( $sourceFilePage['revisions'] )
	) {
		wfPrototypeGatewayError( 404 );
	}

	$mediaUrl = $subjectMediaEndpoint . '?' . http_build_query( [
		'title' => $managedFileRecord['fileTitle'],
		'timestamp' => $metadata['version'],
	] );
	$mediaResponse = wfPrototypeGatewayMediaResponse(
		$mediaUrl,
		$_SERVER['HTTP_COOKIE'] ?? null,
		$metadata['fingerprint']
	);
	if ( $mediaResponse === null ) {
		wfPrototypeGatewayError( 404 );
	}
	[ $contentType, $bytes ] = $mediaResponse;
	header( 'Cache-Control: private, no-store' );
	header( 'Vary: Cookie' );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Content-Type: ' . $contentType );
	header( 'Content-Length: ' . strlen( $bytes ) );
	echo $bytes;
} catch ( Throwable $error ) {
	error_log( 'Prototype media gateway failed: ' . get_class( $error ) );
	wfPrototypeGatewayError( 502 );
}
