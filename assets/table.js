/**
 * The list helpers the Events and Log tabs share (SPEC §9 AdminScreens): filters, paging, and the
 * loading, empty and error states, for a table filled from one of our REST routes.
 * Plain JS on purpose (AGENTS.md): no build step. Each tab's script calls perfcronTable.list().
 */
( function () {
	'use strict';

	function format( template, ...values ) {
		let i = 0;
		return template.replace( /%(?:(\d)\$)?[sd]/g, ( match, position ) =>
			String( values[ position ? Number( position ) - 1 : i++ ] )
		);
	}

	function el( tag, content, className ) {
		const node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( content !== undefined && content !== null ) {
			node.append( content );
		}
		return node;
	}

	// A hook name: a break opportunity only after each `_` (#229), added as DOM nodes, never as HTML.
	function hookName( hook ) {
		const code = el( 'code' );
		const parts = String( hook ).split( '_' );
		parts.forEach( ( part, i ) => {
			code.append( i < parts.length - 1 ? part + '_' : part );
			if ( i < parts.length - 1 ) {
				code.append( el( 'wbr' ) );
			}
		} );
		return code;
	}

	// A start or next-run time: the relative phrase, with the site-timezone time beneath it.
	function timeCell( timestamp, relative, local ) {
		const cell = el( 'td' );
		const time = el( 'time', relative );
		time.dateTime = new Date( timestamp * 1000 ).toISOString();
		cell.append( time, el( 'br' ), el( 'span', local, 'perfcron-muted' ) );
		return cell;
	}

	// An error's way to support (#201): a link to the Copy diagnostics section, after the error's own action.
	function appendDiagnosticsLink( state, data ) {
		if ( ! data.diagnosticsUrl ) {
			return;
		}
		const link = el( 'a', data.text.copyDiagnostics, 'perfcron-diagnostics-link' );
		link.href = data.diagnosticsUrl;
		state.append( ' ', link );
	}

	function number( value ) {
		return Number( value ).toLocaleString( document.documentElement.lang || undefined );
	}

	/**
	 * Wire one list. `options`: data (path, perPage, text, and optionally diagnosticsUrl: the error
	 * state then links to Copy diagnostics), form, table, state, pager, items (the
	 * key holding the rows), row (item → <tr>), filterKeys, and optionally failure (result → a
	 * message when a 200 response still means the list couldn't be read) and fix ({ label,
	 * working, failed, run }: a button shown with that message; run() returns a promise, and the
	 * list reloads once it resolves), onResult (result → nothing: called with each response
	 * that loaded) and onRows (called once the rows are in the table). Returns { reload }, which loads the open page again with the
	 * same filters.
	 */
	function list( options ) {
		const { data, form, table, state, pager } = options;
		const body = table.querySelector( 'tbody' );
		const text = data.text;
		let page = 1;
		let latest = 0;

		function filters() {
			const params = new URLSearchParams();
			new FormData( form ).forEach( ( value, key ) => {
				if ( String( value ).trim() !== '' ) {
					params.set( key, String( value ).trim() );
				}
			} );
			return params;
		}

		function button( label, disabled, toPage ) {
			const node = el( 'button', label, 'button' );
			node.type = 'button';
			node.disabled = disabled;
			node.addEventListener( 'click', () => load( toPage ) );
			return node;
		}

		function showPager( result ) {
			pager.replaceChildren();
			const pages = Number( result.pages || 1 );
			pager.hidden = pages <= 1;
			if ( pages > 1 ) {
				pager.append(
					button( text.previous, page <= 1, page - 1 ),
					el( 'span', format( text.pageOf, page, pages ) ),
					button( text.next, page >= pages, page + 1 )
				);
			}
		}

		function showError( message, fix ) {
			body.replaceChildren();
			pager.hidden = true;
			state.className = 'perfcron-state notice notice-error inline';
			const retry = el( 'button', text.retry, 'button-link' );
			retry.type = 'button';
			retry.addEventListener( 'click', () => load( page ) );
			state.replaceChildren( message, ' ', fix ? fixButton( fix ) : retry );
			appendDiagnosticsLink( state, data );
		}

		// The failure's own fix (Repair for a missing log table); the list reloads when it works.
		function fixButton( fix ) {
			const node = el( 'button', fix.label, 'button button-primary' );
			node.type = 'button';
			node.addEventListener( 'click', () => {
				node.disabled = true;
				state.className = 'perfcron-state';
				state.textContent = fix.working;
				fix.run()
					.then( () => load( 1 ) )
					.catch( ( error ) => showError( format( fix.failed, ( error && error.message ) || error ) ) );
			} );
			return node;
		}

		function show( result, params ) {
			const failure = options.failure && options.failure( result );
			if ( failure ) {
				showError( failure, options.fix );
				return;
			}
			const items = result[ options.items ] || [];
			// The last row of a later page was removed: show the page before instead.
			if ( items.length === 0 && page > 1 ) {
				load( page - 1 );
				return;
			}
			if ( options.onResult ) {
				options.onResult( result );
			}
			body.replaceChildren( ...items.map( options.row ) );
			labelCells( table );
			if ( options.onRows ) {
				options.onRows();
			}
			state.className = 'perfcron-state';
			if ( items.length === 0 ) {
				const filtered = options.filterKeys.some( ( key ) => params.has( key ) );
				state.textContent = filtered ? text.noMatch : text.empty;
			} else {
				state.textContent = Number( result.total ) === 1 ? text.one : format( text.count, number( result.total ) );
			}
			showPager( result );
		}

		function load( toPage ) {
			page = toPage;
			const params = filters();
			params.set( 'page', String( page ) );
			params.set( 'per_page', String( data.perPage ) );
			const request = ++latest;
			table.setAttribute( 'aria-busy', 'true' );
			state.className = 'perfcron-state';
			state.textContent = text.loading;
			window.wp
				.apiFetch( { path: data.path + '?' + params.toString() } )
				.then( ( result ) => request === latest && show( result, params ) )
				.catch( ( error ) => request === latest && showError( format( text.error, ( error && error.message ) || error ) ) )
				.finally( () => request === latest && table.removeAttribute( 'aria-busy' ) );
		}

		// #234: a link such as the Overview's counts opens the list already filtered (`&status=failed`).
		const fromUrl = new URLSearchParams( window.location.search );
		options.filterKeys.forEach( ( key ) => {
			const field = form.elements.namedItem( key );
			if ( fromUrl.has( key ) && field && 'value' in field ) {
				field.value = fromUrl.get( key );
			}
		} );

		form.addEventListener( 'submit', ( event ) => {
			event.preventDefault();
			load( 1 );
		} );
		form.querySelectorAll( 'select' ).forEach( ( select ) => select.addEventListener( 'change', () => load( 1 ) ) );
		load( 1 );
		return { reload: () => load( page ) };
	}

	// On a phone the table stacks (#229): each cell carries its column's heading for the CSS to show.
	// Call it again after rows are added or replaced.
	function labelCells( table ) {
		const headings = table.tHead ? Array.from( table.tHead.rows[ 0 ].cells, ( th ) => th.textContent ) : [];
		Array.from( table.tBodies[ 0 ].rows ).forEach( ( tr ) =>
			Array.from( tr.cells ).forEach( ( td, i ) => {
				td.dataset.colname = headings[ i ] || '';
			} )
		);
	}

	window.perfcronTable = { format, el, timeCell, hookName, list, labelCells, appendDiagnosticsLink };
} )();
