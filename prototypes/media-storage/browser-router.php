<?php

$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( $path === '/w/api.php' ) {
	return false;
}

if ( is_string( $path ) && str_starts_with( $path, '/media/' ) ) {
	$root = realpath( '/tmp/neowiki-media-prototype-browser/public' );
	if ( $root !== false ) {
		$file = realpath( $root . '/' . rawurldecode( substr( $path, strlen( '/media/' ) ) ) );
		if ( $file !== false && str_starts_with( $file, $root . '/' ) && is_file( $file ) ) {
			header( 'Content-Type: ' . mime_content_type( $file ) );
			readfile( $file );
			return true;
		}
	}
}

http_response_code( 404 );
echo 'Not found';
return true;
