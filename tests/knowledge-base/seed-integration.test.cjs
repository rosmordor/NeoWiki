const { test } = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { spawnSync } = require( 'node:child_process' );
const fs = require( 'node:fs' );
const os = require( 'node:os' );
const path = require( 'node:path' );

const wiki = process.env.KNOWLEDGE_BASE_TEST_WIKI;
const container = process.env.KNOWLEDGE_BASE_TEST_CONTAINER;

function runMaintenance( script, args = [], input ) {
	const result = spawnSync( 'docker', [
		'exec', '-i', '-e', 'MW_INSTALL_PATH=/var/www/html/w', container,
		'php', 'maintenance/run.php', script, ...args
	], { encoding: 'utf8', input } );
	assert.equal( result.status, 0, result.stderr );
	return result.stdout;
}

async function get( endpoint ) {
	const response = await fetch( wiki + endpoint );
	assert.equal( response.ok, true, endpoint );
	return response.json();
}

test( 'new Organizations start at Legal name without changing Person focus', { skip: !wiki }, async () => {
	const response = await fetch( wiki + '/index.php?title=Main_Page' );
	assert.equal( response.ok, true );
	const page = await response.text();
	const config = page.match( /"wgNeoWikiInitialFocusProperties":(\{[^}]*\})/ );
	assert.ok( config, 'The wiki exposes its initial-focus configuration' );
	const focusProperties = JSON.parse( config[ 1 ] );
	assert.equal( focusProperties.Organization, 'Legal name' );
	assert.equal( focusProperties.Person, 'Last name' );
} );

test( 'migration replaces demo content while preserving unrelated pages', { skip: !wiki }, async () => {
	const schemas = await get( '/api.php?action=query&list=allpages&apnamespace=7474&aplimit=500&format=json&formatversion=2' );
	assert.deepEqual( schemas.query.allpages.map( ( page ) => page.title ).sort(), [
		'Schema:Country', 'Schema:EmploymentLink', 'Schema:Fact', 'Schema:ManagementLink',
		'Schema:Organization', 'Schema:OwnershipLink', 'Schema:Person'
	] );
	const listing = await get( '/rest.php/neowiki/v0/subjects?sort=name&direction=asc&limit=50' );
	assert.equal( listing.nextCursor, null );
	assert.deepEqual(
		listing.subjects.map( ( subject ) => subject.displayName ).sort(),
		[ 'Acme Ltd', 'Estonia', 'Germany', 'John Doe', 'John Doe - Acme Ltd', 'Russia', 'USA' ]
	);
	for ( const subject of listing.subjects.filter( ( item ) => item.schema === 'Country' ) ) {
		assert.equal( subject.pageTitle, 'Subject:' + subject.id[ 0 ].toUpperCase() + subject.id.slice( 1 ) );
	}
	const person = await get( '/rest.php/neowiki/v0/subject/sF3L5TKWR4dST2B' );
	assert.equal( person.subjects.sF3L5TKWR4dST2B.statements.Countries.value[ 0 ].target, 'sF3KxYGDvLFSd3k' );
	const organization = listing.subjects.find( ( subject ) => subject.displayName === 'Acme Ltd' );
	const job = listing.subjects.find( ( subject ) => subject.displayName === 'John Doe - Acme Ltd' );
	const orgData = ( await get( '/rest.php/neowiki/v0/subject/' + organization.id ) ).subjects[ organization.id ];
	const jobData = ( await get( '/rest.php/neowiki/v0/subject/' + job.id ) ).subjects[ job.id ];
	assert.equal( orgData.statements.Employments.value[ 0 ].target, job.id );
	assert.equal( person.subjects.sF3L5TKWR4dST2B.statements.Employments.value[ 0 ].target, job.id );
	assert.equal( jobData.statements.Employee.value[ 0 ].target, 'sF3L5TKWR4dST2B' );
	assert.equal( jobData.statements.Employer.value[ 0 ].target, organization.id );
	for ( const subject of [ orgData, jobData ] ) {
		const response = await fetch( wiki + '/rest.php/neowiki/v0/subject/validate', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( { schema: subject.schema, statements: subject.statements } )
		} );
		assert.equal( response.ok, true );
		assert.deepEqual( ( await response.json() ).violations, [] );
	}
	const titles = new URLSearchParams( {
		action: 'query', prop: 'revisions', rvprop: 'content', rvslots: 'main', format: 'json', formatversion: '2',
		titles: 'Main Page|Museum collection|ACME Inc|Research catalog|People and life events|Unrelated page'
	} );
	const pages = ( await get( '/api.php?' + titles ) ).query.pages;
	for ( const title of [ 'Museum collection', 'ACME Inc', 'Research catalog', 'People and life events' ] ) {
		assert.equal( pages.find( ( page ) => page.title === title ).missing, true, title );
	}
	assert.equal( pages.find( ( page ) => page.title === 'Unrelated page' ).missing, undefined );
	assert.doesNotMatch( pages.find( ( page ) => page.title === 'Main Page' ).revisions[ 0 ].slots.main.content, /Museum collection|ACME Inc/ );
} );

