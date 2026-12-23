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
