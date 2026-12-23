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

mw.loader.using( 'mediawiki.util' ).then( function () {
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
		const organizationId = root.dataset.mwNeowikiSubjectId;
		const base = mw.config.get( 'wgScriptPath' ) + '/rest.php/neowiki/v0/subject/';
		const collator = new Intl.Collator( undefined, { sensitivity: 'base', numeric: true } );
		let section = null;
		let generation = 0;
		let timer;

		function placeSection() {
			if ( section === null ) {
				return;
			}
			const anchor = root.querySelector( '.ext-neowiki-subject-page__subject' ) || root;
			if ( anchor.nextElementSibling !== section ) {
				anchor.after( section );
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

		function load( version ) {
			return fetchSubject( organizationId, true ).then( function ( bundle ) {
				const organization = bundle.subjects[ organizationId ];
				if ( organization.schema !== 'Organization' ) {
					observer.disconnect();
					return;
				}
				if ( section === null && version === generation ) {
					show( message( 'Loading employees...' ) );
				}
				const employeeIds = new Set();
				for ( const id of targets( organization, 'Employments' ) ) {
					const employment = bundle.subjects[ id ];
					if ( !employment || employment.schema !== 'EmploymentLink' ||
						!targets( employment, 'Employer' ).includes( organizationId ) ) {
						throw new Error( 'Invalid or missing Employment Link: ' + id );
					}
					const employees = targets( employment, 'Employee' );
					if ( employees.length !== 1 ) {
						throw new Error( 'Employment Link must have one Employee: ' + id );
					}
					employeeIds.add( employees[ 0 ] );
				}
				return fetchPeople( Array.from( employeeIds ) ).then( function ( people ) {
					if ( version === generation ) {
						show( people.length ? renderPeople( people ) : message( 'No employees listed.' ) );
					}
				} );
			} ).catch( function ( error ) {
				console.error( 'Could not load employees:', error );
				if ( version === generation ) {
					show( message( 'Could not load employees. Reload the page to try again.' ) );
				}
			} );
		}

		const observer = new MutationObserver( function ( records ) {
			placeSection();
			if ( section !== null && records.every( function ( record ) {
				if ( section.contains( record.target ) ) {
					return true;
				}
				if ( record.type !== 'childList' ) {
					return false;
				}
				const nodes = Array.from( record.addedNodes ).concat( Array.from( record.removedNodes ) );
				return nodes.length > 0 && nodes.every( ( node ) => node === section );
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
