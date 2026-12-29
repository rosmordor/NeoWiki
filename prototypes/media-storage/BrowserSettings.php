<?php

if ( PHP_SAPI !== 'cli-server' || !preg_match( '/^127\.0\.0\.1:[0-9]+$/D', $_SERVER['HTTP_HOST'] ?? '' ) ) {
	throw new RuntimeException( 'The browser prototype is only available through its loopback test server.' );
}

$root = '/tmp/neowiki-media-prototype-browser';
$wgServer = 'http://' . $_SERVER['HTTP_HOST'];
$wgEnableUploads = true;
$wgGroupPermissions['*']['upload'] = true;
$wgUploadDirectory = "$root/public";
$wgUploadPath = '/media';
$wgDeletedDirectory = "$root/deleted";

require_once '/prototype/PrototypeMediaRepo.php';
$wgLocalFileRepo = [
	'class' => PrototypeMediaRepo::class,
	'name' => 'local',
	'backend' => 'prototype-backend',
	'directory' => $wgUploadDirectory,
	'url' => $wgUploadPath,
	'hashLevels' => 2,
];
$wgFileBackends[] = [
	'name' => 'prototype-backend',
	'class' => PrototypeMediaBackend::class,
	'lockManager' => 'fsLockManager',
	'containerPaths' => [
		'local-public' => "$root/public",
		'local-thumb' => "$root/public/thumb",
		'local-deleted' => "$root/deleted",
		'local-temp' => "$root/temp",
		'local-transcoded' => "$root/transcoded",
	],
];
$wgHooks['MovePageIsValidMove'][] = [ PrototypeMediaMoveGuard::class, 'onMovePageIsValidMove' ];
