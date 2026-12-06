/* global monomiAdmin */
( function () {
	'use strict';

	var apiFetch = window.wp && window.wp.apiFetch;
	var __ = window.wp && window.wp.i18n ? window.wp.i18n.__ : function ( s ) {
		return s;
	};
	var sprintf = window.wp && window.wp.i18n ? window.wp.i18n.sprintf : function ( s ) {
		return s;
	};
	var data = window.monomiAdmin || {};

	if ( ! apiFetch ) {
		return;
	}

	function wait( ms ) {
		return new Promise( function ( resolve ) {
			window.setTimeout( resolve, ms );
		} );
	}

	// Runs an evidence job one slice at a time until it is no longer running.
	function driveJob( id ) {
		return apiFetch( {
			path: '/monomi/v1/jobs/' + encodeURIComponent( id ) + '/run',
			method: 'POST',
		} ).then( function ( job ) {
			if ( job && job.status === 'running' ) {
				return wait( job.locked ? 2000 : 0 ).then( function () {
					return driveJob( id );
				} );
			}
			return job;
		} );
	}

	// Analyze, then finish the evidence job if one was started.
	function analyze( slug, force ) {
		return apiFetch( {
			path: '/monomi/v1/analyze',
			method: 'POST',
			data: { slug: slug, force: !! force },
		} ).then( function ( result ) {
			if ( result && result.job && result.job.status === 'running' ) {
				return driveJob( result.job.id );
			}
			return result;
		} );
	}

	function setProgress( text ) {
		var el = document.querySelector( '.monomi-progress' );
		if ( el ) {
			el.textContent = text;
		}
	}

	// Analyze one plugin at a time to avoid admin timeouts, then reload to render results server-side.
	function runSequential( items ) {
		var i = 0;
		var failed = 0;
		function next() {
			if ( i >= items.length ) {
				setProgress( failed ? sprintf( __( 'Done with %d error(s). Reloading…', 'monomi' ), failed ) : __( 'Done. Reloading…', 'monomi' ) );
				window.location.reload();
				return;
			}
			var item = items[ i++ ];
			setProgress( sprintf( __( 'Analyzing %1$d of %2$d…', 'monomi' ), i, items.length ) );
			analyze( item.slug, item.force )
				.catch( function () {
					failed++;
				} )
				.then( next );
		}
		next();
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.monomi-analyze' );
		if ( button ) {
			event.preventDefault();
			button.disabled = true;
			button.textContent = __( 'Analyzing…', 'monomi' );
			analyze( button.getAttribute( 'data-slug' ), button.getAttribute( 'data-force' ) === '1' )
				.then( function () {
					window.location.reload();
				} )
				.catch( function ( error ) {
					button.disabled = false;
					button.textContent = ( error && error.message ) || __( 'Analysis failed', 'monomi' );
				} );
			return;
		}
		var all = event.target.closest( '.monomi-analyze-all' );
		if ( all ) {
			event.preventDefault();
			all.disabled = true;
			var items = [];
			document.querySelectorAll( '.monomi-analyze' ).forEach( function ( el ) {
				items.push( { slug: el.getAttribute( 'data-slug' ), force: false } );
			} );
			if ( ! items.length && data.badges ) {
				Object.keys( data.badges ).forEach( function ( file ) {
					items.push( { slug: data.badges[ file ].slug, force: false } );
				} );
			}
			runSequential( items );
		}
	} );

	// "Details" links from the Plugins and Updates screens point at #monomi-{slug}: open that plugin's details.
	function openFromHash() {
		var hash = window.location.hash;
		if ( ! hash || hash.indexOf( '#monomi-' ) !== 0 ) {
			return;
		}
		var target = document.getElementById( decodeURIComponent( hash.slice( 1 ) ) );
		var details = target && target.querySelector( 'details.monomi-details' );
		if ( details ) {
			details.open = true;
			var summary = details.querySelector( 'summary' );
			if ( summary ) {
				summary.focus();
			}
		}
	}
	openFromHash();
	window.addEventListener( 'hashchange', openFromHash );

	// Jobs left running (e.g. the page was reloaded): continue them while the page is open.
	var pendingJobs = Array.prototype.slice.call( document.querySelectorAll( '[data-monomi-job]' ) );
	if ( pendingJobs.length ) {
		pendingJobs
			.reduce( function ( chain, el ) {
				return chain.then( function () {
					el.textContent = __( 'Collecting evidence…', 'monomi' );
					return driveJob( el.getAttribute( 'data-monomi-job' ) ).catch( function () {} );
				} );
			}, Promise.resolve() )
			.then( function () {
				window.location.reload();
			} );
	}

	// update-core.php: add badges next to each plugin row and a bulk button.
	if ( data.screen === 'update-core.php' && data.badges ) {
		var table = document.getElementById( 'update-plugins-table' );
		if ( ! table ) {
			return;
		}
		Object.keys( data.badges ).forEach( function ( file ) {
			var input = table.querySelector( 'input[type="checkbox"][value="' + window.CSS.escape( file ) + '"]' );
			if ( ! input ) {
				return;
			}
			var cell = input.closest( 'tr' ).querySelector( 'td.plugin-title' );
			if ( ! cell ) {
				return;
			}
			var span = document.createElement( 'p' );
			span.className = 'monomi-inline';
			// Server-rendered, escaped HTML from Admin_Page::badge().
			span.innerHTML = data.badges[ file ].html;
			cell.appendChild( span );
		} );
		// Sit next to core's "Update Plugins" button, in the paragraph right above the table;
		// create our own paragraph if core's markup has changed.
		var coreButton = document.getElementById( 'upgrade-plugins' );
		var bar = coreButton && coreButton.parentNode.nextElementSibling === table ? coreButton.parentNode : null;
		if ( ! bar ) {
			bar = document.createElement( 'p' );
			table.parentNode.insertBefore( bar, table );
		}
		bar.classList.add( 'monomi-update-core-bar' );
		var button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'button monomi-analyze-all';
		button.textContent = __( 'Analyze update risk for all plugins', 'monomi' );
		var progress = document.createElement( 'span' );
		progress.className = 'monomi-progress';
		progress.setAttribute( 'aria-live', 'polite' );
		bar.appendChild( button );
		bar.appendChild( progress );
	}
} )();
