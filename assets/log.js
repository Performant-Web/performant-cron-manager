/**
 * Log screen (SPEC §8 F6): fills the run-log table from GET /log, with loading, empty and error states.
 * Plain JS on purpose (AGENTS.md): no build step. Built like events.js; text comes translated from
 * LogScreen::screen_data().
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
	const locale = document.documentElement.lang || undefined;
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

	function number( value, digits ) {
		return Number( value ).toLocaleString( locale, { maximumFractionDigits: digits } );
	}

	function filters() {
		const params = new URLSearchParams();
		new FormData( form ).forEach( ( value, key ) => {
			if ( String( value ) !== '' ) {
				params.set( key, String( value ) );
			}
		} );
		return params;
	}

	function started( run ) {
		const cell = el( 'td' );
		const time = el( 'time', run.started_relative );
		time.dateTime = new Date( run.started_at * 1000 ).toISOString();
		cell.append( time, el( 'br' ), el( 'span', run.started_local, 'perfcron-muted' ) );
		return cell;
	}

	// Under a second in milliseconds, then seconds with one decimal.
	function duration( ms ) {
		return ms < 1000 ? format( text.ms, number( ms, 0 ) ) : format( text.seconds, number( ms / 1000, 1 ) );
	}

	function row( run ) {
		const tr = el( 'tr' );
		tr.dataset.id = run.id;
		tr.dataset.status = run.status;
		tr.append(
			started( run ),
			el( 'td', el( 'code', run.hook ) ),
			el( 'td', data.owners[ run.owner ] || run.owner ),
			el( 'td', duration( run.duration_ms ) ),
			el( 'td', format( text.mb, number( run.peak_mem_kb / 1024, 1 ) ) ),
			el( 'td', el( 'span', data.statuses[ run.status ] || run.status, 'perfcron-status perfcron-status-' + run.status ) ),
			run.error ? el( 'td', run.error, 'perfcron-error' ) : el( 'td', text.noError, 'perfcron-muted' )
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
		const rows = result.rows || [];
		body.replaceChildren( ...rows.map( row ) );
		state.className = 'perfcron-state';
		if ( rows.length === 0 ) {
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