test( 'Fact validation requires a begin date and details but permits an end date and multiple web links', { skip: !wiki }, async () => {
	async function validate( statements ) {
		const response = await fetch( wiki + '/rest.php/neowiki/v0/subject/validate', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( { schema: 'Fact', statements } )
		} );
		assert.equal( response.ok, true );
		return ( await response.json() ).violations;
	}
	const date = { propertyType: 'date', value: [ '2026-12-23' ] };
	const details = { propertyType: 'text', value: [ 'Acme opened a new office.' ] };
	assert.deepEqual( await validate( { 'Begin date': date, Details: details } ), [] );
	assert.deepEqual( await validate( {
		'Begin date': date, 'End date': date, Details: details,
		'Web links': { propertyType: 'url', value: [ 'https://example.com/one', 'https://example.com/two' ] }
	} ), [] );
	for ( const [ statements, missing ] of [ [ { Details: details }, 'Begin date' ], [ { 'Begin date': date }, 'Details' ] ] ) {
		const violations = await validate( statements );
		assert.ok( violations.some( ( violation ) => violation.code === 'required' &&
			violation.propertyName === missing && violation.severity === 'error' ) );
	}
} );

test( 'invalid seed Subject identities stop the import before writing pages', {
	skip: !wiki || !container
}, async () => {
	const root = fs.mkdtempSync( path.join( os.tmpdir(), 'knowledge-base-test-' ) );
	const seed = path.join( root, 'seed' );
	const destination = '/tmp/' + path.basename( root );
	try {
		fs.cpSync( 'KnowledgeBase', seed, { recursive: true } );
		let result = spawnSync( 'docker', [ 'cp', seed, container + ':' + destination ], { encoding: 'utf8' } );
		assert.equal( result.status, 0, result.stderr );
		const subjectFile = path.join( seed, 'Subject', 'Countries', 'Germany.json' );
		const valid = JSON.parse( fs.readFileSync( subjectFile, 'utf8' ) );
		const cases = [
			{ contents: '{', error: /Germany.*JSON/i },
			{ contents: JSON.stringify( { subjects: valid.subjects } ), error: /Germany.*mainSubject/i },
			{ contents: JSON.stringify( { ...valid, mainSubject: 'not-an-id' } ), error: /Germany.*mainSubject/i },
			{ contents: JSON.stringify( { ...valid, subjects: {} } ), error: /Germany.*mainSubject/i },
			{ contents: fs.readFileSync( path.join( seed, 'Subject', 'Countries', 'Estonia.json' ), 'utf8' ), error: /(?:Estonia|Germany).*duplicate/i },
			{ contents: fs.readFileSync( path.join( seed, 'Subject', 'Person', 'Doe John.json' ), 'utf8' ), error: /(?:Doe John|Germany).*duplicate/i }
		];
		const before = await get( '/api.php?action=query&titles=Main%20Page&prop=info&format=json&formatversion=2' );
		for ( const { contents, error } of cases ) {
			fs.writeFileSync( subjectFile, contents );
			result = spawnSync( 'docker', [ 'cp', subjectFile, container + ':' + destination + '/Subject/Countries/Germany.json' ], { encoding: 'utf8' } );
			assert.equal( result.status, 0, result.stderr );
			result = spawnSync( 'docker', [
				'exec', '-e', 'MW_INSTALL_PATH=/var/www/html/w', container,
				'php', 'maintenance/run.php', destination + '/ImportKnowledgeBase.php', '--force'
			], { encoding: 'utf8' } );
			assert.notEqual( result.status, 0 );
			assert.match( result.stdout + result.stderr, error );
		}
		const after = await get( '/api.php?action=query&titles=Main%20Page&prop=info&format=json&formatversion=2' );
		assert.equal( after.query.pages[ 0 ].lastrevid, before.query.pages[ 0 ].lastrevid );
	} finally {
		fs.rmSync( root, { recursive: true, force: true } );
	}
} );

