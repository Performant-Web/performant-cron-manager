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
	const { el, format, labelCells } = helpers;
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
		helpers.appendDiagnosticsLink( state, data );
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
		labelCells( table );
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

/**
 * The past-due and failed lists (SPEC §8 F5) from GET /as/actions: group and hook filters,
 * paging, and the loading, empty and error states come from table.js's list().
 */
( function () {
	'use strict';

	const data = window.perfcronAs;
	const helpers = window.perfcronTable;
	if ( ! data || ! helpers || ! data.lists ) {
		return;
	}
	const { el, timeCell } = helpers;

	function wire( list ) {
		const id = 'perfcron-as-' + list;
		const form = document.getElementById( id + '-filters' );
		const table = document.getElementById( id );
		const state = document.getElementById( id + '-state' );
		const pager = document.getElementById( id + '-pager' );
		if ( ! form || ! table || ! state || ! pager ) {
			return;
		}
		const listData = data.lists[ list ];
		const text = listData.text;

		function row( action ) {
			const tr = el( 'tr' );
			tr.dataset.id = action.id;
			const args = action.args && Object.keys( action.args ).length ? JSON.stringify( action.args ) : '';
			tr.append(
				action.scheduled === null
					? el( 'td', text.notScheduled, 'perfcron-muted' )
					: timeCell( action.scheduled, action.scheduled_relative, action.scheduled_local ),
				el( 'td', el( 'code', action.hook ) ),
				action.group ? el( 'td', action.group ) : el( 'td', text.none, 'perfcron-muted' ),
				args ? el( 'td', el( 'code', args ) ) : el( 'td', text.none, 'perfcron-muted' )
			);
			if ( list === 'failed' ) {
				tr.append( action.last_log ? el( 'td', action.last_log, 'perfcron-error' ) : el( 'td', text.none, 'perfcron-muted' ) );
			}
			return tr;
		}

		helpers.list( {
			data: listData,
			form,
			table,
			state,
			pager,
			row,
			items: 'rows',
			filterKeys: [ 'group', 'hook' ],
			failure: ( result ) => ( result.available === false ? text.unavailable : '' ),
		} );
	}

	Object.keys( data.lists ).forEach( wire );

	// #234: the Overview's counts link here with `&status=past-due` or `&status=failed`: go to that list.
	const wanted = new URLSearchParams( window.location.search ).get( 'status' );
	const heading = wanted && data.lists[ wanted ] && document.getElementById( 'perfcron-as-' + wanted + '-title' );
	if ( heading ) {
		heading.tabIndex = -1;
		heading.scrollIntoView();
		heading.focus( { preventScroll: true } );
	}
} )();
