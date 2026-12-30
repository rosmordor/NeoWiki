<?php

if (
	getenv( 'NEOWIKI_PRIVATE_METADATA' ) !== '1' ||
	!defined( 'MW_CONFIG_FILE' ) ||
	!str_starts_with( realpath( MW_CONFIG_FILE ) ?: '', '/tmp/neowiki-media-prototype-' ) ||
	$wgDBtype !== 'sqlite'
) {
	throw new RuntimeException( 'Private metadata settings are for the isolated SQLite prototype only.' );
}

$wgGroupPermissions['*']['read'] = false;
$wgGroupPermissions['user']['read'] = false;
$wgGroupPermissions['sysop']['read'] = true;
$wgGroupPermissions['sysop']['deletedtext'] = true;
$wgGroupPermissions['sysop']['deleterevision'] = true;
$wgGroupPermissions['*']['createaccount'] = false;
$wgGroupPermissions['user']['createaccount'] = false;
$wgBlockDisablesLogin = true;
$wgEnableUploads = true;
$wgUploadDirectory = dirname( MW_CONFIG_FILE ) . '/uploads';
$wgUploadPath = "$wgScriptPath/img_auth.php";
