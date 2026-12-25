const { test } = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const vm = require( 'node:vm' );

function element( tag ) {
	return {
		tag,
		dataset: {},
		children: [],
		append( ...children ) { this.children.push( ...children ); },
		replaceChildren( ...children ) { this.children = children; },
		addEventListener( event, callback ) { this[ event ] = callback; },
		after( child ) {
			child.nextElementSibling = this.nextElementSibling;
			this.nextElementSibling = child;
		},
		contains( node ) { return node === this || this.children.some( ( child ) => child.contains( node ) ); }
	};
}

function relation( ...targets ) {
	return { propertyType: 'relation', value: targets.map( ( target ) => ( { target } ) ) };
}

function named( schema, displayName ) {
	return { schema, displayName, displayNameIsGenerated: false, statements: {} };
}

function ownership( owner, organization ) {
	return { schema: 'OwnershipLink', statements: { Owner: relation( owner ), Organization: relation( organization ) } };
}

async function setup( subjects, id, options = {} ) {
	const root = element( 'div' );
	root.subjectList = element( 'ul' );
	root.querySelector = ( selector ) => selector === '.ext-neowiki-subject-page__subject' ? root.subjectList : null;
	root.dataset.mwNeowikiSubjectId = id;
	const requests = [];
	let observer;
	const context = {
		URLSearchParams, Intl, setTimeout, clearTimeout,
		console: { error() {} },
		document: {
			getElementById: ( name ) => name === 'ext-neowiki-main-subject' ? root : null,
			createElement: element
		},
		MutationObserver: class {
			constructor( callback ) { observer = callback; }
			observe() {}
			disconnect() {}
		},
		mw: {
			loader: { using: () => Promise.resolve() },
			hook: () => ( { add: ( callback ) => callback() } ),
			config: { get: ( key ) => key === 'wgScriptPath' ? '/w' : options[ key ] ?? null },
			util: { getUrl: ( title ) => '/wiki/' + title }
		},
		fetch: async ( url ) => {
			requests.push( url );
			const match = url.match( /\/subject\/([^/?]+)/ );
			const subjectId = decodeURIComponent( match[ 1 ] );
			if ( url.includes( '/referencingSubjects' ) ) {
				if ( options.failReferences ) {
					return { ok: false, status: 500 };
				}
				const referencingSubjects = Object.entries( subjects ).flatMap( ( [ key, subject ] ) => {
					const propertyNames = Object.entries( subject.statements || {} )
						.filter( ( [ , statement ] ) => statement.propertyType === 'relation' &&
							statement.value.some( ( value ) => value.target === subjectId ) )
						.map( ( [ name ] ) => name );
					return propertyNames.length ? [ { subject: { id: key, ...subject }, propertyNames } ] : [];
				} );
				return { ok: true, json: async () => ( { referencingSubjects, truncated: options.truncated ?? false } ) };
			}
			if ( !subjects[ subjectId ] ) {
				return { ok: false, status: 404 };
			}
			return { ok: true, json: async () => ( { subjects: { [ subjectId ]: subjects[ subjectId ] } } ) };
		}
	};
	vm.runInNewContext( fs.readFileSync( 'KnowledgeBase/MediaWiki/Common.js', 'utf8' ), context );
	await new Promise( ( resolve ) => setTimeout( resolve, 30 ) );
	return { root, requests, change: () => observer( [
		{ type: 'childList', target: root, addedNodes: [ element( 'div' ) ], removedNodes: [] }
	] ) };
}

function ownershipSection( root ) {
	let section = root.subjectList.nextElementSibling;
	while ( section && section.children[ 0 ]?.textContent !== 'Ownerships' ) {
		section = section.nextElementSibling;
	}
	assert.ok( section, 'Ownerships section exists' );
	return section;
}

test( 'shows an owned Organization and its distinct Ownership details on a Person page', async () => {
	const subjects = {
		person: named( 'Person', 'Doe John' ),
		org: named( 'Organization', 'Acme Ltd' ),
		link: ownership( 'person', 'org' )
	};
	const { root, requests } = await setup( subjects, 'person' );
	const section = ownershipSection( root );
	assert.match( section.children[ 1 ].textContent, /50.*may be incomplete/i );
	const group = section.children[ 2 ];
	assert.equal( group.children[ 0 ].textContent, 'Owned organizations' );
	const links = group.children[ 1 ].children[ 0 ].children;
	assert.equal( links[ 0 ].textContent, 'Acme Ltd' );
	assert.equal( links[ 0 ].href, '/wiki/Special:Subject/org' );
	assert.equal( links[ 2 ].textContent, 'Ownership details' );
	assert.equal( links[ 2 ].href, '/wiki/Special:Subject/link' );
	assert.ok( requests.some( ( url ) => url.includes( '/referencingSubjects?limit=50' ) ) );
} );

