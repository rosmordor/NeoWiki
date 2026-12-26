<?php

// Customize the site name
$wgSitename = "Knowledge Base";

// Switch NeoWiki to the Subject-first mode
$wgNeoWikiSubjectFirst = true;

$wgHooks['BeforePageDisplay'][] = static function ( $out ) {
    $out->addJsConfigVars( [
        'wgNeoWikiFramedDependentSchemas' => [ 'Fact' ],
        'wgNeoWikiDependentSubjectDateSort' => [ 'Fact' => 'Begin date' ],
        'wgNeoWikiMultilineTextProperties' => [ 'Fact' => [ 'Details' ] ],
        'wgNeoWikiTextPartsOnSeparateLines' => [ 'Person' => [ 'Addresses' ] ],
        'wgNeoWikiDefaultLabelProperties' => [
            'Organization' => 'Legal name',
            'Person' => [ 'Last name', 'First name', 'Middle name' ],
            'PhoneNumber' => 'Phone number',
            'EmailAddress' => 'Email address',
            'SocialNetworkProfile' => 'Profile URL'
        ],
        'wgNeoWikiInitialFocusProperties' => [
            'Person' => 'Last name',
            'Organization' => 'Legal name',
            'PhoneNumber' => 'Phone number',
            'EmailAddress' => 'Email address',
            'SocialNetworkProfile' => 'Profile URL'
        ],
        'wgNeoWikiExternalIdDefaults' => [
            'Person' => [
                'countryProperty' => 'Countries',
                'countryId' => 'sF3KxYFyP6CaGJK',
                'numberProperty' => 'Tax number',
                'prefix' => 'ru-inn-',
            ],
            'Organization' => [
                'countryProperty' => 'Country',
                'countryId' => 'sF3KxYFyP6CaGJK',
                'numberProperty' => 'Registration number',
                'prefix' => 'ru-inn-',
            ],
        ],
    ] );
};

// Set the default date format to dd.mm.YYYY
$wgDefaultUserOptions['date'] = 'dmy-numeric';
$wgHooks['LocalisationCacheRecache'][] = static function ( $cache, $code, &$data, $purgeBlobs ) {
    $data['dateFormats']['dmy-numeric date'] = 'd.m.Y';
    $data['dateFormats']['dmy-numeric monthonly'] = 'm.Y';
    $data['dateFormats']['dmy-numeric time'] = 'H:i';
    $data['dateFormats']['dmy-numeric both'] = 'd.m.Y H:i';
    $data['dateFormats']['dmy-numeric pretty'] = 'd.m.';
    if ( is_array( $data['datePreferences'] ) ) {
        $data['datePreferences'][] = 'dmy-numeric';
    }
};
$wgHiddenPrefs[] = 'date';
