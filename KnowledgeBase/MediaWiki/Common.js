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
		let section = null;
		let ownershipSection = null;
		let generation = 0;
		let timer;

		function placeSection() {
			const anchor = root.querySelector( '.ext-neowiki-subject-page__subject' ) || root;
			if ( section !== null && anchor.nextElementSibling !== section ) {
				anchor.after( section );
			}
			const ownershipAnchor = section || anchor;
			if ( ownershipSection !== null && ownershipAnchor.nextElementSibling !== ownershipSection ) {
				ownershipAnchor.after( ownershipSection );
			}
		}

		function show( content ) {
			if ( section === null ) {
				section = document.createElement( 'section' );
				const heading = document.createElement( 'h2' );
				heading.textContent = 'Employees';
				section.append( heading );
				placeSection();
			}
			section.replaceChildren( section.children[ 0 ], content );
		}

		function message( text ) {
			const paragraph = document.createElement( 'p' );
			paragraph.textContent = text;
			return paragraph;
		}

		function fetchSubject( id, expand ) {
			return fetch( base + encodeURIComponent( id ) + ( expand ? '?expand=relations' : '' ) )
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

		function renderPeople( people ) {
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
				list.append( item );
			} );
			return content;
		}

		function loadEmployees( organization, bundle, version ) {
			return Promise.resolve().then( function () {
				const employeeIds = new Set();
				for ( const id of targets( organization, 'Employments' ) ) {
					const employment = bundle.subjects[ id ];
					if ( !employment || employment.schema !== 'EmploymentLink' ||
						!targets( employment, 'Employer' ).includes( subjectId ) ) {
						throw new Error( 'Invalid or missing Employment Link: ' + id );
					}
					const employees = targets( employment, 'Employee' );
					if ( employees.length !== 1 ) {
						throw new Error( 'Employment Link must have one Employee: ' + id );
					}
					employeeIds.add( employees[ 0 ] );
				}
				return fetchPeople( Array.from( employeeIds ) );
			} ).then( function ( people ) {
				if ( version === generation ) {
					show( people.length ? renderPeople( people ) : message( 'No employees listed.' ) );
				}
			} ).catch( function ( error ) {
				console.error( 'Could not load employees:', error );
				if ( version === generation ) {
					show( message( 'Could not load employees. Reload the page to try again.' ) );
				}
			} );
		}

		function showOwnerships( ...content ) {
			if ( ownershipSection === null ) {
				ownershipSection = document.createElement( 'section' );
				const heading = document.createElement( 'h2' );
				heading.textContent = 'Ownerships';
				ownershipSection.append( heading );
				placeSection();
			}
			ownershipSection.replaceChildren( ownershipSection.children[ 0 ], ...content );
		}

		function ownershipRows( entries ) {
			const rows = { owners: [], owned: [] };
			for ( const entry of entries ) {
				const link = entry.subject;
				if ( !link || link.schema !== 'OwnershipLink' ) {
					continue;
				}
				if ( !Array.isArray( entry.propertyNames ) ) {
					throw new Error( 'Invalid referencing Subject' );
				}
				if ( !entry.propertyNames.includes( 'Owner' ) && !entry.propertyNames.includes( 'Organization' ) ) {
					continue;
				}
				if ( typeof link.id !== 'string' || !link.statements ) {
					throw new Error( 'Invalid Ownership Link' );
				}
				const owners = targets( link, 'Owner' );
				const organizations = targets( link, 'Organization' );
				if ( owners.length !== 1 || organizations.length !== 1 ) {
					throw new Error( 'Ownership Link must have one Owner and one Organization: ' + link.id );
				}
				if ( organizations[ 0 ] === subjectId ) {
					rows.owners.push( { partyId: owners[ 0 ], linkId: link.id } );
				}
				if ( owners[ 0 ] === subjectId ) {
					rows.owned.push( { partyId: organizations[ 0 ], linkId: link.id } );
				}
			}
			return rows;
		}

		function fetchOwnershipParties( rows ) {
			const ids = Array.from( new Set( rows.owners.concat( rows.owned ).map( ( row ) => row.partyId ) ) );
			const parties = new Map();
			let next = 0;
			function worker() {
				if ( next >= ids.length ) {
					return Promise.resolve();
				}
				const id = ids[ next++ ];
				return fetchSubject( id, false ).then( function ( bundle ) {
					const party = bundle.subjects[ id ];
					if ( ( party.schema !== 'Person' && party.schema !== 'Organization' ) ||
						typeof party.displayName !== 'string' ) {
						throw new Error( 'Invalid ownership party: ' + id );
					}
					parties.set( id, {
						name: party.displayNameIsGenerated ? '(' + id + ')' : party.displayName,
						schema: party.schema
					} );
					return worker();
				} );
			}
			return Promise.all( Array.from( { length: Math.min( 6, ids.length ) }, worker ) )
				.then( function () {
					if ( rows.owned.some( ( row ) => parties.get( row.partyId ).schema !== 'Organization' ) ) {
						throw new Error( 'Owned Subject is not an Organization' );
					}
					return parties;
				} );
		}

		function ownershipCreator( kind, subjectSchema, close ) {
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

			typeLabel.textContent = 'Owner type: ';
			for ( const name of [ 'Person', 'Organization' ] ) {
				const option = document.createElement( 'option' );
				option.value = name;
				option.textContent = name;
				type.append( option );
			}
			type.value = kind === 'owner' ? 'Person' : 'Organization';
			type.dataset.ownershipControl = 'owner-type';
			typeLabel.append( type );
			typeLabel.hidden = kind !== 'owner';
			searchLabel.textContent = kind === 'owner' ? 'Find owner: ' : 'Find Organization: ';
			query.type = 'search';
			searchLabel.append( query );
			search.type = 'button';
			search.textContent = 'Search';
			search.dataset.ownershipControl = 'search';
			resultsLabel.textContent = 'Select a Subject: ';
			results.dataset.ownershipControl = 'results';
			resultsLabel.append( results );
			save.type = 'button';
			save.textContent = 'Create Ownership Link';
			save.dataset.ownershipControl = 'save';
			save.disabled = true;
			cancel.type = 'button';
			cancel.textContent = 'Cancel';
			cancel.dataset.ownershipControl = 'cancel';
			cancel.addEventListener( 'click', close );
			status.dataset.ownershipControl = 'status';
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
				const owner = kind === 'owner' ? selected : subjectId;
				const organization = kind === 'owner' ? subjectId : selected;
				const payload = {
					schema: 'OwnershipLink',
					statements: {
						Owner: { propertyType: 'relation', value: [ { target: owner } ] },
						Organization: { propertyType: 'relation', value: [ { target: organization } ] }
					}
				};
				saving = true;
				save.disabled = true;
				search.disabled = true;
				type.disabled = true;
				query.disabled = true;
				results.disabled = true;
				cancel.disabled = true;
				status.textContent = 'Creating Ownership Link...';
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
						return loadOwnerships( { schema: subjectSchema }, generation ).then( function () {
							const confirmation = message( 'Ownership Link created. ' );
							const details = document.createElement( 'a' );
							details.href = mw.util.getUrl( 'Special:Subject/' + id );
							details.textContent = 'Edit ownership details';
							confirmation.append( details );
							ownershipSection.append( confirmation );
						} );
					} )
					.catch( function ( error ) {
						console.error( 'Could not create Ownership Link:', error );
						status.textContent = 'Could not confirm Ownership Link creation: ' + error.message +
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

		function ownershipGroup( headingText, rows, parties, kind, subjectSchema ) {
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
					details.textContent = 'Ownership details';
					item.append( party, separator, details );
					list.append( item );
				} );
				group.append( list );
			}
			const add = document.createElement( 'button' );
			add.type = 'button';
			add.textContent = kind === 'owner' ? 'Add owner' : 'Add owned Organization';
			add.dataset.ownershipControl = kind === 'owner' ? 'add-owner' : 'add-owned';
			add.addEventListener( 'click', function () {
				add.disabled = true;
				const form = ownershipCreator( kind, subjectSchema, function () {
					group.removeChild( form );
					add.disabled = false;
				} );
				group.append( form );
			} );
			group.append( add );
			return group;
		}

		function loadOwnerships( subject, version ) {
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
					const rows = ownershipRows( result.referencingSubjects );
					return fetchOwnershipParties( rows ).then( ( parties ) => ( { rows, parties } ) );
				} )
				.then( function ( result ) {
					if ( version !== generation ) {
						return;
					}
					const content = [ message( 'Up to 50 referencing Subjects are checked; results may be incomplete.' ) ];
					if ( subject.schema === 'Organization' ) {
						content.push( ownershipGroup( 'Owners', result.rows.owners, result.parties, 'owner', subject.schema ) );
					}
					content.push( ownershipGroup( 'Owned organizations', result.rows.owned, result.parties, 'owned', subject.schema ) );
					showOwnerships( ...content );
				} )
				.catch( function ( error ) {
					console.error( 'Could not load ownerships:', error );
					if ( version === generation ) {
						showOwnerships( message( 'Could not load ownerships. Reload the page to try again.' ) );
					}
				} );
		}

		function load( version ) {
			return fetchSubject( subjectId, true ).then( function ( bundle ) {
				const subject = bundle.subjects[ subjectId ];
				if ( subject.schema !== 'Organization' && subject.schema !== 'Person' ) {
					observer.disconnect();
					return;
				}
				if ( ownershipSection === null && version === generation ) {
					showOwnerships( message( 'Loading ownerships...' ) );
				}
				const reads = [ loadOwnerships( subject, version ) ];
				if ( subject.schema === 'Organization' ) {
					if ( section === null && version === generation ) {
						show( message( 'Loading employees...' ) );
					}
					reads.push( loadEmployees( subject, bundle, version ) );
				}
				return Promise.all( reads );
			} ).catch( function ( error ) {
				console.error( 'Could not load Subject:', error );
				if ( version === generation ) {
					showOwnerships( message( 'Could not load ownerships. Reload the page to try again.' ) );
				}
			} );
		}

		const observer = new MutationObserver( function ( records ) {
			placeSection();
			if ( records.every( function ( record ) {
				if ( ( section !== null && section.contains( record.target ) ) ||
					( ownershipSection !== null && ownershipSection.contains( record.target ) ) ) {
					return true;
				}
				if ( record.type !== 'childList' ) {
					return false;
				}
				const nodes = Array.from( record.addedNodes ).concat( Array.from( record.removedNodes ) );
				return nodes.length > 0 && nodes.every( ( node ) => node === section || node === ownershipSection );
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
