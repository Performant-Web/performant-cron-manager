/**
 * Log screen (SPEC §8 F6): fills the table from GET /log, with loading, empty, unavailable and error states.
 * Plain JS on purpose (AGENTS.md): no build step. Text comes translated from LogScreen::screen_data().
 * Does nothing on the Events tab, which has none of these elements.
 */
( function () {
	'use strict';

	const data = window.perfcronLog;
	const form = document.getElementById( 'perfcron-log-filters' );
	const table = document.getElementById( 'perfcron-log' );
	const state = document.getElementById( 'perfcron-log-state' );
	const pager = document.getElementById( 'perfcron-log-pager' );
	if ( ! data || ! form || ! table || ! state || ! pager ) {
		return;
	}
	const body = table.querySelector( 'tbody' );
	const text = data.text;
	let page = 1;
	let latest = 0;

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

	function filters() {
		const params = new URLSearchParams();
		new FormData( form ).forEach( ( value, key ) => {
			if ( String( value ).trim() !== '' ) {
				params.set( key, String( value ).trim() );
			}
		} );
		return params;
	}

	function timeCell( run ) {
		const time = el( 'time', run.started_local );
		time.dateTime = run.started_at;
		return el( 'td', time );
	}

	function errorCell( run ) {
		if ( ! run.error ) {
			return el( 'td', text.noError, 'perfcron-muted' );
		}
		return el( 'td', el( 'span', run.error, 'perfcron-error' ) );
	}

	function row( run ) {
		const tr = el( 'tr' );
		tr.dataset.status = run.status;
		tr.append(
			timeCell( run ),
			el( 'td', el( 'code', run.hook ) ),
			run.owner ? el( 'td', run.owner ) : el( 'td', text.noOwner, 'perfcron-muted' ),
			el( 'td', run.duration ),
			el( 'td', run.peak_memory ),
			el( 'td', el( 'span', data.statuses[ run.status ] || run.status, 'perfcron-status perfcron-status-' + run.status ) ),
			errorCell( run )
		);
		return tr;
	}

	function showPager( result ) {
		pager.replaceChildren();
		const pages = Number( result.pages || 1 );
		pager.hidden = pages <= 1;
		if ( pages <= 1 ) {
			return;
		}
		const previous = el( 'button', text.previous, 'button' );
		previous.type = 'button';
		previous.disabled = page <= 1;
		previous.addEventListener( 'click', () => load( page - 1 ) );
		const next = el( 'button', text.next, 'button' );
		next.type = 'button';
		next.disabled = page >= pages;
		next.addEventListener( 'click', () => load( page + 1 ) );
		pager.append( previous, el( 'span', format( text.pageOf, page, pages ) ), next );
	}

	function showError( error ) {
		body.replaceChildren();
		pager.hidden = true;
		state.className = 'perfcron-state notice notice-error inline';
		const retry = el( 'button', text.retry, 'button-link' );
		retry.type = 'button';
		retry.addEventListener( 'click', () => load( page ) );
		state.replaceChildren( format( text.error, ( error && error.message ) || error ), ' ', retry );
	}

	function show( result, params ) {
		state.className = 'perfcron-state';
		if ( result.available === false ) {
			body.replaceChildren();
			pager.hidden = true;
			state.className = 'perfcron-state notice notice-warning inline';
			state.textContent = text.unavailable;
			return;
		}
		const runs = result.runs || [];
		body.replaceChildren( ...runs.map( row ) );
		if ( runs.length === 0 ) {
			const filtered = [ 'hook', 'status' ].some( ( key ) => params.has( key ) );
			state.textContent = filtered ? text.noMatch : text.empty;
		} else {
			state.textContent = Number( result.total ) === 1 ? text.oneRun : format( text.count, result.total );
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
			.catch( ( error ) => request === latest && showError( error ) )
			.finally( () => request === latest && table.removeAttribute( 'aria-busy' ) );
	}

	form.addEventListener( 'submit', ( event ) => {
		event.preventDefault();
		load( 1 );
	} );
	form.querySelectorAll( 'select' ).forEach( ( select ) => select.addEventListener( 'change', () => load( 1 ) ) );
	load( 1 );
} )();
