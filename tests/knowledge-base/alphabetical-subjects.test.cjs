const { test } = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const { execFileSync } = require( 'node:child_process' );
const os = require( 'node:os' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );

function element( tag ) {
	return {
		tag,
		dataset: {},
		children: [],
		append( child ) { this.children.push( child ); },
		replaceChildren( ...children ) { this.children = children; },
		addEventListener( event, callback ) { this[ event ] = callback; }
	};
}

async function setup( responses ) {
	const root = element( 'div' );
	root.dataset.schema = 'Organization';
	const requests = [];
	const context = {
		URLSearchParams,
		console: { error() {} },
		document: {
			getElementById: () => root,
			createElement: element
		},
		mw: {
			loader: { using: () => Promise.resolve() },
			hook: () => ( { add: ( callback ) => callback() } ),
			config: { get: () => '/w' },
			util: { getUrl: ( title ) => '/wiki/' + title }
		},
		fetch: async ( url ) => {
			requests.push( url );
			const response = responses.shift();
			if ( response instanceof Error ) {
				throw response;
			}
			return { ok: true, json: async () => response };
		}
	};
	vm.runInNewContext( fs.readFileSync( 'KnowledgeBase/MediaWiki/Common.js', 'utf8' ), context );
	await new Promise( setImmediate );
	return { root, requests };
}

test( 'lists Subjects in API order and loads the next page', async () => {
	const { root, requests } = await setup( [
		{ subjects: [ { id: 's1', displayName: 'Alpha', displayNameIsGenerated: false } ], nextCursor: 'next' },
		{ subjects: [ { id: 's2', displayNameIsGenerated: true } ], nextCursor: null }
	] );
	const [ list, button, status ] = root.children;
	assert.match( requests[ 0 ], /schema=Organization&sort=name&direction=asc&limit=50/ );
	assert.equal( list.children[ 0 ].children[ 0 ].textContent, 'Alpha' );
	assert.equal( list.children[ 0 ].children[ 0 ].href, '/wiki/Special:Subject/s1' );
	assert.equal( button.hidden, false );
	button.click();
	await new Promise( setImmediate );
	assert.match( requests[ 1 ], /cursor=next/ );
	assert.equal( list.children[ 1 ].children[ 0 ].textContent, '(s2)' );
	assert.equal( button.hidden, true );
	assert.equal( status.textContent, '' );
} );

test( 'reports failures and retries without losing the cursor', async () => {
	const { root, requests } = await setup( [
		{ subjects: [ { id: 's1', displayName: 'Alpha', displayNameIsGenerated: false } ], nextCursor: 'next' },
		new Error( 'offline' ),
		{ subjects: [], nextCursor: null }
	] );
	const [ list, button, status ] = root.children;
	button.click();
	await new Promise( setImmediate );
	assert.equal( status.textContent, 'Loading subjects failed. Please try again.' );
	assert.equal( button.textContent, 'Retry' );
	assert.equal( button.hidden, false );
	button.click();
	await new Promise( setImmediate );
	assert.equal( requests.length, 3 );
	assert.match( requests[ 2 ], /cursor=next/ );
	assert.equal( list.children.length, 1 );
	assert.equal( status.textContent, '' );
	assert.equal( button.hidden, true );
} );

test( 'reports an empty directory', async () => {
	const { root } = await setup( [ { subjects: [], nextCursor: null } ] );
	const [ , button, status ] = root.children;
	assert.equal( status.textContent, 'No subjects found.' );
	assert.equal( button.hidden, true );
} );

test( 'the import targets only the four Knowledge Base pages', () => {
	const commands = execFileSync( 'make', [ '-n', 'import-knowledge-base' ], { encoding: 'utf8' } );
	for ( const title of [ 'MediaWiki:Sidebar', 'Organizations', 'Persons', 'MediaWiki:Common.js' ] ) {
		assert.ok( commands.includes( title ), title );
	}
	assert.equal( ( commands.match( /maintenance\/run\.php edit/g ) || [] ).length, 4 );
	assert.doesNotMatch( commands, /ImportDemoData|Schema:/ );
} );

function runKnowledgeBaseTarget( failingTarget ) {
	const dir = fs.mkdtempSync( path.join( os.tmpdir(), 'knowledge-base-test-' ) );
	const log = path.join( dir, 'make.log' );
	try {
		let failed = false;
		try {
			execFileSync( 'make', [
				'--no-print-directory', 'knowledge-base',
				'MAKE=node tests/knowledge-base/record-make.cjs'
			], {
				env: { ...process.env, KNOWLEDGE_BASE_TEST_LOG: log, KNOWLEDGE_BASE_FAIL_TARGET: failingTarget },
				stdio: 'pipe'
			} );
		} catch ( error ) {
			failed = true;
		}
		return { failed, targets: fs.existsSync( log ) ? fs.readFileSync( log, 'utf8' ).trim().split( '\n' ) : [] };
	} finally {
		fs.rmSync( dir, { recursive: true, force: true } );
	}
}

test( 'knowledge-base starts the stack and seeds the Knowledge Base without importing demo data', () => {
	assert.deepEqual( runKnowledgeBaseTarget( '' ), {
		failed: false,
		targets: [ 'pull', 'up', '_wait-mw', '_wait-knowledge-base-stores', '_first-run-knowledge-base', 'import-knowledge-base' ]
	} );
} );

test( 'knowledge-base stops when stack startup fails', () => {
	assert.deepEqual( runKnowledgeBaseTarget( 'up' ), { failed: true, targets: [ 'pull', 'up' ] } );
} );
