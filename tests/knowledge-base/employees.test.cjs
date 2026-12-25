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
		after( child ) { this.nextElementSibling = child; },
		contains( node ) { return node === this || this.children.some( ( child ) => child.contains( node ) ); }
	};
}

function relation( ...targets ) {
	return { propertyType: 'relation', value: targets.map( ( target ) => ( { target } ) ) };
}

function person( label, first, last, middle ) {
	const statements = {};
	for ( const [ name, value ] of [ [ 'First name', first ], [ 'Last name', last ], [ 'Middle name', middle ] ] ) {
		if ( value ) {
			statements[ name ] = { propertyType: 'text', value: [ value ] };
		}
	}
	return { schema: 'Person', label, displayName: label, statements };
}

async function setup( subjects, id = 'org' ) {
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
			config: { get: ( key ) => key === 'wgScriptPath' ? '/w' : null },
			util: { getUrl: ( title ) => '/wiki/' + title }
		},
		fetch: async ( url ) => {
			requests.push( url );
			if ( url.includes( '/referencingSubjects' ) ) {
				const subjectId = decodeURIComponent( url.match( /\/subject\/([^/?]+)/ )[ 1 ] );
				const referencingSubjects = Object.entries( subjects ).flatMap( ( [ id, subject ] ) => {
					const propertyNames = Object.entries( subject.statements || {} )
						.filter( ( [ , statement ] ) => statement.propertyType === 'relation' &&
							statement.value.some( ( value ) => value.target === subjectId ) )
						.map( ( [ name ] ) => name );
					return propertyNames.length ? [ { subject: { id, ...subject }, propertyNames } ] : [];
				} );
				return { ok: true, json: async () => ( { referencingSubjects, truncated: false } ) };
			}
			const match = url.match( /\/subject\/([^?]+)/ );
			const subjectId = decodeURIComponent( match[ 1 ] );
			if ( !subjects[ subjectId ] ) {
				return { ok: false, status: 404 };
			}
			const result = { [ subjectId ]: subjects[ subjectId ] };
			if ( url.includes( 'expand=relations' ) ) {
				for ( const statement of Object.values( subjects[ subjectId ].statements ) ) {
					if ( statement.propertyType === 'relation' ) {
						for ( const relationValue of statement.value ) {
							if ( subjects[ relationValue.target ] ) {
								result[ relationValue.target ] = subjects[ relationValue.target ];
							}
						}
					}
				}
			}
			return { ok: true, json: async () => ( { requestedId: subjectId, subjects: result } ) };
		}
	};
	vm.runInNewContext( fs.readFileSync( 'KnowledgeBase/MediaWiki/Common.js', 'utf8' ), context );
	await new Promise( ( resolve ) => setTimeout( resolve, 30 ) );
	return {
		root, requests,
		change: ( records = [ { type: 'childList', target: root, addedNodes: [ element( 'div' ) ], removedNodes: [] } ] ) => observer( records )
	};
}

test( 'places employees after the Subject details and before its reference sections', async () => {
	const { root } = await setup( { org: { schema: 'Organization', statements: {} } } );
	assert.equal( root.subjectList.nextElementSibling.children[ 0 ].textContent, 'Employees' );
	assert.equal( root.nextElementSibling, undefined );
} );

test( 'groups and sorts employees by last name, linking each person once', async () => {
	const subjects = {
		org: { schema: 'Organization', statements: {} },
		job1: { schema: 'EmploymentLink', statements: { Employer: relation( 'org' ), Employee: relation( 'john' ) } },
		job2: { schema: 'EmploymentLink', statements: { Employer: relation( 'org' ), Employee: relation( 'amy' ) } },
		job3: { schema: 'EmploymentLink', statements: { Employer: relation( 'org' ), Employee: relation( 'john' ) } },
		job4: { schema: 'EmploymentLink', statements: { Employer: relation( 'org' ), Employee: relation( 'unknown' ) } },
		john: person( 'John Doe', 'John', 'Doe', 'A.' ),
		amy: person( 'Amy Allen', 'Amy', 'Allen' ),
		unknown: person( 'Unknown employee', '', '' )
	};
	const { root, requests } = await setup( subjects );
	const section = root.subjectList.nextElementSibling;
	assert.equal( section.children[ 0 ].textContent, 'Employees' );
	assert.match( section.children[ 1 ].textContent, /50.*may be incomplete/i );
	const groups = section.children[ 2 ].children;
	assert.deepEqual( groups.map( ( group ) => group.children[ 0 ].textContent ), [ 'A', 'D', '#' ] );
	assert.equal( groups[ 0 ].children[ 1 ].children[ 0 ].children[ 0 ].textContent, 'Allen Amy' );
	const john = groups[ 1 ].children[ 1 ].children[ 0 ].children[ 0 ];
	assert.equal( john.textContent, 'Doe John A.' );
	assert.equal( john.href, '/wiki/Special:Subject/john' );
	const johnRow = groups[ 1 ].children[ 1 ].children[ 0 ];
	assert.equal( johnRow.children[ 2 ].href, '/wiki/Special:Subject/job1' );
	assert.equal( johnRow.children[ 4 ].href, '/wiki/Special:Subject/job3' );
	assert.equal( groups[ 2 ].children[ 1 ].children[ 0 ].children[ 0 ].textContent, 'Unknown employee' );
	assert.equal( requests.filter( ( request ) => request.includes( '/subject/john' ) ).length, 1 );
} );

