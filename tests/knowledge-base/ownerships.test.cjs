const { test } = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const vm = require( 'node:vm' );

function element( tag ) {
	let value = '';
	return {
		tag,
		dataset: {},
		children: [],
		get value() { return value; },
		set value( next ) {
			value = tag === 'select' && !this.children.some( ( child ) => child.value === next ) ? '' : next;
		},
		append( ...children ) { this.children.push( ...children ); },
		removeChild( child ) { this.children.splice( this.children.indexOf( child ), 1 ); },
		replaceChildren( ...children ) { this.children = children; },
		setAttribute( name, value ) { this[ name ] = value; },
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

function management( manager, organization ) {
	return { schema: 'ManagementLink', statements: { Manager: relation( manager ), Organization: relation( organization ) } };
}

function employment( employee, employer ) {
	return { schema: 'EmploymentLink', statements: { Employee: relation( employee ), Employer: relation( employer ) } };
}

async function setup( subjects, id, options = {} ) {
	const root = element( 'div' );
	root.subjectList = element( 'ul' );
	root.querySelector = ( selector ) => selector === '.ext-neowiki-subject-page__subject' ? root.subjectList : null;
	root.dataset.mwNeowikiSubjectId = id;
	const requests = [];
	let writeCount = 0;
	let referencesCount = 0;
	let token = 'test-token';
	let observer;
	const context = {
		URL, URLSearchParams, Intl, setTimeout, clearTimeout,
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
			user: { tokens: { get: () => token, set: ( name, value ) => { token = value; } } },
			Api: class {
				async get() { return { query: { tokens: { csrftoken: 'fresh-token' } } }; }
			},
			util: { getUrl: ( title ) => '/wiki/' + title }
		},
		fetch: async ( url, config ) => {
			requests.push( url );
			if ( url.endsWith( '/subject/validate' ) ) {
				options.validations?.push( JSON.parse( config.body ) );
				return { ok: true, json: async () => ( { violations: options.violations || [] } ) };
			}
			if ( config?.method === 'POST' ) {
				const write = JSON.parse( config.body );
				options.writes?.push( write );
				options.tokens?.push( config.headers[ 'X-CSRF-TOKEN' ] );
				writeCount++;
				if ( options.writeError ) {
					return { ok: false, status: 422, json: async () => options.writeError };
				}
				if ( options.failWrite || writeCount <= ( options.failWrites ?? 0 ) ) {
					return { ok: false, status: 403, json: async () => ( { message: 'Permission denied' } ) };
				}
				if ( options.persistWrite ) {
					subjects[ 'new-link' ] = { schema: write.schema, statements: write.statements };
				}
				return { ok: true, json: async () => ( {
					subject: { id: 'new-link' }, violations: options.writeViolations || []
				} ) };
			}
			if ( url.includes( '/subjects?' ) ) {
				if ( options.failSearch ) {
					return { ok: false, status: 500 };
				}
				const params = new URL( url, 'https://wiki.example' ).searchParams;
				return {
					ok: true,
					json: async () => ( {
						subjects: Object.entries( subjects )
							.filter( ( [ , subject ] ) => subject.schema === params.get( 'schema' ) )
							.map( ( [ subjectId, subject ] ) => ( { id: subjectId, ...subject } ) ),
						nextCursor: null
					} )
				};
			}
			if ( url.endsWith( '/schema/FamilyRelationship' ) ) {
				if ( options.failFamilySchema ) {
					return { ok: false, status: 500 };
				}
				return { ok: true, json: async () => ( { schema: options.familySchema || JSON.parse(
					fs.readFileSync( 'KnowledgeBase/Schema/FamilyRelationship.json', 'utf8' )
				) } ) };
			}
			const match = url.match( /\/subject\/([^/?]+)/ );
			const subjectId = decodeURIComponent( match[ 1 ] );
			if ( url.includes( '/referencingSubjects' ) ) {
				if ( options.failReferences ) {
					return { ok: false, status: 500 };
				}
				if ( ++referencesCount > 1 && options.refreshWait ) {
					await options.refreshWait;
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
	return { root, requests, change: ( records = [
		{ type: 'childList', target: root, addedNodes: [ element( 'div' ) ], removedNodes: [] }
	] ) => observer( records ) };
}

function find( node, predicate ) {
	if ( predicate( node ) ) {
		return node;
	}
	for ( const child of node.children ) {
		const result = find( child, predicate );
		if ( result ) {
			return result;
		}
	}
	return undefined;
}

function control( node, name ) {
	const result = find( node, ( child ) => child.dataset?.ownershipControl === name );
	assert.ok( result, name + ' control exists' );
	return result;
}

function managementControl( node, name ) {
	const result = find( node, ( child ) => child.dataset?.managementControl === name );
	assert.ok( result, name + ' management control exists' );
	return result;
}

function managementSection( root ) {
	let section = root.subjectList.nextElementSibling;
	while ( section && section.children[ 0 ]?.textContent !== 'Managements' ) {
		section = section.nextElementSibling;
	}
	assert.ok( section, 'Managements section exists' );
	return section;
}

function familySection( root ) {
	let section = root.subjectList.nextElementSibling;
	while ( section && section.children[ 0 ]?.textContent !== 'Family Relationships' ) {
		section = section.nextElementSibling;
	}
	assert.ok( section, 'Family Relationships section exists' );
	return section;
}

function familyControl( root, name ) {
	const result = find( root, ( child ) => child.dataset?.familyControl === name );
	assert.ok( result, name + ' family control exists' );
	return result;
}

function familyRelationship( first, second, statements = {} ) {
	return { schema: 'FamilyRelationship', statements: {
		'Person 1': relation( first ), 'Person 2': relation( second ), ...statements
	} };
}

test( 'shows family relationships from both sides with Schema labels and available details', async () => {
	const subjects = {
		person: { ...named( 'Person', 'Current Person' ), pageTitle: 'People:Current' },
		alex: { ...named( 'Person', 'Alex' ), pageTitle: 'People:Alex' },
		beth: { ...named( 'Person', 'Beth' ), pageTitle: 'Beth' },
		first: familyRelationship( 'person', 'alex', {
			'Relationship type': { propertyType: 'select', value: [ 'oFamilyRel00002' ] },
			'Start date': { propertyType: 'date', value: [ '2001-02-03' ] },
			'End date': { propertyType: 'date', value: [ '2010' ] },
			Details: { propertyType: 'text', value: [ 'Met abroad' ] }
		} ),
		second: familyRelationship( 'beth', 'person', {
			'Relationship type': { propertyType: 'select', value: [ 'oFamilyRel00003' ] }
		} )
	};
	const { root, requests } = await setup( subjects, 'person' );
	const section = familySection( root );
	assert.match( section.children[ 1 ].textContent, /50.*may be incomplete/i );
	const rows = section.children[ 2 ].children;
	assert.equal( rows.length, 2 );
	assert.equal( rows[ 0 ].children[ 0 ].textContent, 'Alex' );
	assert.equal( rows[ 0 ].children[ 0 ].href, '/wiki/People:Alex' );
	assert.match( rows[ 0 ].children[ 1 ].textContent, /Marriage.*2001-02-03.*2010.*Met abroad/ );
	assert.equal( rows[ 1 ].children[ 0 ].href, '/wiki/Beth' );
	assert.match( rows[ 1 ].children[ 1 ].textContent, /Sibling/ );
	assert.doesNotMatch( rows[ 1 ].children[ 1 ].textContent, /Start date|End date|Details/ );
	assert.equal( requests.filter( ( url ) => url.includes( '/referencingSubjects' ) ).length, 1 );
	assert.ok( requests.includes( '/w/rest.php/neowiki/v0/subject/alex?expand=page' ) );
} );

test( 'retains separate relationships, signals unknown or legacy types, and skips self-relations', async () => {
	const { root } = await setup( {
		person: named( 'Person', 'Current' ),
		other: { ...named( 'Person', 'Other' ), pageTitle: 'Other' },
		first: familyRelationship( 'person', 'other', {
			'Relationship type': { propertyType: 'select', value: [ 'missing-option' ] }
		} ),
		second: familyRelationship( 'other', 'person', {
			'Relationship type': { propertyType: 'text', value: [ 'Old value' ] }
		} ),
		self: familyRelationship( 'person', 'person' )
	}, 'person' );
	const rows = familySection( root ).children[ 2 ].children;
	assert.equal( rows.length, 2 );
	assert.match( rows[ 0 ].children[ 1 ].textContent, /unknown.*missing-option/i );
	assert.match( rows[ 1 ].children[ 1 ].textContent, /Old value.*legacy/i );
} );

test( 'reports failed family lookups and does not add the section to Organizations or historical revisions', async () => {
	const subjects = {
		person: named( 'Person', 'Current' ),
		other: named( 'Person', 'Other' ),
		link: familyRelationship( 'person', 'other', {
			'Relationship type': { propertyType: 'select', value: [ 'oFamilyRel00001' ] }
		} )
	};
	const failed = await setup( subjects, 'person', { failFamilySchema: true } );
	assert.match( familySection( failed.root ).children[ 1 ].textContent, /could not load/i );
	const organization = await setup( { org: named( 'Organization', 'Org' ) }, 'org' );
	assert.equal( managementSection( organization.root ).nextElementSibling, undefined );
	const historical = await setup( subjects, 'person', { wgRevisionId: 1, wgCurRevisionId: 2 } );
	assert.equal( historical.root.subjectList.nextElementSibling, undefined );
} );

test( 'refreshes family relationships after Subject changes without reacting to its own updates', async () => {
	const subjects = {
		person: named( 'Person', 'Current' ),
		other: { ...named( 'Person', 'Other' ), pageTitle: 'Other' }
	};
	const { root, requests, change } = await setup( subjects, 'person' );
	const section = familySection( root );
	assert.match( section.children[ 2 ].textContent, /no family relationships/i );
	subjects.link = familyRelationship( 'person', 'other', {
		'Relationship type': { propertyType: 'select', value: [ 'oFamilyRel00001' ] }
	} );
	change();
	await new Promise( ( resolve ) => setTimeout( resolve, 150 ) );
	assert.equal( section.children[ 2 ].children[ 0 ].children[ 0 ].textContent, 'Other' );
	const count = requests.length;
	change( [ { type: 'childList', target: section, addedNodes: [ element( 'p' ) ], removedNodes: [] } ] );
	await new Promise( ( resolve ) => setTimeout( resolve, 150 ) );
	assert.equal( requests.length, count );
} );

test( 'creates a family relationship with the selected parent and optional properties', async () => {
	const writes = [];
	const { root, requests } = await setup( {
		person: named( 'Person', 'Current' ),
		other: { ...named( 'Person', 'Other' ), pageTitle: 'Other' },
		org: named( 'Organization', 'Not a person' )
	}, 'person', { writes, persistWrite: true } );
	const section = familySection( root );
	assert.equal( familyControl( section, 'create' ).textContent, 'Create family relationship' );
	await familyControl( section, 'create' ).click();
	await familyControl( section, 'search' ).click();
	const query = requests.find( ( url ) => url.includes( '/subjects?' ) );
	assert.equal( new URL( query, 'https://wiki.example' ).searchParams.get( 'schema' ), 'Person' );
	const results = familyControl( section, 'results' );
	assert.ok( !results.children.some( ( option ) => option.value === 'person' ) );
	results.value = 'other';
	results.change();
	assert.equal( familyControl( section, 'save' ).disabled, true );
	familyControl( section, 'relationship-type' ).value = 'oFamilyRel00001';
	familyControl( section, 'relationship-type' ).change();
	assert.equal( familyControl( section, 'parent' ).disabled, false );
	assert.equal( familyControl( section, 'save' ).disabled, true );
	familyControl( section, 'parent' ).value = 'selected';
	familyControl( section, 'parent' ).change();
	familyControl( section, 'start-date' ).value = '2000-01-02';
	familyControl( section, 'end-date' ).value = '2010-03';
	familyControl( section, 'details' ).value = 'Details about the relationship';
	await familyControl( section, 'save' ).click();
	assert.deepEqual( writes[ 0 ], {
		schema: 'FamilyRelationship',
		statements: {
			'Person 1': { propertyType: 'relation', value: [ { target: 'other' } ] },
			'Person 2': { propertyType: 'relation', value: [ { target: 'person' } ] },
			'Relationship type': { propertyType: 'select', value: [ 'oFamilyRel00001' ] },
			'Start date': { propertyType: 'date', value: [ '2000-01-02' ] },
			'End date': { propertyType: 'date', value: [ '2010-03' ] },
			Details: { propertyType: 'text', value: [ 'Details about the relationship' ] }
		}
	} );
	assert.equal( familySection( root ).children[ 2 ].children[ 0 ].children[ 0 ].textContent, 'Other' );
	assert.ok( find( familySection( root ), ( node ) => node.href === '/wiki/Special:Subject/new-link' ) );
} );

test( 'creates a Parent-Child with the current Person as parent and a Marriage without a parent', async () => {
	for ( const relationshipType of [ 'oFamilyRel00001', 'oFamilyRel00002' ] ) {
		const writes = [];
		const { root } = await setup( {
			person: named( 'Person', 'Current' ), other: named( 'Person', 'Other' )
		}, 'person', { writes } );
		const section = familySection( root );
		await familyControl( section, 'create' ).click();
		await familyControl( section, 'search' ).click();
		familyControl( section, 'results' ).value = 'other';
		familyControl( section, 'results' ).change();
		familyControl( section, 'relationship-type' ).value = relationshipType;
		familyControl( section, 'relationship-type' ).change();
		if ( relationshipType === 'oFamilyRel00001' ) {
			familyControl( section, 'parent' ).value = 'current';
			familyControl( section, 'parent' ).change();
		}
		await familyControl( section, 'save' ).click();
		assert.equal( writes[ 0 ].statements[ 'Person 1' ].value[ 0 ].target, 'person' );
		assert.equal( writes[ 0 ].statements[ 'Person 2' ].value[ 0 ].target, 'other' );
		assert.equal( writes[ 0 ].statements[ 'Relationship type' ].value[ 0 ], relationshipType );
		assert.equal( writes[ 0 ].statements[ 'Start date' ], undefined );
	}
} );

test( 'reports family Schema, search and server validation errors without losing the form', async () => {
	const subjects = { person: named( 'Person', 'Current' ), other: named( 'Person', 'Other' ) };
	const schemaFailure = await setup( subjects, 'person', { failFamilySchema: true } );
	const failedSection = familySection( schemaFailure.root );
	await familyControl( failedSection, 'create' ).click();
	assert.match( familyControl( failedSection, 'status' ).textContent, /could not load.*schema/i );
	assert.equal( familyControl( failedSection, 'save' ).disabled, true );

	const options = { failSearch: true, writeError: {
		message: 'Validation failed',
		violations: [ { propertyName: 'Start date', code: 'invalid-date', severity: 'error', args: [] } ]
	} };
	const { root } = await setup( subjects, 'person', options );
	const section = familySection( root );
	await familyControl( section, 'create' ).click();
	await familyControl( section, 'search' ).click();
	assert.match( familyControl( section, 'status' ).textContent, /could not search/i );
	options.failSearch = false;
	await familyControl( section, 'search' ).click();
	familyControl( section, 'results' ).value = 'other';
	familyControl( section, 'results' ).change();
	familyControl( section, 'relationship-type' ).value = 'oFamilyRel00002';
	familyControl( section, 'relationship-type' ).change();
	familyControl( section, 'start-date' ).value = 'not-a-date';
	await familyControl( section, 'save' ).click();
	assert.match( familyControl( section, 'status' ).textContent, /Start date.*invalid-date/i );
	assert.equal( familyControl( section, 'start-date' ).value, 'not-a-date' );
	assert.equal( familyControl( section, 'save' ).disabled, false );
	familyControl( section, 'cancel' ).click();
	assert.equal( familyControl( section, 'create' ).disabled, false );
} );

test( 'shows server validation while editing and warnings returned after creation', async () => {
	const validations = [];
	const violation = { propertyName: 'Start date', code: 'invalid-date', severity: 'error', args: [] };
	const { root } = await setup( {
		person: named( 'Person', 'Current' ), other: named( 'Person', 'Other' )
	}, 'person', { validations, violations: [ violation ], writeViolations: [ violation ] } );
	const section = familySection( root );
	await familyControl( section, 'create' ).click();
	await familyControl( section, 'search' ).click();
	familyControl( section, 'results' ).value = 'other';
	familyControl( section, 'results' ).change();
	familyControl( section, 'relationship-type' ).value = 'oFamilyRel00002';
	familyControl( section, 'relationship-type' ).change();
	familyControl( section, 'start-date' ).value = 'bad';
	familyControl( section, 'start-date' ).input();
	await new Promise( ( resolve ) => setTimeout( resolve, 500 ) );
	assert.equal( validations.at( -1 ).statements[ 'Start date' ].value[ 0 ], 'bad' );
	assert.match( familyControl( section, 'validation' ).textContent, /Start date.*invalid-date/i );
	assert.match( familyControl( section, 'start-date-error' ).textContent, /invalid-date/i );
	await familyControl( section, 'save' ).click();
	assert.match( section.children.at( -1 ).textContent, /Start date.*invalid-date/i );
} );

test( 'uses the current Schema options and refreshes an expired CSRF token', async () => {
	const tokens = [];
	const writes = [];
	const familySchema = JSON.parse( fs.readFileSync( 'KnowledgeBase/Schema/FamilyRelationship.json', 'utf8' ) );
	familySchema.propertyDefinitions[ 'Relationship type' ].options = [ { id: 'custom-parent', label: 'Parent-Child' } ];
	const { root } = await setup( {
		person: named( 'Person', 'Current' ), other: named( 'Person', 'Other' )
	}, 'person', { familySchema, tokens, writes, failWrites: 1 } );
	const section = familySection( root );
	await familyControl( section, 'create' ).click();
	await familyControl( section, 'search' ).click();
	familyControl( section, 'results' ).value = 'other';
	familyControl( section, 'results' ).change();
	familyControl( section, 'relationship-type' ).value = 'custom-parent';
	familyControl( section, 'relationship-type' ).change();
	assert.equal( familyControl( section, 'parent' ).disabled, false );
	familyControl( section, 'parent' ).value = 'selected';
	familyControl( section, 'parent' ).change();
	await familyControl( section, 'save' ).click();
	assert.deepEqual( tokens, [ 'test-token', 'fresh-token' ] );
	assert.equal( writes[ 1 ].statements[ 'Relationship type' ].value[ 0 ], 'custom-parent' );
	assert.equal( writes[ 1 ].statements[ 'Person 1' ].value[ 0 ].target, 'other' );
} );

test( 'preserves a family creation form when the Subject view refreshes', async () => {
	const { root, change } = await setup( {
		person: named( 'Person', 'Current' ), other: named( 'Person', 'Other' )
	}, 'person' );
	const section = familySection( root );
	await familyControl( section, 'create' ).click();
	await familyControl( section, 'search' ).click();
	familyControl( section, 'results' ).value = 'other';
	familyControl( section, 'results' ).change();
	familyControl( section, 'relationship-type' ).value = 'oFamilyRel00002';
	familyControl( section, 'relationship-type' ).change();
	familyControl( section, 'details' ).value = 'Draft details';
	change();
	await new Promise( ( resolve ) => setTimeout( resolve, 150 ) );
	assert.equal( familyControl( section, 'results' ).value, 'other' );
	assert.equal( familyControl( section, 'details' ).value, 'Draft details' );
	assert.equal( familyControl( section, 'create' ).disabled, true );
} );

test( 'closes the family form after a successful save while the list refreshes', async () => {
	let releaseRefresh;
	const refreshWait = new Promise( ( resolve ) => { releaseRefresh = resolve; } );
	const { root } = await setup( {
		person: named( 'Person', 'Current' ), other: named( 'Person', 'Other' )
	}, 'person', { refreshWait } );
	const section = familySection( root );
	await familyControl( section, 'create' ).click();
	await familyControl( section, 'search' ).click();
	familyControl( section, 'results' ).value = 'other';
	familyControl( section, 'results' ).change();
	familyControl( section, 'relationship-type' ).value = 'oFamilyRel00002';
	familyControl( section, 'relationship-type' ).change();
	const saving = familyControl( section, 'save' ).click();
	await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	assert.equal( find( section, ( node ) => node.dataset?.familyControl === 'save' ), undefined );
	releaseRefresh();
	await saving;
} );

function employmentControl( node, name ) {
	const result = find( node, ( child ) => child.dataset?.employmentControl === name );
	assert.ok( result, name + ' employment control exists' );
	return result;
}

test( 'shows a Person’s employers with distinct Employment Link details', async () => {
	const { root } = await setup( {
		person: named( 'Person', 'Doe John' ),
		org: named( 'Organization', 'Acme Ltd' ),
		job1: employment( 'person', 'org' ),
		job2: employment( 'person', 'org' )
	}, 'person' );
	const section = root.subjectList.nextElementSibling;
	assert.equal( section.children[ 0 ].textContent, 'Employments' );
	assert.match( section.children[ 1 ].textContent, /50.*may be incomplete/i );
	const rows = section.children[ 2 ].children[ 1 ].children;
	assert.equal( rows.length, 2 );
	assert.equal( rows[ 0 ].children[ 0 ].textContent, 'Acme Ltd' );
	assert.equal( rows[ 0 ].children[ 2 ].href, '/wiki/Special:Subject/job1' );
	assert.equal( rows[ 1 ].children[ 2 ].href, '/wiki/Special:Subject/job2' );
} );

test( 'creates an Employment Link from either party', async () => {
	for ( const current of [ 'person', 'org' ] ) {
		const writes = [];
		const { root, requests } = await setup( {
			person: named( 'Person', 'Doe John' ),
			org: named( 'Organization', 'Acme Ltd' )
		}, current, { writes, persistWrite: true } );
		const section = root.subjectList.nextElementSibling;
		employmentControl( section, current === 'person' ? 'add-employer' : 'add-employee' ).click();
		await employmentControl( section, 'search' ).click();
		const searchUrl = requests.find( ( url ) => url.includes( '/subjects?' ) );
		assert.equal( new URL( searchUrl, 'https://wiki.example' ).searchParams.get( 'schema' ),
			current === 'person' ? 'Organization' : 'Person' );
		employmentControl( section, 'results' ).value = current === 'person' ? 'org' : 'person';
		employmentControl( section, 'results' ).change();
		await employmentControl( section, 'save' ).click();
		assert.equal( writes[ 0 ].schema, 'EmploymentLink' );
		assert.equal( writes[ 0 ].statements.Employee.value[ 0 ].target, 'person' );
		assert.equal( writes[ 0 ].statements.Employer.value[ 0 ].target, 'org' );
		const refreshed = root.subjectList.nextElementSibling;
		const group = current === 'person' ? refreshed.children[ 2 ].children[ 1 ] :
			refreshed.children[ 2 ].children[ 0 ].children[ 1 ];
		assert.equal( group.children[ 0 ].children[ 2 ].href, '/wiki/Special:Subject/new-link' );
	}
} );

test( 'reports failed Employment Link lookups', async () => {
	const { root } = await setup( { person: named( 'Person', 'Doe John' ) }, 'person', { failReferences: true } );
	assert.match( root.subjectList.nextElementSibling.children[ 1 ].textContent, /could not load employments/i );
} );

test( 'reports failed Employment Link creation and preserves the form', async () => {
	const { root } = await setup( {
		person: named( 'Person', 'Doe John' ),
		org: named( 'Organization', 'Acme Ltd' )
	}, 'person', { failWrite: true } );
	const section = root.subjectList.nextElementSibling;
	employmentControl( section, 'add-employer' ).click();
	await employmentControl( section, 'search' ).click();
	employmentControl( section, 'results' ).value = 'org';
	employmentControl( section, 'results' ).change();
	await employmentControl( section, 'save' ).click();
	assert.match( employmentControl( section, 'status' ).textContent, /permission denied/i );
	assert.equal( employmentControl( section, 'save' ).disabled, false );
} );

test( 'Person and Organization Schemas no longer define Employments', () => {
	for ( const schema of [ 'Person', 'Organization' ] ) {
		const data = JSON.parse( fs.readFileSync( 'KnowledgeBase/Schema/' + schema + '.json', 'utf8' ) );
		assert.equal( data.propertyDefinitions.Employments, undefined );
	}
} );

test( 'shows managed Organizations and separate Management Link details on a Person page', async () => {
	const { root } = await setup( {
		person: named( 'Person', 'Doe John' ),
		org: named( 'Organization', 'Acme Ltd' ),
		link1: management( 'person', 'org' ),
		link2: management( 'person', 'org' )
	}, 'person' );
	const section = managementSection( root );
	assert.match( section.children[ 1 ].textContent, /50.*may be incomplete/i );
	const group = section.children[ 2 ];
	assert.equal( group.children[ 0 ].textContent, 'Managed organizations' );
	const rows = group.children[ 1 ].children;
	assert.equal( rows.length, 2 );
	assert.equal( rows[ 0 ].children[ 0 ].textContent, 'Acme Ltd' );
	assert.equal( rows[ 0 ].children[ 2 ].href, '/wiki/Special:Subject/link1' );
	assert.equal( rows[ 1 ].children[ 2 ].href, '/wiki/Special:Subject/link2' );
} );

test( 'shows Managers on an Organization page without a forward Managements Relation', async () => {
	const { root } = await setup( {
		person: named( 'Person', 'Doe John' ),
		org: named( 'Organization', 'Acme Ltd' ),
		link: management( 'person', 'org' )
	}, 'org' );
	const section = managementSection( root );
	assert.equal( section.children[ 2 ].children[ 0 ].textContent, 'Managers' );
	const row = section.children[ 2 ].children[ 1 ].children[ 0 ];
	assert.equal( row.children[ 0 ].textContent, 'Doe John' );
	assert.equal( row.children[ 2 ].textContent, 'Management details' );
} );

test( 'creates a Management Link from each side with the correct parties', async () => {
	for ( const current of [ 'person', 'org' ] ) {
		const writes = [];
		const { root, requests } = await setup( {
			person: named( 'Person', 'Doe John' ),
			org: named( 'Organization', 'Acme Ltd' )
		}, current, { writes } );
		const section = managementSection( root );
		managementControl( section, current === 'person' ? 'add-managed' : 'add-manager' ).click();
		await managementControl( section, 'search' ).click();
		const searchUrl = requests.find( ( url ) => url.includes( '/subjects?' ) );
		assert.equal( new URL( searchUrl, 'https://wiki.example' ).searchParams.get( 'schema' ),
			current === 'person' ? 'Organization' : 'Person' );
		managementControl( section, 'results' ).value = current === 'person' ? 'org' : 'person';
		managementControl( section, 'results' ).change();
		await managementControl( section, 'save' ).click();
		assert.equal( writes[ 0 ].schema, 'ManagementLink' );
		assert.equal( writes[ 0 ].statements.Manager.value[ 0 ].target, 'person' );
		assert.equal( writes[ 0 ].statements.Organization.value[ 0 ].target, 'org' );
	}
} );

test( 'reports failed Management Link lookups and creation', async () => {
	const failed = await setup( { person: named( 'Person', 'Doe John' ) }, 'person', { failReferences: true } );
	assert.match( managementSection( failed.root ).children[ 1 ].textContent, /could not load managements/i );

	const { root } = await setup( {
		person: named( 'Person', 'Doe John' ),
		org: named( 'Organization', 'Acme Ltd' )
	}, 'person', { failWrite: true } );
	const section = managementSection( root );
	managementControl( section, 'add-managed' ).click();
	await managementControl( section, 'search' ).click();
	managementControl( section, 'results' ).value = 'org';
	managementControl( section, 'results' ).change();
	await managementControl( section, 'save' ).click();
	assert.match( managementControl( section, 'status' ).textContent, /permission denied/i );
} );

test( 'refreshes Management labels and isolates invalid Ownership Links', async () => {
	const subjects = {
		person: named( 'Person', 'Doe John' ),
		org: named( 'Organization', 'Acme Ltd' ),
		management: management( 'person', 'org' ),
		brokenOwnership: { schema: 'OwnershipLink', statements: { Owner: relation( 'person' ) } }
	};
	const { root, change, requests } = await setup( subjects, 'person' );
	assert.match( ownershipSection( root ).children[ 1 ].textContent, /could not load ownerships/i );
	assert.equal( managementSection( root ).children[ 2 ].children[ 1 ].children[ 0 ].children[ 0 ].textContent, 'Acme Ltd' );
	assert.equal( requests.filter( ( url ) => url.includes( '/referencingSubjects' ) ).length, 1 );
	subjects.org.displayName = 'Renamed Ltd';
	change();
	await new Promise( ( resolve ) => setTimeout( resolve, 150 ) );
	assert.equal( managementSection( root ).children[ 2 ].children[ 1 ].children[ 0 ].children[ 0 ].textContent, 'Renamed Ltd' );
} );

test( 'reports a Management Link whose manager is not a Person', async () => {
	const { root } = await setup( {
		org: named( 'Organization', 'Acme Ltd' ),
		owner: named( 'Organization', 'Parent Ltd' ),
		link: management( 'owner', 'org' )
	}, 'org' );
	assert.match( managementSection( root ).children[ 1 ].textContent, /could not load managements/i );
} );

test( 'Person and Organization Schemas no longer define Managements', () => {
	for ( const schema of [ 'Person', 'Organization' ] ) {
		const data = JSON.parse( fs.readFileSync( 'KnowledgeBase/Schema/' + schema + '.json', 'utf8' ) );
		assert.equal( data.propertyDefinitions.Managements, undefined );
	}
} );

test( 'creates an Ownership Link from the Person page with the selected Organization', async () => {
	const writes = [];
	const { root } = await setup( {
		person: named( 'Person', 'Doe John' ),
		org: named( 'Organization', 'Acme Ltd' )
	}, 'person', { writes } );
	const section = ownershipSection( root );
	control( section, 'add-owned' ).click();
	await control( section, 'search' ).click();
	control( section, 'results' ).value = 'org';
	control( section, 'results' ).change();
	assert.equal( control( section, 'save' ).disabled, false );
	await control( section, 'save' ).click();
	assert.deepEqual( writes[ 0 ].statements, {
		Owner: { propertyType: 'relation', value: [ { target: 'person' } ] },
		Organization: { propertyType: 'relation', value: [ { target: 'org' } ] }
	} );
	assert.equal( writes[ 0 ].schema, 'OwnershipLink' );
} );

test( 'creates an Ownership Link from the Organization page with the selected Person', async () => {
	const writes = [];
	const { root } = await setup( {
		person: named( 'Person', 'Doe John' ),
		org: named( 'Organization', 'Acme Ltd' )
	}, 'org', { writes } );
	const section = ownershipSection( root );
	control( section, 'add-owner' ).click();
	await control( section, 'search' ).click();
	control( section, 'results' ).value = 'person';
	control( section, 'results' ).change();
	await control( section, 'save' ).click();
	assert.equal( writes[ 0 ].statements.Owner.value[ 0 ].target, 'person' );
	assert.equal( writes[ 0 ].statements.Organization.value[ 0 ].target, 'org' );
} );

test( 'reports a failed Ownership Link creation and keeps the form available', async () => {
	const { root } = await setup( {
		person: named( 'Person', 'Doe John' ),
		org: named( 'Organization', 'Acme Ltd' )
	}, 'person', { failWrite: true } );
	const section = ownershipSection( root );
	control( section, 'add-owned' ).click();
	await control( section, 'search' ).click();
	control( section, 'results' ).value = 'org';
	control( section, 'results' ).change();
	await control( section, 'save' ).click();
	assert.match( control( section, 'status' ).textContent, /permission denied/i );
	assert.equal( control( section, 'save' ).disabled, false );
} );

test( 'can cancel ownership creation and reopen the form', async () => {
	const { root } = await setup( { person: named( 'Person', 'Doe John' ) }, 'person' );
	const section = ownershipSection( root );
	const add = control( section, 'add-owned' );
	add.click();
	control( section, 'cancel' ).click();
	assert.equal( add.disabled, false );
	assert.equal( find( section, ( child ) => child.dataset?.ownershipControl === 'search' ), undefined );
	add.click();
	assert.ok( control( section, 'search' ) );
} );

test( 'refreshes an expired CSRF token before retrying a refused creation', async () => {
	const tokens = [];
	const { root } = await setup( {
		person: named( 'Person', 'Doe John' ),
		org: named( 'Organization', 'Acme Ltd' )
	}, 'person', { failWrites: 1, tokens } );
	const section = ownershipSection( root );
	control( section, 'add-owned' ).click();
	await control( section, 'search' ).click();
	control( section, 'results' ).value = 'org';
	control( section, 'results' ).change();
	await control( section, 'save' ).click();
	assert.deepEqual( tokens, [ 'test-token', 'fresh-token' ] );
} );

test( 'can create an Ownership Link with an Organization as owner', async () => {
	const writes = [];
	const { root } = await setup( {
		owned: named( 'Organization', 'Acme Ltd' ),
		owner: named( 'Organization', 'Parent Ltd' )
	}, 'owned', { writes } );
	const section = ownershipSection( root );
	control( section, 'add-owner' ).click();
	control( section, 'owner-type' ).value = 'Organization';
	control( section, 'owner-type' ).change();
	await control( section, 'search' ).click();
	control( section, 'results' ).value = 'owner';
	control( section, 'results' ).change();
	await control( section, 'save' ).click();
	assert.equal( writes[ 0 ].statements.Owner.value[ 0 ].target, 'owner' );
	assert.equal( writes[ 0 ].statements.Organization.value[ 0 ].target, 'owned' );
} );

test( 'Person and Organization Schemas no longer define Ownerships', () => {
	for ( const schema of [ 'Person', 'Organization' ] ) {
		const data = JSON.parse( fs.readFileSync( 'KnowledgeBase/Schema/' + schema + '.json', 'utf8' ) );
		assert.equal( data.propertyDefinitions.Ownerships, undefined );
	}
} );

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
