<?php

$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( $path === '/w/img_auth.php' || str_starts_with( $path, '/w/img_auth.php/' ) ) {
	http_response_code( 404 );
	header( 'Cache-Control: no-store' );
	header( 'Content-Type: text/plain; charset=utf-8' );
	echo 'Media unavailable';
	return true;
}

if ( $path === '/w/private-media.php' ) {
	require __DIR__ . '/SubjectMediaFileEndpoint.php';
	return true;
}

if ( $path === '/w/media-reference.php' && getenv( 'NEOWIKI_SUBJECT_WIKI' ) !== '1' ) {
	require __DIR__ . '/SubjectMediaGateway.php';
	return true;
}

return false;
