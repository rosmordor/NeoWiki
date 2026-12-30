<?php

if (
	getenv( 'NEOWIKI_MEDIA_GATEWAY' ) !== '1' ||
	!defined( 'MW_CONFIG_FILE' ) ||
	!str_starts_with( realpath( MW_CONFIG_FILE ) ?: '', '/tmp/neowiki-media-prototype-' ) ||
	$wgDBtype !== 'sqlite'
) {
	throw new RuntimeException( 'Subject access settings are for the isolated SQLite prototype only.' );
}

$wgEnableUploads = true;
$wgUploadDirectory = dirname( MW_CONFIG_FILE ) . '/uploads';
$wgUploadPath = "$wgScriptPath/img_auth.php";
$wgGroupPermissions['sysop']['deletedtext'] = true;
$wgGroupPermissions['sysop']['deleterevision'] = true;

$wgHooks['getUserPermissionsErrors'][] = static function ( $title, $user, $action, &$result ) {
	$canReadFilePage = $title->getPrefixedText() === 'File:Nwmf-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png' &&
		$user->getName() === 'PrototypeReader';
	if (
		in_array( $title->getPrefixedText(), [
			'Prototype restricted subject',
			'File:Nwmf-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png',
		], true ) &&
		$action === 'read' &&
		!$user->isAllowed( 'editinterface' ) &&
		!$canReadFilePage
	) {
		$result = false;
		return false;
	}
	return true;
};
