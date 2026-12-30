<?php

$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( $path === '/w/media-reference.php' ) {
	require __DIR__ . '/SubjectMediaGateway.php';
	return true;
}

return false;
