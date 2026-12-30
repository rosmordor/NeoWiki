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
$wgGroupPermissions['metadata-reader']['read'] = true;
$metadataReaderRights = [];
foreach ( [ '*', 'user', 'autoconfirmed', 'metadata-reader' ] as $group ) {
	$metadataReaderRights = array_merge(
		$metadataReaderRights,
		array_keys( array_filter( $wgGroupPermissions[$group] ?? [] ) )
	);
}
$wgRevokePermissions['metadata-reader'] = array_fill_keys(
	array_diff( array_unique( $metadataReaderRights ), [ 'read' ] ),
	true
);
$wgGroupPermissions['sysop']['read'] = true;
$wgGroupPermissions['sysop']['deletedtext'] = true;
$wgGroupPermissions['sysop']['deleterevision'] = true;
$wgGroupPermissions['*']['createaccount'] = false;
$wgGroupPermissions['user']['createaccount'] = false;
$wgBlockDisablesLogin = true;
