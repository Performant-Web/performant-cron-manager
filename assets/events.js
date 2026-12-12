/**
 * Events tab (SPEC §8 F2): fills the table from GET /events. Paging and the loading, empty and
 * error states come from table.js. Plain JS on purpose (AGENTS.md): no build step.
 * Text comes translated from AdminScreens::screen_data().
 */
( function () {
	'use strict';

	const data = window.perfcronEvents;
	const helpers = window.perfcronTable;
	const form = document.getElementById( 'perfcron-filters' );
	const table = document.getElementById( 'perfcron-events' );
	const state = document.getElementById( 'perfcron-events-state' );
	const pager = document.getElementById( 'perfcron-pager' );
	if ( ! data || ! helpers || ! form || ! table || ! state || ! pager ) {
		return;
	}
	const { format, el, timeCell } = helpers;
	const text = data.text;

	function recurrence( event ) {
		if ( ! event.schedule ) {
			return text.once;
		}
		if ( data.schedules[ event.schedule ] ) {
			return data.schedules[ event.schedule ];
		}
		// A schedule whose plugin is gone: WordPress still stores the interval.
		return event.interval ? format( text.every, event.interval ) : event.schedule;
	}

	function args( event ) {
		const list = Array.isArray( event.args ) ? event.args : Object.values( event.args || {} );
		if ( list.length === 0 ) {
			return el( 'td', text.noArgs, 'perfcron-muted' );
		}
		const details = el( 'details' );
		details.append(
			el( 'summary', list.length === 1 ? text.oneArg : format( text.args, list.length ) ),
			el( 'pre', JSON.stringify( event.args, null, 2 ) )
		);
		return el( 'td', details );
	}

	function row( event ) {
		const tr = el( 'tr' );
		tr.dataset.key = event.key;
		tr.dataset.status = event.status;
		tr.append(
			el( 'td', el( 'code', event.hook ) ),
			el( 'td', event.owner && event.owner.label ),
			el( 'td', recurrence( event ) ),
			timeCell( event.next_run, event.next_run_relative, event.next_run_local ),
			args( event ),
			el( 'td', el( 'span', data.statuses[ event.status ] || event.status, 'perfcron-status perfcron-status-' + event.status ) )
		);
		return tr;
	}

	helpers.list( { data, form, table, state, pager, row, items: 'events', filterKeys: [ 'owner', 'status', 'search' ] } );
} )();