test( 'shows owners and separately owned Organizations without a forward Ownerships relation', async () => {
	const subjects = {
		org: named( 'Organization', 'Acme Ltd' ),
		person: named( 'Person', 'Doe John' ),
		other: named( 'Organization', 'Zebra Ltd' ),
		incoming: ownership( 'person', 'org' ),
		outgoing: ownership( 'org', 'other' )
	};
	const { root } = await setup( subjects, 'org' );
	const section = ownershipSection( root );
	assert.equal( section.children[ 2 ].children[ 0 ].textContent, 'Owners' );
	assert.equal( section.children[ 2 ].children[ 1 ].children[ 0 ].children[ 0 ].textContent, 'Doe John' );
	assert.equal( section.children[ 3 ].children[ 0 ].textContent, 'Owned organizations' );
	assert.equal( section.children[ 3 ].children[ 1 ].children[ 0 ].children[ 0 ].textContent, 'Zebra Ltd' );
} );

test( 'keeps separate Ownership Links to the same party and uses the ID for an unnamed party', async () => {
	const subjects = {
		person: named( 'Person', 'Doe John' ),
		org: { ...named( 'Organization', 'Organization' ), displayNameIsGenerated: true },
		link1: ownership( 'person', 'org' ),
		link2: ownership( 'person', 'org' )
	};
	const { root, requests } = await setup( subjects, 'person', { truncated: true } );
	const section = ownershipSection( root );
	assert.match( section.children[ 1 ].textContent, /may be incomplete/i );
	const rows = section.children[ 2 ].children[ 1 ].children;
	assert.equal( rows.length, 2 );
	assert.equal( rows[ 0 ].children[ 0 ].textContent, '(org)' );
	assert.equal( rows[ 0 ].children[ 2 ].href, '/wiki/Special:Subject/link1' );
	assert.equal( rows[ 1 ].children[ 2 ].href, '/wiki/Special:Subject/link2' );
	assert.equal( requests.filter( ( url ) => url.endsWith( '/subject/org' ) ).length, 1 );
} );

test( 'does not show current Ownership Links on a historical revision', async () => {
	const { root, requests } = await setup(
		{ person: named( 'Person', 'Doe John' ) }, 'person', { wgRevisionId: 1, wgCurRevisionId: 2 }
	);
	assert.equal( root.subjectList.nextElementSibling, undefined );
	assert.equal( requests.length, 0 );
} );

test( 'does not add an Ownerships section to other Schemas', async () => {
	const { root } = await setup( { country: named( 'Country', 'Estonia' ) }, 'country' );
	assert.equal( root.subjectList.nextElementSibling, undefined );
} );

test( 'refreshes names and reports lookup failures instead of an empty list', async () => {
	const subjects = {
		person: named( 'Person', 'Doe John' ),
		org: named( 'Organization', 'Acme Ltd' ),
		link: ownership( 'person', 'org' )
	};
	const { root, change } = await setup( subjects, 'person' );
	subjects.org.displayName = 'Renamed Ltd';
	change();
	await new Promise( ( resolve ) => setTimeout( resolve, 150 ) );
	assert.equal( ownershipSection( root ).children[ 2 ].children[ 1 ].children[ 0 ].children[ 0 ].textContent, 'Renamed Ltd' );

	const failed = await setup( subjects, 'person', { failReferences: true } );
	assert.match( ownershipSection( failed.root ).children[ 1 ].textContent, /could not load/i );

	delete subjects.org;
	const missingParty = await setup( subjects, 'person' );
	assert.match( ownershipSection( missingParty.root ).children[ 1 ].textContent, /could not load/i );

	subjects.org = named( 'Person', 'Wrong type' );
	const invalidParty = await setup( subjects, 'person' );
	assert.match( ownershipSection( invalidParty.root ).children[ 1 ].textContent, /could not load/i );
} );
