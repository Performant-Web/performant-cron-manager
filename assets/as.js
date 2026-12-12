/**
 * Action Scheduler tab (SPEC §8 F5): the count of actions in each status and the past-due count,
 * from GET /as/summary, with loading and error states. All zeros is a normal state.
 * Plain JS on purpose (AGENTS.md): no build step. Text comes translated from
 * ActionSchedulerScreen::screen_data(); el() and format() come from table.js.
 */
( function () {
	'use strict';

	const data = window.perfcronAs;
	const helpers = window.perfcronTable;
	const table = document.getElementById( 'perfcron-as' );
	const state = document.getElementById( 'perfcron-as-state' );
	if ( ! data || ! helpers || ! table || ! state ) {
		return;
	}
	const { el, format } = helpers;
	const text = data.text;
	const body = table.querySelector( 'tbody' );

	function number( value ) {
		return Number( value ).toLocaleString( document.documentElement.lang || undefined );
	}

	function row( key, label, count, help ) {
		const tr = el( 'tr' );
		tr.dataset.status = key;
		const name = el( 'th', el( 'span', label, 'perfcron-status perfcron-status-' + key ) );
		name.scope = 'row';
		if ( help ) {
			name.append( el( 'br' ), el( 'span', help, 'perfcron-muted' ) );
		}
		tr.append( name, el( 'td', number( count ), 'perfcron-number' ) );
		return tr;
	}

	function showError( message ) {
		body.replaceChildren();
		state.className = 'perfcron-state notice notice-error inline';
		const retry = el( 'button', text.retry, 'button-link' );
		retry.type = 'button';
		retry.addEventListener( 'click', load );
		state.replaceChildren( message, ' ', retry );
	}

	function show( result ) {
		if ( ! result || result.available !== true || ! result.counts ) {
			showError( text.unavailable );
			return;
		}
		const rows = Object.keys( data.statuses ).map( ( key ) =>
			row( key, data.statuses[ key ], result.counts[ key ] || 0 )
		);
		const minutes = Math.round( Number( result.past_due_after ) / 60 );
		rows.push( row( 'past-due', text.pastDue, result.past_due || 0, format( text.pastDueHelp, minutes ) ) );
		body.replaceChildren( ...rows );
		state.className = 'perfcron-state screen-reader-text';
		state.textContent = text.loaded;
	}

	function load() {
		table.setAttribute( 'aria-busy', 'true' );
		state.className = 'perfcron-state';
		state.textContent = text.loading;
		window.wp
			.apiFetch( { path: data.path } )
			.then( show )
			.catch( ( error ) => showError( format( text.error, ( error && error.message ) || error ) ) )
			.finally( () => table.removeAttribute( 'aria-busy' ) );
	}

	load();
} )();
