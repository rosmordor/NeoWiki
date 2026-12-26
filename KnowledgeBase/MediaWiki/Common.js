mw.loader.using( 'mediawiki.util' ).then( function () {
	mw.hook( 'wikipage.content' ).add( function () {
		const root = document.getElementById( 'alphabetical-subjects' );
		if ( !root || root.dataset.loaded === '1' ) {
			return;
		}
		root.dataset.loaded = '1';

		const list = document.createElement( 'ul' );
		const button = document.createElement( 'button' );
		const status = document.createElement( 'p' );
		let cursor = null;
		let count = 0;
		button.type = 'button';
		button.textContent = 'Load more';
		button.hidden = true;
		root.replaceChildren( list, button, status );

		function load() {
			button.disabled = true;
			status.textContent = 'Loading subjects...';
			const params = new URLSearchParams( {
				schema: root.dataset.schema,
				sort: 'name',
				direction: 'asc',
				limit: '50'
			} );
			if ( cursor !== null ) {
				params.set( 'cursor', cursor );
			}

			return fetch( mw.config.get( 'wgScriptPath' ) + '/rest.php/neowiki/v0/subjects?' + params )
				.then( function ( response ) {
					if ( !response.ok ) {
						throw new Error( 'HTTP ' + response.status );
					}
					return response.json();
				} )
				.then( function ( result ) {
					result.subjects.forEach( function ( subject ) {
						const item = document.createElement( 'li' );
						const link = document.createElement( 'a' );
						link.href = mw.util.getUrl( 'Special:Subject/' + subject.id );
						link.textContent = subject.displayNameIsGenerated ? '(' + subject.id + ')' : subject.displayName;
						item.append( link );
						list.append( item );
					} );
					count += result.subjects.length;
					cursor = result.nextCursor;
					button.hidden = cursor === null;
					button.textContent = 'Load more';
					status.textContent = count === 0 ? 'No subjects found.' : '';
				} )
				.catch( function ( error ) {
					console.error( 'Could not load subjects', error );
					status.textContent = 'Loading subjects failed. Please try again.';
					button.textContent = 'Retry';
					button.hidden = false;
				} )
				.finally( function () {
					button.disabled = false;
				} );
		}

		button.addEventListener( 'click', load );
		load();
	} );
} );