test( 'restarting preserves changes to seeded pages', { skip: !wiki || !container }, async () => {
	runMaintenance( 'edit', [ 'Main Page' ], 'A locally edited main page.' );
	assert.match( runMaintenance( '/var/www/html/w/knowledge-base/ImportKnowledgeBase.php' ), /preserving existing data/ );
	const pages = await get( '/api.php?action=query&titles=Main%20Page&prop=revisions&rvprop=content&rvslots=main&format=json&formatversion=2' );
	assert.equal( pages.query.pages[ 0 ].revisions[ 0 ].slots.main.content, 'A locally edited main page.' );
} );

test( 'a later demo import does not delete Knowledge Base seed pages', { skip: !wiki || !container }, async () => {
	runMaintenance( 'NeoWiki:ImportDemoData' );
	const listing = await get( '/rest.php/neowiki/v0/subjects?schema=Country&limit=50' );
	assert.equal( listing.subjects.length, 4 );
	const pages = await get( '/api.php?action=query&titles=Schema:Country%7CMediaWiki:KnowledgeBase/Seeded&format=json&formatversion=2' );
	assert.ok( pages.query.pages.every( ( page ) => !page.missing ) );
} );

test( 'restarting after a demo import reports that reseeding is needed', {
	skip: !wiki || !container
}, () => {
	const result = spawnSync( 'docker', [
		'exec', '-e', 'MW_INSTALL_PATH=/var/www/html/w', container,
		'php', 'maintenance/run.php', '/var/www/html/w/knowledge-base/ImportKnowledgeBase.php'
	], { encoding: 'utf8' } );
	assert.notEqual( result.status, 0 );
	assert.match( result.stdout + result.stderr, /seed-knowledge-base/ );
} );

test( 'reseeding preserves prose on an existing Subject page', { skip: !wiki || !container }, async () => {
	runMaintenance( 'edit', [ 'Subject:SF3KxYGDvLFSd3k' ], 'Country page notes.' );
	runMaintenance( '/var/www/html/w/knowledge-base/ImportKnowledgeBase.php', [ '--force' ] );
	const pages = await get( '/api.php?action=query&titles=Subject:SF3KxYGDvLFSd3k&prop=revisions&rvprop=content&rvslots=main&format=json&formatversion=2' );
	assert.equal( pages.query.pages[ 0 ].revisions[ 0 ].slots.main.content, 'Country page notes.' );
	runMaintenance( 'NeoWiki:ImportDemoData' );
} );

test( 'a seed page containing additional Subjects is not overwritten', {
	skip: !wiki || !container
}, () => {
	const copy = spawnSync( 'docker', [
		'cp', 'tests/knowledge-base/CreateCollision.php', container + ':/tmp/kb-test-create-collision.php'
	], { encoding: 'utf8' } );
	assert.equal( copy.status, 0, copy.stderr );
	runMaintenance( '/tmp/kb-test-create-collision.php', [ '--extra' ] );
	const result = spawnSync( 'docker', [
		'exec', '-e', 'MW_INSTALL_PATH=/var/www/html/w', container,
		'php', 'maintenance/run.php', '/var/www/html/w/knowledge-base/ImportKnowledgeBase.php', '--force'
	], { encoding: 'utf8' } );
	assert.notEqual( result.status, 0 );
	assert.match( result.stdout + result.stderr, /additional Subjects/ );
	runMaintenance( '/tmp/kb-test-create-collision.php', [ '--restore' ] );
} );

test( 'a Subject ID hosted on another page blocks seeding before demo removal', {
	skip: !wiki || !container
}, async () => {
	runMaintenance( 'deleteBatch', [ '--u', 'AdminName' ], 'Subject:SF3KxYGDvLFSd3k\n' );
	runMaintenance( 'edit', [ 'Collision page' ], 'An unrelated page.' );
	const copy = spawnSync( 'docker', [
		'cp', 'tests/knowledge-base/CreateCollision.php', container + ':/tmp/kb-test-create-collision.php'
	], { encoding: 'utf8' } );
	assert.equal( copy.status, 0, copy.stderr );
	runMaintenance( '/tmp/kb-test-create-collision.php' );
	const result = spawnSync( 'docker', [
		'exec', '-e', 'MW_INSTALL_PATH=/var/www/html/w', container,
		'php', 'maintenance/run.php', '/var/www/html/w/knowledge-base/ImportKnowledgeBase.php', '--force'
	], { encoding: 'utf8' } );
	assert.notEqual( result.status, 0 );
	assert.match( result.stdout + result.stderr, /sF3KxYGDvLFSd3k/ );
	const pages = await get( '/api.php?action=query&titles=Museum%20collection%7CCollision%20page&format=json&formatversion=2' );
	assert.ok( pages.query.pages.every( ( page ) => !page.missing ) );
} );
