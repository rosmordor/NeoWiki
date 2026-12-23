const { test } = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );

const root = path.join( __dirname, '../../KnowledgeBase' );
const read = ( ...parts ) => JSON.parse( fs.readFileSync( path.join( root, ...parts ), 'utf8' ) );

test( 'the Knowledge Base provides its own Schemas', () => {
	assert.deepEqual( fs.readdirSync( path.join( root, 'Schema' ) ).sort(), [
		'Country.json', 'EmploymentLink.json', 'Fact.json', 'ManagementLink.json',
		'Organization.json', 'OwnershipLink.json', 'Person.json'
	] );
	assert.equal( read( 'Schema', 'Country.json' ).subjectsAreControlled, true );
	assert.ok( read( 'Schema', 'Person.json' ).propertyDefinitions[ 'External ID' ] );
	assert.ok( read( 'Schema', 'Organization.json' ).propertyDefinitions[ 'Legal name' ] );
} );

test( 'Organizations may have Facts with a begin date, optional end date, details and web links', () => {
	const facts = read( 'Schema', 'Organization.json' ).propertyDefinitions.Facts;
	assert.equal( facts.type, 'relation' );
	assert.deepEqual( facts.targetSchemas, [ 'Fact' ] );
	assert.equal( facts.multiple, true );
	assert.equal( facts.required, undefined );
	const fact = read( 'Schema', 'Fact.json' );
	assert.equal( fact.subjectsAreDependent, true );
	assert.equal( fact.propertyDefinitions[ 'Begin date' ].type, 'date' );
	assert.equal( fact.propertyDefinitions[ 'Begin date' ].required.severity, 'error' );
	assert.equal( fact.propertyDefinitions[ 'End date' ].type, 'date' );
	assert.equal( fact.propertyDefinitions[ 'End date' ].required, undefined );
	assert.equal( fact.propertyDefinitions.Details.type, 'text' );
	assert.equal( fact.propertyDefinitions.Details.required.severity, 'error' );
	assert.equal( fact.propertyDefinitions[ 'Web links' ].type, 'url' );
	assert.equal( fact.propertyDefinitions[ 'Web links' ].multiple, true );
	assert.equal( fact.propertyDefinitions[ 'Web links' ].required, undefined );
} );

test( 'the seed has four countries and John Doe, whose country relation resolves', () => {
	const folders = [ [ 'Countries', 'Country' ], [ 'Person', 'Person' ] ];
	const subjects = folders.flatMap( ( [ folder, schema ] ) => fs.readdirSync( path.join( root, 'Subject', folder ) ).map( ( name ) => {
		const page = read( 'Subject', folder, name );
		assert.ok( page.subjects[ page.mainSubject ] );
		assert.equal( page.subjects[ page.mainSubject ].schema, schema );
		return { id: page.mainSubject, ...page.subjects[ page.mainSubject ] };
	} ) );
	assert.deepEqual(
		subjects.filter( ( subject ) => subject.schema === 'Country' ).map( ( subject ) => subject.label ).sort(),
		[ 'Estonia', 'Germany', 'Russia', 'USA' ]
	);
	const people = subjects.filter( ( subject ) => subject.schema === 'Person' );
	assert.equal( people.length, 1 );
	assert.equal( people[ 0 ].label, 'John Doe' );
	assert.equal( read( 'Subject', 'Person', 'Doe John.json' ).mainSubject, people[ 0 ].id );
	const relation = people[ 0 ].statements.Countries.value[ 0 ];
	assert.match( relation.id, /^r[1-9A-HJ-NP-Za-km-z]{14}$/ );
	assert.equal( subjects.find( ( subject ) => subject.id === relation.target ).label, 'USA' );
} );

test( 'country seed filenames match their labels', () => {
	for ( const label of [ 'Estonia', 'Germany', 'Russia', 'USA' ] ) {
		const page = read( 'Subject', 'Countries', label + '.json' );
		assert.equal( page.subjects[ page.mainSubject ].label, label );
	}
} );

test( 'Acme and John Doe share a valid Employment Link', () => {
	const organizationPage = read( 'Subject', 'Organizations', 'Acme Ltd.json' );
	const employmentPage = read( 'Subject', 'EmploymentLinks', 'John Doe - Acme Ltd.json' );
	const personPage = read( 'Subject', 'Person', 'Doe John.json' );
	const organization = organizationPage.subjects[ organizationPage.mainSubject ];
	const employment = employmentPage.subjects[ employmentPage.mainSubject ];
	const person = personPage.subjects[ personPage.mainSubject ];
	assert.equal( organization.schema, 'Organization' );
	assert.equal( organization.label, 'Acme Ltd' );
	assert.deepEqual( organization.statements[ 'External ID' ].value, [ 'organization-001' ] );
	assert.deepEqual( organization.statements[ 'Legal name' ].value, [ 'Acme Ltd' ] );
	assert.deepEqual( organization.statements[ 'Registration number' ].value, [ 'organization-001' ] );
	assert.equal( employment.schema, 'EmploymentLink' );
	assert.equal( employment.statements.Employee.value[ 0 ].target, personPage.mainSubject );
	assert.equal( employment.statements.Employer.value[ 0 ].target, organizationPage.mainSubject );
	assert.equal( person.statements.Employments.value[ 0 ].target, employmentPage.mainSubject );
	assert.equal( organization.statements.Employments.value[ 0 ].target, employmentPage.mainSubject );
	const definitions = read( 'Schema', 'Organization.json' ).propertyDefinitions;
	assert.equal( definitions.Ownerships.required, undefined );
	assert.equal( definitions.Managements.required, undefined );
} );

test( 'deployment waits for QLever before writing the seed', () => {
	const makefile = fs.readFileSync( path.join( root, '../Makefile' ), 'utf8' );
	const target = makefile.match( /^knowledge-base:.*(?:\n\t.*)+/m )[ 0 ];
	assert.ok( target.indexOf( '_wait-knowledge-base-stores' ) > 0 );
	assert.ok( target.indexOf( '_wait-knowledge-base-stores' ) < target.indexOf( '_first-run-knowledge-base' ) );
} );

test( 'explicit reseeding restores the customized menu after demo import', () => {
	const makefile = fs.readFileSync( path.join( root, '../Makefile' ), 'utf8' );
	const target = makefile.match( /^seed-knowledge-base:.*(?:\n\t.*)+/m )[ 0 ];
	assert.ok( target.indexOf( 'import-knowledge-base' ) > target.indexOf( 'ImportKnowledgeBase.php' ) );
} );

test( 'site JavaScript and sidebar imports refresh the web server cache', () => {
	const makefile = fs.readFileSync( path.join( root, '../Makefile' ), 'utf8' );
	const target = makefile.match( /^import-knowledge-base:.*(?:\n\t.*)+/m )[ 0 ];
	assert.ok( target.indexOf( 'restart mediawiki' ) > target.indexOf( 'MediaWiki:Common.js' ) );
	assert.ok( target.indexOf( '_wait-mw' ) > target.indexOf( 'restart mediawiki' ) );
} );

test( 'seeding does not take over a normal wiki account', () => {
	const script = fs.readFileSync( path.join( root, 'ImportKnowledgeBase.php' ), 'utf8' );
	assert.doesNotMatch( script, /newSystemUser\([^;\n]*['"]steal['"]/ );
	assert.match( script, /if \( \$user === null \)/ );
} );