mw.loader.using( [ 'mediawiki.util', 'mediawiki.api' ] ).then( function () {
	mw.hook( 'wikipage.content' ).add( function () {
		const root = document.getElementById( 'ext-neowiki-main-subject' ) ||
			document.getElementById( 'ext-neowiki-subject' );
		const revision = mw.config.get( 'wgRevisionId' );
		const currentRevision = mw.config.get( 'wgCurRevisionId' );
		if ( !root || !root.dataset.mwNeowikiSubjectId || root.dataset.employeesLoaded === '1' ||
			( revision && currentRevision && revision !== currentRevision ) ) {
			return;
		}
		root.dataset.employeesLoaded = '1';
		const subjectId = root.dataset.mwNeowikiSubjectId;
		const base = mw.config.get( 'wgScriptPath' ) + '/rest.php/neowiki/v0/subject/';
		const collator = new Intl.Collator( undefined, { sensitivity: 'base', numeric: true } );
		const employment = {
			section: null, heading: 'Employments', schema: 'EmploymentLink', linkName: 'Employment Link',
			actor: 'Employee', target: 'Employer', actorSchemas: [ 'Person' ], actorGroup: 'Employees',
			targetGroup: 'Employers', actorLabel: 'employee', targetLabel: 'employer', control: 'employmentControl',
			addActor: 'add-employee', addTarget: 'add-employer', details: 'Employment details', editDetails: 'Edit employment details'
		};
		const ownership = {
			section: null, heading: 'Ownerships', schema: 'OwnershipLink', linkName: 'Ownership Link', actor: 'Owner',
			target: 'Organization', actorSchemas: [ 'Person', 'Organization' ], actorGroup: 'Owners', targetGroup: 'Owned organizations',
			actorLabel: 'owner', targetLabel: 'owned Organization', control: 'ownershipControl',
			addActor: 'add-owner', addTarget: 'add-owned', details: 'Ownership details', editDetails: 'Edit ownership details'
		};
		const management = {
			section: null, heading: 'Managements', schema: 'ManagementLink', linkName: 'Management Link', actor: 'Manager',
			target: 'Organization', actorSchemas: [ 'Person' ], actorGroup: 'Managers', targetGroup: 'Managed organizations',
			actorLabel: 'manager', targetLabel: 'managed Organization', control: 'managementControl',
			addActor: 'add-manager', addTarget: 'add-managed', details: 'Management details', editDetails: 'Edit management details'
		};
		const family = {
			section: null, heading: 'Family Relationships', actor: 'Person', actorSchemas: [ 'Person' ], expandPage: true
		};
		let generation = 0;
		let timer;

		function placeSection() {
			const anchor = root.querySelector( '.ext-neowiki-subject-page__subject' ) || root;
			if ( employment.section !== null && anchor.nextElementSibling !== employment.section ) {
				anchor.after( employment.section );
			}
			const ownershipAnchor = employment.section || anchor;
			if ( ownership.section !== null && ownershipAnchor.nextElementSibling !== ownership.section ) {
				ownershipAnchor.after( ownership.section );
			}
			const managementAnchor = ownership.section || ownershipAnchor;
			if ( management.section !== null && managementAnchor.nextElementSibling !== management.section ) {
				managementAnchor.after( management.section );
			}
			const familyAnchor = management.section || managementAnchor;
			if ( family.section !== null && familyAnchor.nextElementSibling !== family.section ) {
				familyAnchor.after( family.section );
			}
		}

		function message( text ) {
			const paragraph = document.createElement( 'p' );
			paragraph.textContent = text;
			return paragraph;
		}

		function fetchSubject( id, expand ) {
			return fetch( base + encodeURIComponent( id ) + ( expand ? '?expand=' + expand : '' ) )
				.then( function ( response ) {
					if ( !response.ok ) {
						throw new Error( 'HTTP ' + response.status + ' loading Subject ' + id );
					}
					return response.json();
				} )
				.then( function ( bundle ) {
					if ( !bundle.subjects || !bundle.subjects[ id ] ) {
						throw new Error( 'Subject not found: ' + id );
					}
					return bundle;
				} );
		}

		function targets( subject, name ) {
			const statement = subject.statements[ name ];
			if ( statement === undefined ) {
				return [];
			}
			if ( statement.propertyType !== 'relation' || !Array.isArray( statement.value ) ||
				statement.value.some( ( value ) => !value || typeof value.target !== 'string' ) ) {
				throw new Error( 'Invalid ' + name + ' Relation' );
			}
			return statement.value.map( ( value ) => value.target );
		}

		function text( subject, name ) {
			const statement = subject.statements[ name ];
			const value = statement && Array.isArray( statement.value ) ? statement.value[ 0 ] : null;
			return typeof value === 'string' ? value.trim() : '';
		}

		function fetchPeople( ids ) {
			const people = new Array( ids.length );
			let next = 0;
			function worker() {
				if ( next >= ids.length ) {
					return Promise.resolve();
				}
				const index = next++;
				const id = ids[ index ];
				return fetchSubject( id, false ).then( function ( bundle ) {
					const subject = bundle.subjects[ id ];
					if ( subject.schema !== 'Person' ) {
						throw new Error( 'Employee is not a Person: ' + id );
					}
					const last = text( subject, 'Last name' );
					const first = text( subject, 'First name' );
					const middle = text( subject, 'Middle name' );
					people[ index ] = {
						id: id, last: last, first: first, middle: middle,
						initial: last ? Array.from( last.normalize( 'NFC' ) )[ 0 ].toLocaleUpperCase() : '#',
						name: last ? [ last, first, middle ].filter( Boolean ).join( ' ' ) :
							( subject.displayNameIsGenerated ? '(' + id + ')' : subject.displayName )
					};
					return worker();
				} );
			}
			return Promise.all( Array.from( { length: Math.min( 6, ids.length ) }, worker ) )
				.then( function () { return people; } );
		}

		function renderPeople( people, rows ) {
			people.sort( ( a, b ) => {
				if ( ( a.initial === '#' ) !== ( b.initial === '#' ) ) {
					return a.initial === '#' ? 1 : -1;
				}
				return collator.compare( a.initial, b.initial ) ||
					( a.initial === b.initial ? 0 : a.initial < b.initial ? -1 : 1 ) ||
					collator.compare( a.last, b.last ) || collator.compare( a.first, b.first ) ||
					collator.compare( a.middle, b.middle ) || collator.compare( a.name, b.name ) ||
					collator.compare( a.id, b.id );
			} );
			const content = document.createElement( 'div' );
			let previous = null;
			let list;
			people.forEach( function ( person ) {
				const initial = person.initial;
				if ( initial !== previous ) {
					const group = document.createElement( 'div' );
					const heading = document.createElement( 'h3' );
					heading.textContent = initial;
					list = document.createElement( 'ul' );
					group.append( heading, list );
					content.append( group );
					previous = initial;
				}
				const item = document.createElement( 'li' );
				const link = document.createElement( 'a' );
				link.href = mw.util.getUrl( 'Special:Subject/' + person.id );
				link.textContent = person.name;
				item.append( link );
				rows.filter( ( row ) => row.partyId === person.id )
					.sort( ( first, second ) => collator.compare( first.linkId, second.linkId ) )
					.forEach( function ( row ) {
						const separator = document.createElement( 'span' );
						separator.textContent = ' — ';
						const details = document.createElement( 'a' );
						details.href = mw.util.getUrl( 'Special:Subject/' + row.linkId );
						details.textContent = employment.details;
						item.append( separator, details );
					} );
				list.append( item );
			} );
			return content;
		}

		function loadEmployments( subject, version, references ) {
			if ( subject.schema !== 'Organization' ) {
				return loadRelations( subject, version, employment, references );
			}
			return ( references || fetchReferences() ).then( function ( entries ) {
				const rows = relationRows( entries, employment ).actors;
				return fetchPeople( Array.from( new Set( rows.map( ( row ) => row.partyId ) ) ) )
					.then( ( people ) => ( { people, rows } ) );
			} ).then( function ( result ) {
				if ( version === generation ) {
					showRelations(
						employment,
						message( 'Up to 50 referencing Subjects are checked; results may be incomplete.' ),
						result.people.length ? renderPeople( result.people, result.rows ) : message( 'No employees found among the checked references.' ),
						addRelationButton( 'actor', subject.schema, employment, employment.section )
					);
				}
			} ).catch( function ( error ) {
				console.error( 'Could not load employees:', error );
				if ( version === generation ) {
					showRelations( employment, message( 'Could not load employees. Reload the page to try again.' ) );
				}
			} );
		}

		function showRelations( config, ...content ) {
			if ( config.section === null ) {
				config.section = document.createElement( 'section' );
				const heading = document.createElement( 'h2' );
				heading.textContent = config.heading;
				config.section.append( heading );
				placeSection();
			}
			config.section.replaceChildren( config.section.children[ 0 ], ...content );
		}

		function relationRows( entries, config ) {
			const rows = { actors: [], organizations: [] };
			for ( const entry of entries ) {
				const link = entry.subject;
				if ( !link || link.schema !== config.schema ) {
					continue;
				}
				if ( !Array.isArray( entry.propertyNames ) ) {
					throw new Error( 'Invalid referencing Subject' );
				}
				if ( !entry.propertyNames.includes( config.actor ) && !entry.propertyNames.includes( config.target ) ) {
					continue;
				}
				if ( typeof link.id !== 'string' || !link.statements ) {
					throw new Error( 'Invalid ' + config.schema );
				}
				const actors = targets( link, config.actor );
				const organizations = targets( link, config.target );
				if ( actors.length !== 1 || organizations.length !== 1 ) {
					throw new Error( config.schema + ' must have one ' + config.actor + ' and one ' + config.target + ': ' + link.id );
				}
				if ( organizations[ 0 ] === subjectId ) {
					rows.actors.push( { partyId: actors[ 0 ], linkId: link.id } );
				}
				if ( actors[ 0 ] === subjectId ) {
					rows.organizations.push( { partyId: organizations[ 0 ], linkId: link.id } );
				}
			}
			return rows;
		}

		function fetchRelationParties( rows, config ) {
			const ids = Array.from( new Set( rows.actors.concat( rows.organizations ).map( ( row ) => row.partyId ) ) );
			const parties = new Map();
			let next = 0;
			function worker() {
				if ( next >= ids.length ) {
					return Promise.resolve();
				}
				const id = ids[ next++ ];
				return fetchSubject( id, config.expandPage ? 'page' : false ).then( function ( bundle ) {
					const party = bundle.subjects[ id ];
					if ( ( party.schema !== 'Person' && party.schema !== 'Organization' ) ||
						typeof party.displayName !== 'string' ) {
						throw new Error( 'Invalid relation party: ' + id );
					}
					parties.set( id, {
						name: party.displayNameIsGenerated ? '(' + id + ')' : party.displayName,
						schema: party.schema, pageTitle: party.pageTitle
					} );
					return worker();
				} );
			}
			return Promise.all( Array.from( { length: Math.min( 6, ids.length ) }, worker ) )
				.then( function () {
					if ( rows.organizations.some( ( row ) => parties.get( row.partyId ).schema !== 'Organization' ) ) {
						throw new Error( 'Related Subject is not an Organization' );
					}
					if ( rows.actors.some( ( row ) => !config.actorSchemas.includes( parties.get( row.partyId ).schema ) ) ) {
						throw new Error( 'Invalid ' + config.actor + ' Schema' );
					}
					return parties;
				} );
		}

		function relationCreator( kind, subjectSchema, config, close ) {
			const form = document.createElement( 'div' );
			const typeLabel = document.createElement( 'label' );
			const type = document.createElement( 'select' );
			const searchLabel = document.createElement( 'label' );
			const query = document.createElement( 'input' );
			const search = document.createElement( 'button' );
			const resultsLabel = document.createElement( 'label' );
			const results = document.createElement( 'select' );
			const save = document.createElement( 'button' );
			const cancel = document.createElement( 'button' );
			const status = message( '' );
			let found = new Set();
			let searching = false;
			let saving = false;

			typeLabel.textContent = config.actor + ' type: ';
			for ( const name of kind === 'actor' ? config.actorSchemas : [ 'Organization' ] ) {
				const option = document.createElement( 'option' );
				option.value = name;
				option.textContent = name;
				type.append( option );
			}
			type.value = kind === 'actor' ? 'Person' : 'Organization';
			type.dataset[ config.control ] = 'owner-type';
			typeLabel.append( type );
			typeLabel.hidden = kind !== 'actor' || config.actorSchemas.length === 1;
			searchLabel.textContent = kind === 'actor' ? 'Find ' + config.actorLabel + ': ' : 'Find Organization: ';
			query.type = 'search';
			searchLabel.append( query );
			search.type = 'button';
			search.textContent = 'Search';
			search.dataset[ config.control ] = 'search';
			resultsLabel.textContent = 'Select a Subject: ';
			results.dataset[ config.control ] = 'results';
			resultsLabel.append( results );
			save.type = 'button';
			save.textContent = 'Create ' + config.linkName;
			save.dataset[ config.control ] = 'save';
			save.disabled = true;
			cancel.type = 'button';
			cancel.textContent = 'Cancel';
			cancel.dataset[ config.control ] = 'cancel';
			cancel.addEventListener( 'click', close );
			status.dataset[ config.control ] = 'status';
			status.setAttribute( 'role', 'status' );
			form.append( typeLabel, searchLabel, search, resultsLabel, save, cancel, status );

			function clearResults() {
				found = new Set();
				results.replaceChildren();
				save.disabled = true;
			}

			type.addEventListener( 'change', clearResults );
			query.addEventListener( 'input', clearResults );
			results.addEventListener( 'change', function () {
				save.disabled = !found.has( results.value );
			} );
			search.addEventListener( 'click', function () {
				if ( searching || saving ) {
					return Promise.resolve();
				}
				searching = true;
				search.disabled = true;
				query.disabled = true;
				type.disabled = true;
				cancel.disabled = true;
				clearResults();
				status.textContent = 'Searching...';
				const params = new URLSearchParams( {
					schema: type.value, search: query.value.trim(), sort: 'name', direction: 'asc', limit: '50'
				} );
				return fetch( mw.config.get( 'wgScriptPath' ) + '/rest.php/neowiki/v0/subjects?' + params )
					.then( function ( response ) {
						if ( !response.ok ) {
							throw new Error( 'HTTP ' + response.status );
						}
						return response.json();
					} )
					.then( function ( result ) {
						if ( !Array.isArray( result.subjects ) ) {
							throw new Error( 'Invalid Subject search response' );
						}
						const placeholder = document.createElement( 'option' );
						placeholder.value = '';
						placeholder.textContent = 'Select a Subject';
						results.append( placeholder );
						for ( const subject of result.subjects ) {
							if ( typeof subject.id !== 'string' || typeof subject.displayName !== 'string' ) {
								throw new Error( 'Invalid Subject search result' );
							}
							const option = document.createElement( 'option' );
							option.value = subject.id;
							option.textContent = ( subject.displayNameIsGenerated ? '(' + subject.id + ')' :
								subject.displayName ) + ' — ' + subject.id;
							found.add( subject.id );
							results.append( option );
						}
						results.value = '';
						status.textContent = found.size === 0 ? 'No Subjects found.' :
							( result.nextCursor ? 'More results may exist; refine your search.' : '' );
					} )
					.catch( function ( error ) {
						console.error( 'Could not search Subjects:', error );
						clearResults();
						status.textContent = 'Could not search Subjects. Please try again.';
					} )
					.finally( function () {
						searching = false;
						search.disabled = false;
						query.disabled = false;
						type.disabled = false;
						cancel.disabled = false;
					} );
			} );
			save.addEventListener( 'click', function () {
				if ( saving || !found.has( results.value ) ) {
					return Promise.resolve();
				}
				const selected = results.value;
				const actor = kind === 'actor' ? selected : subjectId;
				const organization = kind === 'actor' ? subjectId : selected;
				const payload = {
					schema: config.schema,
					statements: {}
				};
				payload.statements[ config.actor ] = { propertyType: 'relation', value: [ { target: actor } ] };
				payload.statements[ config.target ] = { propertyType: 'relation', value: [ { target: organization } ] };
				saving = true;
				save.disabled = true;
				search.disabled = true;
				type.disabled = true;
				query.disabled = true;
				results.disabled = true;
				cancel.disabled = true;
				status.textContent = 'Creating ' + config.linkName + '...';
				function send() {
					return fetch( mw.config.get( 'wgScriptPath' ) + '/rest.php/neowiki/v0/subjects', {
						method: 'POST',
						headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': mw.user.tokens.get( 'csrfToken' ) },
						body: JSON.stringify( payload )
					} );
				}
				return send()
					.then( function ( response ) {
						if ( response.status !== 403 ) {
							return response;
						}
						return new mw.Api().get( { action: 'query', meta: 'tokens', format: 'json' } )
							.then( function ( tokens ) {
								const token = tokens && tokens.query && tokens.query.tokens && tokens.query.tokens.csrftoken;
								if ( !token ) {
									return response;
								}
								mw.user.tokens.set( 'csrfToken', token );
								return send();
							} );
					} )
					.then( function ( response ) {
						return response.json().then( function ( body ) {
							if ( !response.ok ) {
								throw new Error( body.message || 'HTTP ' + response.status );
							}
							if ( !body.subject || typeof body.subject.id !== 'string' ) {
								throw new Error( 'Invalid create response' );
							}
							return body.subject.id;
						} );
					} )
					.then( function ( id ) {
						const subject = { schema: subjectSchema };
						const refresh = config === employment ?
							loadEmployments( subject, generation ) : loadRelations( subject, generation, config );
						return refresh.then( function () {
							const confirmation = message( config.linkName + ' created. ' );
							const details = document.createElement( 'a' );
							details.href = mw.util.getUrl( 'Special:Subject/' + id );
							details.textContent = config.editDetails;
							confirmation.append( details );
							config.section.append( confirmation );
						} );
					} )
					.catch( function ( error ) {
						console.error( 'Could not create ' + config.schema + ':', error );
						status.textContent = 'Could not confirm ' + config.linkName + ' creation: ' + error.message +
							'. Check existing links before retrying.';
					} )
					.finally( function () {
						saving = false;
						save.disabled = !found.has( results.value );
						search.disabled = false;
						type.disabled = false;
						query.disabled = false;
						results.disabled = false;
						cancel.disabled = false;
					} );
			} );
			return form;
		}

		function addRelationButton( kind, subjectSchema, config, parent ) {
			const add = document.createElement( 'button' );
			add.type = 'button';
			add.textContent = 'Add ' + ( kind === 'actor' ? config.actorLabel : config.targetLabel );
			add.dataset[ config.control ] = kind === 'actor' ? config.addActor : config.addTarget;
			add.addEventListener( 'click', function () {
				add.disabled = true;
				const form = relationCreator( kind, subjectSchema, config, function () {
					parent.removeChild( form );
					add.disabled = false;
				} );
				parent.append( form );
			} );
			return add;
		}

		function relationGroup( headingText, rows, parties, kind, subjectSchema, config ) {
			const group = document.createElement( 'div' );
			const heading = document.createElement( 'h3' );
			heading.textContent = headingText;
			group.append( heading );
			if ( rows.length === 0 ) {
				group.append( message( 'None found among the checked references.' ) );
			} else {
				const list = document.createElement( 'ul' );
				rows.sort( ( first, second ) => collator.compare( parties.get( first.partyId ).name, parties.get( second.partyId ).name ) ||
					collator.compare( first.linkId, second.linkId ) );
				rows.forEach( function ( row ) {
					const item = document.createElement( 'li' );
					const party = document.createElement( 'a' );
					party.href = mw.util.getUrl( 'Special:Subject/' + row.partyId );
					party.textContent = parties.get( row.partyId ).name;
					const separator = document.createElement( 'span' );
					separator.textContent = ' — ';
					const details = document.createElement( 'a' );
					details.href = mw.util.getUrl( 'Special:Subject/' + row.linkId );
					details.textContent = config.details;
					item.append( party, separator, details );
					list.append( item );
				} );
				group.append( list );
			}
			group.append( addRelationButton( kind, subjectSchema, config, group ) );
			return group;
		}

		function fetchReferences() {
			return fetch( base + encodeURIComponent( subjectId ) + '/referencingSubjects?limit=50' )
				.then( function ( response ) {
					if ( !response.ok ) {
						throw new Error( 'HTTP ' + response.status + ' loading referencing Subjects' );
					}
					return response.json();
				} )
				.then( function ( result ) {
					if ( !Array.isArray( result.referencingSubjects ) ) {
						throw new Error( 'Invalid referencing Subjects response' );
					}
					return result.referencingSubjects;
				} );
		}

		function loadRelations( subject, version, config, references ) {
			return ( references || fetchReferences() )
				.then( function ( entries ) {
					const rows = relationRows( entries, config );
					return fetchRelationParties( rows, config ).then( ( parties ) => ( { rows, parties } ) );
				} )
				.then( function ( result ) {
					if ( version !== generation ) {
						return;
					}
					const content = [ message( 'Up to 50 referencing Subjects are checked; results may be incomplete.' ) ];
					if ( subject.schema === 'Organization' ) {
						content.push( relationGroup( config.actorGroup, result.rows.actors, result.parties, 'actor', subject.schema, config ) );
					}
					if ( subject.schema === 'Person' || config.actorSchemas.includes( 'Organization' ) ) {
						content.push( relationGroup( config.targetGroup, result.rows.organizations, result.parties, 'organization', subject.schema, config ) );
					}
					showRelations( config, ...content );
				} )
				.catch( function ( error ) {
					console.error( 'Could not load ' + config.heading.toLowerCase() + ':', error );
					if ( version === generation ) {
						showRelations( config, message( 'Could not load ' + config.heading.toLowerCase() + '. Reload the page to try again.' ) );
					}
				} );
		}

		function loadFamilyRelationships( version, references ) {
			return references.then( function ( entries ) {
				const rows = [];
				for ( const entry of entries ) {
					const link = entry.subject;
					if ( !link || link.schema !== 'FamilyRelationship' ) {
						continue;
					}
					if ( !Array.isArray( entry.propertyNames ) || !link.statements || typeof link.id !== 'string' ) {
						throw new Error( 'Invalid FamilyRelationship' );
					}
					if ( !entry.propertyNames.includes( 'Person 1' ) && !entry.propertyNames.includes( 'Person 2' ) ) {
						continue;
					}
					const first = targets( link, 'Person 1' );
					const second = targets( link, 'Person 2' );
					if ( first.length !== 1 || second.length !== 1 ) {
						throw new Error( 'FamilyRelationship must have two Persons: ' + link.id );
					}
					if ( first[ 0 ] === subjectId && second[ 0 ] !== subjectId ) {
						rows.push( { partyId: second[ 0 ], linkId: link.id, link: link } );
					} else if ( second[ 0 ] === subjectId && first[ 0 ] !== subjectId ) {
						rows.push( { partyId: first[ 0 ], linkId: link.id, link: link } );
					}
				}
				const people = fetchRelationParties( { actors: rows, organizations: [] }, family );
				const needsOptions = rows.some( ( row ) => {
					const type = row.link.statements[ 'Relationship type' ];
					return type && type.propertyType === 'select';
				} );
				const options = needsOptions ? fetch( mw.config.get( 'wgScriptPath' ) +
					'/rest.php/neowiki/v0/schema/FamilyRelationship' ).then( function ( response ) {
					if ( !response.ok ) {
						throw new Error( 'HTTP ' + response.status + ' loading FamilyRelationship Schema' );
					}
					return response.json();
				} ).then( function ( result ) {
					const definition = result.schema && result.schema.propertyDefinitions &&
						result.schema.propertyDefinitions[ 'Relationship type' ];
					if ( !definition || definition.type !== 'select' || !Array.isArray( definition.options ) ) {
						throw new Error( 'Invalid FamilyRelationship Schema' );
					}
					return new Map( definition.options.map( ( option ) => [ option.id, option.label ] ) );
				} ) : Promise.resolve( new Map() );
				return Promise.all( [ people, options ] ).then( ( values ) =>
					( { rows: rows, people: values[ 0 ], options: values[ 1 ] } ) );
			} ).then( function ( result ) {
				if ( version !== generation ) {
					return;
				}
				const content = [ message( 'Up to 50 referencing Subjects are checked; results may be incomplete.' ) ];
				if ( result.rows.length === 0 ) {
					content.push( message( 'No family relationships found among the checked references.' ) );
				} else {
					const list = document.createElement( 'ul' );
					result.rows.sort( ( first, second ) =>
						collator.compare( result.people.get( first.partyId ).name, result.people.get( second.partyId ).name ) ||
						collator.compare( first.linkId, second.linkId ) );
					for ( const row of result.rows ) {
						const item = document.createElement( 'li' );
						const person = document.createElement( 'a' );
						const party = result.people.get( row.partyId );
						person.href = mw.util.getUrl( party.pageTitle || 'Special:Subject/' + row.partyId );
						person.textContent = party.name;
						const fields = [];
						const type = row.link.statements[ 'Relationship type' ];
						const value = text( row.link, 'Relationship type' );
						if ( value && type.propertyType === 'select' ) {
							fields.push( result.options.get( value ) || 'Unknown relationship type (' + value + ')' );
						} else if ( value ) {
							fields.push( value + ' (legacy relationship type)' );
						} else {
							fields.push( 'Relationship type unavailable' );
						}
						for ( const name of [ 'Start date', 'End date', 'Details' ] ) {
							const field = text( row.link, name );
							if ( field ) {
								fields.push( name + ': ' + field );
							}
						}
						const details = document.createElement( 'span' );
						details.textContent = ' — ' + fields.join( ' — ' );
						item.append( person, details );
						list.append( item );
					}
					content.push( list );
				}
				showRelations( family, ...content );
			} ).catch( function ( error ) {
				console.error( 'Could not load family relationships:', error );
				if ( version === generation ) {
					showRelations( family, message( 'Could not load family relationships. Reload the page to try again.' ) );
				}
			} );
		}

		function load( version ) {
			return fetchSubject( subjectId, false ).then( function ( bundle ) {
				const subject = bundle.subjects[ subjectId ];
				if ( subject.schema !== 'Organization' && subject.schema !== 'Person' ) {
					observer.disconnect();
					return;
				}
				employment.heading = subject.schema === 'Organization' ? 'Employees' : 'Employments';
				if ( version === generation ) {
					if ( employment.section === null ) {
						showRelations( employment, message( 'Loading ' + employment.heading.toLowerCase() + '...' ) );
					}
					if ( ownership.section === null ) {
						showRelations( ownership, message( 'Loading ownerships...' ) );
					}
					if ( management.section === null ) {
						showRelations( management, message( 'Loading managements...' ) );
					}
					if ( subject.schema === 'Person' && family.section === null ) {
						showRelations( family, message( 'Loading family relationships...' ) );
					}
				}
				const references = fetchReferences();
				const reads = [
					loadEmployments( subject, version, references ),
					loadRelations( subject, version, ownership, references ),
					loadRelations( subject, version, management, references )
				];
				if ( subject.schema === 'Person' ) {
					reads.push( loadFamilyRelationships( version, references ) );
				}
				return Promise.all( reads );
			} ).catch( function ( error ) {
				console.error( 'Could not load Subject:', error );
				if ( version === generation ) {
					showRelations( employment, message( 'Could not load employments. Reload the page to try again.' ) );
					showRelations( ownership, message( 'Could not load ownerships. Reload the page to try again.' ) );
					showRelations( management, message( 'Could not load managements. Reload the page to try again.' ) );
				}
			} );
		}

		const observer = new MutationObserver( function ( records ) {
			placeSection();
			if ( records.every( function ( record ) {
				if ( ( employment.section !== null && employment.section.contains( record.target ) ) ||
					( ownership.section !== null && ownership.section.contains( record.target ) ) ||
					( management.section !== null && management.section.contains( record.target ) ) ||
					( family.section !== null && family.section.contains( record.target ) ) ) {
					return true;
				}
				if ( record.type !== 'childList' ) {
					return false;
				}
				const nodes = Array.from( record.addedNodes ).concat( Array.from( record.removedNodes ) );
				return nodes.length > 0 && nodes.every( ( node ) =>
					node === employment.section || node === ownership.section || node === management.section || node === family.section );
			} ) ) {
				return;
			}
			const version = ++generation;
			clearTimeout( timer );
			timer = setTimeout( function () { load( version ); }, 100 );
		} );
		observer.observe( root, { childList: true, characterData: true, subtree: true } );
		load( ++generation );
	} );
} );
