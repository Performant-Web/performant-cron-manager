/**
 * Log tab (SPEC §8 F6): fills the table from GET /log, newest first. Paging and the loading,
 * empty and error states come from table.js; a missing table is an error, never an empty log,
 * with a Repair button that recreates the table (POST /log/repair).
 * Plain JS on purpose (AGENTS.md): no build step. Text comes translated from LogScreen::screen_data();
 * durations and sizes come formatted for the site's locale from the route.
 */
( function () {
	'use strict';

	const data = window.perfcronLog;
	const helpers = window.perfcronTable;
	const form = document.getElementById( 'perfcron-log-filters' );
	const table = document.getElementById( 'perfcron-log' );
	const state = document.getElementById( 'perfcron-log-state' );
	const pager = document.getElementById( 'perfcron-log-pager' );
	if ( ! data || ! helpers || ! form || ! table || ! state || ! pager ) {
		return;
	}
	const { el, timeCell, hookName } = helpers;
	const text = data.text;

	// The first line of an error shows; a stack trace or any further lines sit under Details (#229).
	function errorCell( error ) {
		if ( ! error ) {
			return el( 'td', text.noError, 'perfcron-muted' );
		}
		const [ first, ...rest ] = String( error ).split( '\n' );
		const cell = el( 'td', null, 'perfcron-error' );
		cell.append( el( 'span', first, 'perfcron-error-first' ) );
		if ( rest.length > 0 ) {
			const details = el( 'details' );
			details.append( el( 'summary', text.details ), el( 'pre', rest.join( '\n' ) ) );
			cell.append( details );
		}
		return cell;
	}

	// The sentence sits under a disclosure, the row's detail; a row from before v0.2 has none (F14).
	function activityCell( activity ) {
		if ( ! activity ) {
			const cell = el( 'td', '\u2014', 'perfcron-muted' );
			cell.setAttribute( 'aria-label', text.notRecorded );
			return cell;
		}
		const cell = el( 'td' );
		const details = el( 'details' );
		details.append( el( 'summary', text.activity ), el( 'p', activity ) );
		cell.append( details );
		return cell;
	}

	function row( run ) {
		const tr = el( 'tr' );
		tr.dataset.id = run.id;
		tr.dataset.status = run.status;
		tr.append(
			timeCell( run.started_at, run.started_at_relative, run.started_at_local ),
			el( 'td', hookName( run.hook ), 'perfcron-hook' ),
			run.owner_label ? el( 'td', run.owner_label ) : el( 'td', text.notRecorded, 'perfcron-muted' ),
			run.context_label ? el( 'td', run.context_label ) : el( 'td', text.notRecorded, 'perfcron-muted' ),
			el( 'td', run.duration, 'perfcron-number' ),
			el( 'td', run.peak_mem, 'perfcron-number' ),
			el( 'td', el( 'span', data.statuses[ run.status ] || run.status, 'perfcron-status perfcron-status-' + run.status ) ),
			errorCell( run.error ),
			activityCell( run.activity )
		);
		return tr;
	}

	// Export CSV downloads what the filters show (SPEC §8 F11). A plain link, so without
	// JavaScript it still exports the whole log.
	const exportLink = document.getElementById( 'perfcron-log-export' );
	function syncExport() {
		if ( ! exportLink ) {
			return;
		}
		const url = new URL( exportLink.href );
		[ 'hook', 'status' ].forEach( ( key ) => {
			const value = form.elements[ key ] ? form.elements[ key ].value : '';
			if ( value ) {
				url.searchParams.set( key, value );
			} else {
				url.searchParams.delete( key );
			}
		} );
		exportLink.href = url.toString();
	}
	form.addEventListener( 'change', syncExport );
	syncExport();

	helpers.list( {
		data,
		form,
		table,
		state,
		pager,
		row,
		items: 'runs',
		filterKeys: [ 'hook', 'status' ],
		failure: ( result ) => ( result.available === false ? text.unavailable : '' ),
		fix: {
			label: text.repair,
			working: text.repairing,
			failed: text.repairFailed,
			run: () => window.wp.apiFetch( { path: data.repairPath, method: 'POST' } ),
		},
	} );
} )();
