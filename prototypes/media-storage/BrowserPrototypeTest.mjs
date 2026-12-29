import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { createRequire } from 'node:module';
import { readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const root = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '../..' );
const require = createRequire( path.join( root, 'tests/e2e/package.json' ) );
const { chromium } = require( '@playwright/test' );
const name = `neowiki-media-browser-${process.pid}-${Date.now()}`;
const image = process.env.MEDIA_PROTOTYPE_IMAGE || 'neowiki-neowiki-mediawiki:latest';
const container = spawn( 'docker', [
	'run', '--rm', '--name', name, '--publish', '127.0.0.1::8080',
	'--mount', `type=bind,source=${root}/prototypes/media-storage,target=/prototype,readonly`,
	'--mount', `type=bind,source=${root}/Docker/mediawiki/vendor,target=/var/www/html/w/vendor,readonly`,
	'--entrypoint', '/bin/sh', image, '/prototype/start-browser-wiki.sh'
], { stdio: [ 'ignore', 'pipe', 'pipe' ] } );
let logs = '';
let exited = false;
container.stdout.on( 'data', chunk => { logs = ( logs + chunk ).slice( -12000 ); } );
container.stderr.on( 'data', chunk => { logs = ( logs + chunk ).slice( -12000 ); } );
container.on( 'exit', () => { exited = true; } );
container.on( 'error', error => {
	logs += `\nFailed to start docker: ${error.message}`;
	exited = true;
} );

function docker( ...args ) {
	return execFileSync( 'docker', args, { encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } ).trim();
}

async function waitForWiki() {
	const deadline = Date.now() + 120000;
	while ( Date.now() < deadline && !exited ) {
		try {
			const published = docker( 'port', name, '8080/tcp' );
			const match = /^127\.0\.0\.1:(\d+)$/m.exec( published );
			if ( match ) {
				const url = `http://127.0.0.1:${match[ 1 ]}`;
				const response = await fetch( `${url}/w/api.php?action=query&meta=siteinfo&format=json` );
				if ( response.ok && ( await response.json() ).query ) {
					return url;
				}
			}
		} catch {
			// The disposable container is still starting.
		}
		await new Promise( resolve => setTimeout( resolve, 500 ) );
	}
	throw new Error( `Disposable wiki did not start:\n${logs}` );
}

let browser;
try {
	const base = await waitForWiki();
	const executablePath = process.env.CHROME_BIN ||
		( process.platform === 'darwin' ? '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome' : undefined );
	browser = await chromium.launch( { headless: true, executablePath } );
	const page = await browser.newPage();
	const firstResponse = await page.goto( `${base}/w/api.php?action=query&meta=siteinfo&format=json` );
	assert.equal( firstResponse.status(), 200 );

	const samples = [
		{ subject: 's123', media: 'm456', fixture: 'Png-native-test.png', width: 420, height: 300, thumbHeight: 14 },
		{ subject: 's789', media: 'm999', fixture: 'rgb-png.png', width: 50, height: 50, thumbHeight: 20 }
	];
	const originals = [];
	for ( const sample of samples ) {
		const bytes = await readFile( path.join( root, 'Docker/mediawiki/tests/phpunit/data/media', sample.fixture ) );
		const title = `Nwp-persons-${sample.subject}-${sample.media}-photo.png`;
		const result = await page.evaluate( async ( { title, data } ) => {
			const tokenResponse = await fetch( '/w/api.php?action=query&meta=tokens&format=json' );
			const tokenData = await tokenResponse.json();
			if ( !tokenResponse.ok || !tokenData.query?.tokens?.csrftoken ) {
				throw new Error( `Token request failed: ${JSON.stringify( tokenData )}` );
			}
			const form = new FormData();
			form.set( 'action', 'upload' );
			form.set( 'format', 'json' );
			form.set( 'filename', title );
			form.set( 'token', tokenData.query.tokens.csrftoken );
			form.set( 'file', new Blob( [ new Uint8Array( data ) ], { type: 'image/png' } ), 'photo.png' );
			const uploadResponse = await fetch( '/w/api.php', { method: 'POST', body: form } );
			const upload = await uploadResponse.json();
			if ( !uploadResponse.ok || upload.upload?.result !== 'Success' ) {
				throw new Error( `Upload failed: ${JSON.stringify( upload )}` );
			}
			const params = new URLSearchParams( {
				action: 'query', format: 'json', prop: 'imageinfo', iiprop: 'url|size',
				iiurlwidth: '20', titles: `File:${title}`
			} );
			const infoResponse = await fetch( `/w/api.php?${params}` );
			const info = await infoResponse.json();
			if ( !infoResponse.ok || info.error ) {
				throw new Error( `Image info failed: ${JSON.stringify( info )}` );
			}
			return Object.values( info.query.pages )[ 0 ].imageinfo?.[ 0 ];
		}, { title, data: [ ...bytes ] } );

		assert.ok( result, `Image info missing for ${title}` );
		const physical = `persons/${sample.subject}/${sample.media}/photo.png`;
		assert.equal( new URL( result.url ).origin, base );
		assert.equal( new URL( result.url ).pathname, `/media/${physical}` );
		assert.ok( result.thumburl, `Thumbnail URL missing for ${title}` );
		assert.equal( new URL( result.thumburl ).origin, base );
		docker( 'exec', name, 'test', '-f', `/tmp/neowiki-media-prototype-browser/public/${physical}` );

		const originalResponse = await page.request.get( result.url );
		assert.equal( originalResponse.status(), 200 );
		assert.match( originalResponse.headers()[ 'content-type' ], /^image\/png\b/ );
		assert.deepEqual( await originalResponse.body(), bytes );
		originals.push( { url: result.url, bytes } );
		const thumbResponse = await page.request.get( result.thumburl );
		assert.equal( thumbResponse.status(), 200 );
		assert.match( thumbResponse.headers()[ 'content-type' ], /^image\/png\b/ );

		for ( const [ url, width, height ] of [
			[ result.url, sample.width, sample.height ],
			[ result.thumburl, 20, sample.thumbHeight ]
		] ) {
			const rendered = await page.evaluate( url => new Promise( ( resolve, reject ) => {
				const img = new Image();
				img.onload = () => resolve( { width: img.naturalWidth, height: img.naturalHeight } );
				img.onerror = () => reject( new Error( `Browser could not render ${url}` ) );
				img.src = url;
				document.body.appendChild( img );
			} ), url );
			assert.equal( rendered.width, width );
			assert.equal( rendered.height, height );
		}
	}
	for ( const original of originals ) {
		const response = await page.request.get( original.url );
		assert.equal( response.status(), 200 );
		assert.deepEqual( await response.body(), original.bytes );
	}
	console.log( 'API uploads, physical paths, originals and browser-rendered thumbnails passed.' );
} finally {
	if ( browser ) {
		await browser.close();
	}
	if ( !exited ) {
		try {
			docker( 'stop', '--time', '2', name );
		} catch ( error ) {
			console.error( `Could not stop disposable container ${name}: ${error.message}` );
			process.exitCode = 1;
		}
	}
}
