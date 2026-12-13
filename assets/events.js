/**
 * Events tab (SPEC §8 F2): fills the table from GET /events. Paging and the loading, empty and
 * error states come from table.js. Each row's Run now button (F3) calls POST /events/run and shows
 * the result in the row; it never reloads the table, since Run now leaves the schedule alone.
 * Plain JS on purpose (AGENTS.md): no build step. Text comes translated from AdminScreens::screen_data().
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
			el( 'td', el( 'span', data.statuses[ event.status ] || event.status, 'perfcron-status perfcron-status-' + event.status ) ),
			actions( event )
		);
		return tr;
	}

	// Orphaned events get no button: nothing handles them, so running would do nothing.
	function actions( event ) {
		const cell = el( 'td', null, 'perfcron-actions' );
		if ( event.status === 'orphaned' ) {
			return cell;
		}
		const button = el( 'button', text.runNow, 'button button-small' );
		button.type = 'button';
		const result = el( 'span', null, 'perfcron-run-result' );
		result.setAttribute( 'role', 'status' );
		result.setAttribute( 'aria-live', 'polite' );
		button.addEventListener( 'click', () => runNow( event, button, result, false ) );
		cell.append( button, result );
		return cell;
	}

	function runNow( event, button, result, confirmed ) {
		button.disabled = true;
		button.textContent = text.running;
		result.className = 'perfcron-run-result';
		result.replaceChildren();
		const args = Array.isArray( event.args ) ? event.args : Object.values( event.args || {} );
		return window.wp
			.apiFetch( { path: data.runPath, method: 'POST', data: { hook: event.hook, args, confirmed } } )
			.then( ( answer ) => showResult( result, answer ) )
			.catch( ( error ) => {
				if ( error && error.code === 'perfcron_confirm_required' && ! confirmed ) {
					return confirmCore( button ).then( ( yes ) => yes && runNow( event, button, result, true ) );
				}
				showFailure( result, format( text.runError, ( error && error.message ) || error ) );
			} )
			.finally( () => {
				const hadFocus = document.activeElement === document.body;
				button.disabled = false;
				button.textContent = text.runNow;
				// Disabling dropped keyboard focus; give it back.
				if ( hadFocus ) {
					button.focus();
				}
			} );
	}

	function showResult( result, answer ) {
		if ( answer.status === 'ok' ) {
			const seconds = ( answer.duration_ms / 1000 ).toLocaleString( document.documentElement.lang || undefined, { maximumFractionDigits: 3 } );
			result.append( format( text.ranIn, seconds ) );
			if ( answer.context === 'run_now_inline' ) {
				result.append( ' ', withDiagnosisLink( answer.message ) );
			}
		} else if ( answer.status === 'unknown' ) {
			result.append( answer.message );
		} else {
			showFailure( result, format( text.failed, answer.error || answer.message ) );
			return;
		}
		window.wp.a11y.speak( result.textContent, 'polite' );
	}

	function showFailure( result, message ) {
		result.classList.add( 'perfcron-run-failed' );
		result.replaceChildren( message );
		window.wp.a11y.speak( message, 'polite' );
	}

	// The fallback message names the Diagnosis tab; link the word once that tab exists (#7).
	function withDiagnosisLink( message ) {
		const at = message.indexOf( text.diagnosis );
		const span = el( 'span' );
		if ( ! data.diagnosisUrl || at < 0 ) {
			span.append( message );
			return span;
		}
		const link = el( 'a', text.diagnosis );
		link.href = data.diagnosisUrl;
		span.append( message.slice( 0, at ), link, message.slice( at + text.diagnosis.length ) );
		return span;
	}

	let dialog = null;

	// One modal <dialog> for every row: focus starts on Cancel, Escape closes it, and focus goes
	// back to the row's button. Resolves true for "Run now".
	function confirmCore( button ) {
		if ( ! dialog ) {
			dialog = el( 'dialog', null, 'perfcron-confirm' );
			const question = el( 'p', text.confirm );
			question.id = 'perfcron-confirm-text';
			dialog.setAttribute( 'aria-labelledby', question.id );
			const choices = el( 'form', null, 'perfcron-confirm-choices' );
			choices.method = 'dialog';
			const run = el( 'button', text.runNow, 'button button-primary' );
			run.value = 'run';
			const cancel = el( 'button', text.cancel, 'button' );
			cancel.value = 'cancel';
			cancel.autofocus = true;
			choices.append( run, ' ', cancel );
			dialog.append( question, choices );
			table.closest( '.perfcron' ).append( dialog );
		}
		dialog.returnValue = '';
		return new Promise( ( resolve ) => {
			dialog.addEventListener(
				'close',
				() => {
					button.disabled = false;
					button.focus();
					resolve( dialog.returnValue === 'run' );
				},
				{ once: true }
			);
			dialog.showModal();
		} );
	}

	helpers.list( { data, form, table, state, pager, row, items: 'events', filterKeys: [ 'owner', 'status', 'search' ] } );
} )();
