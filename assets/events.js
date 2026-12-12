/**
 * Events tab (SPEC §8 F2): fills the table from GET /events. Paging and the loading, empty and
 * error states come from table.js. Each row's Run now button posts to POST /events/run (F3). Plain JS on purpose (AGENTS.md): no build step.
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
	const result = document.getElementById( 'perfcron-run-result' );
	if ( ! data || ! helpers || ! form || ! table || ! state || ! pager || ! result ) {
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

	// Cron passes arguments by position, so an object's values in order are the same arguments.
	function argList( event ) {
		return Array.isArray( event.args ) ? event.args : Object.values( event.args || {} );
	}

	function args( event ) {
		const list = argList( event );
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

	function notice( kind, message ) {
		result.className = 'perfcron-run-result notice inline notice-' + kind;
		result.replaceChildren( el( 'p', message ) );
	}

	function showRun( hook, run ) {
		if ( run.status === 'failed' ) {
			notice( 'error', format( text.failed, hook, run.error || run.message ) );
		} else if ( run.status === 'ok' && run.context !== 'run_now_inline' ) {
			notice( 'success', format( text.ran, hook, run.message ) );
		} else {
			// Ran inline (the site can't call itself) or the background request didn't answer.
			notice( 'warning', format( text.ran, hook, run.message ) );
		}
	}

	function post( event, confirmed ) {
		const body = { hook: event.hook, args: argList( event ) };
		if ( confirmed ) {
			body.confirmed = true;
		}
		return window.wp.apiFetch( { path: data.runPath, method: 'POST', data: body } );
	}

	// Core's own events ask first: the route answers 409 perfcron_confirm_required until confirmed.
	async function runNow( event, button ) {
		button.disabled = true;
		button.textContent = text.running;
		result.className = 'perfcron-run-result';
		result.replaceChildren();
		try {
			showRun( event.hook, await post( event, false ) );
		} catch ( error ) {
			if ( error && error.code === 'perfcron_confirm_required' ) {
				if ( window.confirm( error.message ) ) {
					try {
						showRun( event.hook, await post( event, true ) );
					} catch ( again ) {
						notice( 'error', format( text.runError, event.hook, ( again && again.message ) || again ) );
					}
				} else {
					notice( 'info', format( text.notRun, event.hook ) );
				}
			} else {
				notice( 'error', format( text.runError, event.hook, ( error && error.message ) || error ) );
			}
		} finally {
			button.disabled = false;
			button.textContent = text.runNow;
		}
	}

	function actions( event ) {
		const button = el( 'button', text.runNow, 'button button-small' );
		button.type = 'button';
		button.setAttribute( 'aria-label', format( text.runLabel, event.hook ) );
		button.addEventListener( 'click', () => runNow( event, button ) );
		return el( 'td', button );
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
			el( 'td', el( 'span', data.statuses[ event.status ] || event.status, 'perfcron-status perfcron-status-' + event.status ) ),
			actions( event )
		);
		return tr;
	}

	helpers.list( { data, form, table, state, pager, row, items: 'events', filterKeys: [ 'owner', 'status', 'search' ] } );
} )();