test( 'keeps employees with the same initial together when accents sort alike', async () => {
	const subjects = {
		org: { schema: 'Organization', statements: {} },
		job1: { schema: 'EmploymentLink', statements: { Employer: relation( 'org' ), Employee: relation( 'p1' ) } },
		job2: { schema: 'EmploymentLink', statements: { Employer: relation( 'org' ), Employee: relation( 'p2' ) } },
		job3: { schema: 'EmploymentLink', statements: { Employer: relation( 'org' ), Employee: relation( 'p3' ) } },
		p1: person( 'A Ábel', 'A', 'Ábel' ),
		p2: person( 'B Abel', 'B', 'Abel' ),
		p3: person( 'C Ábel', 'C', 'Ábel' )
	};
	const { root } = await setup( subjects );
	const headings = root.subjectList.nextElementSibling.children[ 2 ].children.map( ( group ) => group.children[ 0 ].textContent );
	assert.deepEqual( headings, [ 'A', 'Á' ] );
} );

test( 'keeps unknown and non-letter initial groups together', async () => {
	const subjects = {
		org: { schema: 'Organization', statements: {} },
		job1: { schema: 'EmploymentLink', statements: { Employer: relation( 'org' ), Employee: relation( 'p1' ) } },
		job2: { schema: 'EmploymentLink', statements: { Employer: relation( 'org' ), Employee: relation( 'p2' ) } },
		job3: { schema: 'EmploymentLink', statements: { Employer: relation( 'org' ), Employee: relation( 'p3' ) } },
		p1: person( '#Smith', '', '#Smith' ),
		p2: person( 'Amy Allen', 'Amy', 'Allen' ),
		p3: person( 'Unknown employee', '', '' )
	};
	const { root } = await setup( subjects );
	const headings = root.subjectList.nextElementSibling.children[ 2 ].children.map( ( group ) => group.children[ 0 ].textContent );
	assert.deepEqual( headings, [ 'A', '#' ] );
} );

test( 'shows Employments instead of Employees on a Person', async () => {
	const { root } = await setup( { org: person( 'John Doe', 'John', 'Doe' ) } );
	assert.equal( root.subjectList.nextElementSibling.children[ 0 ].textContent, 'Employments' );
} );

test( 'reports unavailable employment links rather than showing an incomplete list', async () => {
	const subjects = {
		org: { schema: 'Organization', statements: {} },
		broken: { schema: 'EmploymentLink', statements: { Employer: relation( 'org' ) } }
	};
	const { root } = await setup( subjects );
	assert.match( root.subjectList.nextElementSibling.children[ 1 ].textContent, /could not load/i );
} );

test( 'refreshes the list after the Subject view changes', async () => {
	const subjects = {
		org: { schema: 'Organization', statements: {} },
		john: person( 'John Doe', 'John', 'Doe' )
	};
	const { root, change } = await setup( subjects );
	assert.match( root.subjectList.nextElementSibling.children[ 2 ].textContent, /no employees/i );
	subjects.job = { schema: 'EmploymentLink', statements: { Employer: relation( 'org' ), Employee: relation( 'john' ) } };
	change();
	await new Promise( ( resolve ) => setTimeout( resolve, 150 ) );
	assert.equal( root.subjectList.nextElementSibling.children[ 2 ].children[ 0 ].children[ 0 ].textContent, 'D' );
} );

test( 'does not reload when either generated section changes', async () => {
	const { root, requests, change } = await setup( { org: { schema: 'Organization', statements: {} } } );
	const section = root.subjectList.nextElementSibling;
	const ownerships = section.nextElementSibling;
	assert.equal( ownerships.children[ 0 ].textContent, 'Ownerships' );
	const managements = ownerships.nextElementSibling;
	assert.equal( managements.children[ 0 ].textContent, 'Managements' );
	const count = requests.length;
	change( [
		{ type: 'childList', target: section, addedNodes: [ element( 'p' ) ], removedNodes: [] },
		{ type: 'childList', target: ownerships, addedNodes: [ element( 'p' ) ], removedNodes: [] },
		{ type: 'childList', target: managements, addedNodes: [ element( 'p' ) ], removedNodes: [] },
		{ type: 'childList', target: root, addedNodes: [ section, ownerships, managements ], removedNodes: [] }
	] );
	await new Promise( ( resolve ) => setTimeout( resolve, 150 ) );
	assert.equal( requests.length, count );
} );
