/**
 * Events tab (SPEC §8 F2): fills the table from GET /events. Paging and the loading, empty and
 * error states come from table.js. Each row's Run now button (F3) calls POST /events/run and shows
 * the result in the row; it never reloads the table, since Run now leaves the schedule alone.
 * An orphaned row's Remove button confirms, calls POST /events/delete, then reloads the table.
 * A repeating event's Pause / Resume button calls POST /events/pause and updates its row in place:
 * pausing never moves the schedule, so nothing else in the row changes.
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
			el( 'td', badge( event.status ) ),
			actions( event )
		);
		return tr;
	}

	function badge( status ) {
		return el( 'span', data.statuses[ status ] || status, 'perfcron-status perfcron-status-' + status );
	}

	// Orphaned events get Remove instead of Run now: nothing handles them, so running would do nothing.
	// Only repeating events can be paused: WordPress drops a single event before it runs (#51).
	function actions( event ) {
		const cell = el( 'td', null, 'perfcron-actions' );
		const orphaned = event.status === 'orphaned';
		const button = el( 'button', orphaned ? text.remove : text.runNow, 'button button-small' );
		button.type = 'button';
		const result = el( 'span', null, 'perfcron-run-result' );
		result.setAttribute( 'role', 'status' );
		result.setAttribute( 'aria-live', 'polite' );
		button.addEventListener( 'click', () => ( orphaned ? askRemove( event, button, result ) : runNow( event, button, result, false ) ) );
		cell.append( button );
		if ( ! orphaned && ( event.schedule || event.status === 'paused' ) ) {
			const paused = event.status === 'paused';
			const toggle = el( 'button', paused ? text.resume : text.pause, 'button button-small perfcron-pause' );
			toggle.type = 'button';
			toggle.addEventListener( 'click', () => setPaused( event, toggle, result, ! paused, false ) );
			cell.append( ' ', toggle );
		}
		cell.append( result );
		return cell;
	}

	// The route answers with the new state only, so the row works out its unpaused status the way
	// GET /events does: orphaned, then overdue past the grace period, else scheduled.
	function unpausedStatus( event ) {
		if ( event.owner && event.owner.type === 'orphaned' ) {
			return 'orphaned';
		}
		return event.next_run < Date.now() / 1000 - data.overdueGrace ? 'overdue' : 'scheduled';
	}

	function setPaused( event, toggle, result, paused, confirmed ) {
		const hadFocus = document.activeElement === toggle;
		toggle.disabled = true;
		result.className = 'perfcron-run-result';
		result.replaceChildren();
		return window.wp
			.apiFetch( { path: data.pausePath, method: 'POST', data: { key: event.key, paused, confirmed } } )
			.then( () => {
				const updated = Object.assign( {}, event, { status: paused ? 'paused' : unpausedStatus( event ) } );
				const tr = toggle.closest( 'tr' );
				tr.dataset.status = updated.status;
				tr.querySelector( '.perfcron-status' ).replaceWith( badge( updated.status ) );
				// A new cell, so the buttons' handlers see the new status (a resumed orphan gets Remove).
				const cell = actions( updated );
				toggle.closest( 'td' ).replaceWith( cell );
				const message = format( paused ? text.paused : text.resumed, event.hook );
				cell.querySelector( '.perfcron-run-result' ).append( message );
				window.wp.a11y.speak( message, 'polite' );
				if ( hadFocus || document.activeElement === document.body ) {
					( cell.querySelector( '.perfcron-pause' ) || cell.querySelector( 'button' ) ).focus();
				}
			} )
			.catch( ( error ) => {
				toggle.disabled = false;
				if ( error && error.code === 'perfcron_confirm_required' && ! confirmed ) {
					return ask( toggle, error.message, [], toggle.textContent ).then( ( yes ) => yes && setPaused( event, toggle, result, paused, true ) );
				}
				if ( hadFocus ) {
					toggle.focus();
				}
				showFailure( result, format( paused ? text.pauseError : text.resumeError, ( error && error.message ) || error ) );
			} );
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
					return ask( button, text.confirm, [], text.runNow ).then( ( yes ) => yes && runNow( event, button, result, true ) );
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

	// F2 criterion 2: list exactly what goes (hook, the stored args, next run, recurrence) and why
	// the event shows as orphaned, then delete it through EventActions, which logs it.
	function askRemove( event, button, result ) {
		result.className = 'perfcron-run-result';
		result.replaceChildren();
		const details = el( 'dl', null, 'perfcron-remove-details' );
		const args = el( 'pre', JSON.stringify( event.args, null, 2 ) );
		details.append(
			el( 'dt', text.hook ), el( 'dd', el( 'code', event.hook ) ),
			el( 'dt', text.arguments ), el( 'dd', args ),
			el( 'dt', text.nextRun ), el( 'dd', event.next_run_local ),
			el( 'dt', text.recurrence ), el( 'dd', recurrence( event ) )
		);
		const body = [ el( 'p', text.removeWhy ), el( 'p', text.removeLists ), details ];
		if ( event.schedule ) {
			body.push( el( 'p', text.everyRun ) );
		}
		return ask( button, text.removeTitle, body, text.removeConfirm ).then( ( yes ) => yes && remove( event, button, result ) );
	}

	function remove( event, button, result ) {
		button.disabled = true;
		button.textContent = text.removing;
		return window.wp
			.apiFetch( { path: data.deletePath, method: 'POST', data: { key: event.key } } )
			.then( () => {
				showNotice( format( text.removed, event.hook ) );
				list.reload();
			} )
			.catch( ( error ) => {
				button.disabled = false;
				button.textContent = text.remove;
				button.focus();
				showFailure( result, format( text.removeError, ( error && error.message ) || error ) );
			} );
	}

	// The removed row is gone, so the message and keyboard focus go to a notice above the table.
	function showNotice( message ) {
		let notice = document.getElementById( 'perfcron-events-notice' );
		if ( ! notice ) {
			notice = el( 'p', null, 'notice notice-success inline perfcron-notice' );
			notice.id = 'perfcron-events-notice';
			notice.tabIndex = -1;
			notice.setAttribute( 'role', 'status' );
			state.before( notice );
		}
		notice.textContent = message;
		notice.focus();
	}

	// A modal <dialog>, made fresh each time: focus starts on Cancel, Escape closes it, and focus
	// goes back to the row's button. Resolves true for the OK button.
	function ask( button, title, body, okLabel ) {
		const dialog = el( 'dialog', null, 'perfcron-confirm' );
		const heading = el( 'p', title, 'perfcron-confirm-title' );
		heading.id = 'perfcron-confirm-text';
		dialog.setAttribute( 'aria-labelledby', heading.id );
		const choices = el( 'form', null, 'perfcron-confirm-choices' );
		choices.method = 'dialog';
		const ok = el( 'button', okLabel, 'button button-primary' );
		ok.value = 'ok';
		const cancel = el( 'button', text.cancel, 'button' );
		cancel.value = 'cancel';
		cancel.autofocus = true;
		choices.append( ok, ' ', cancel );
		dialog.append( heading, ...body, choices );
		table.closest( '.perfcron' ).append( dialog );
		return new Promise( ( resolve ) => {
			dialog.addEventListener(
				'close',
				() => {
					const yes = dialog.returnValue === 'ok';
					dialog.remove();
					button.disabled = false;
					button.focus();
					resolve( yes );
				},
				{ once: true }
			);
			dialog.showModal();
		} );
	}

	const list = helpers.list( { data, form, table, state, pager, row, items: 'events', filterKeys: [ 'owner', 'status', 'search' ] } );
} )();
