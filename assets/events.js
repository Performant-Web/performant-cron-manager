/**
 * Events tab (SPEC §8 F2): fills the table from GET /events. Paging and the loading, empty and
 * error states come from table.js. Each row's Run now button (F3) calls POST /events/run and shows
 * the result in the row; it never reloads the table, since Run now leaves the schedule alone.
 * An orphaned row's Remove button confirms, calls POST /events/delete, then reloads the table.
 * Every other row has Delete (#176): the same dialog and route, then only its row leaves the table.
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

	// #226: a core hook a plugin also hooks is core's; the others show on a muted second line.
	function ownerCell( owner ) {
		const cell = el( 'td', owner.label );
		if ( owner.also && owner.also.length ) {
			cell.append( el( 'br' ), el( 'span', format( text.also, owner.also.join( ', ' ) ), 'perfcron-muted' ) );
		}
		return cell;
	}

	function row( event ) {
		const tr = el( 'tr' );
		tr.dataset.key = event.key;
		tr.dataset.status = event.status;
		tr.append(
			el( 'td', el( 'code', event.hook ) ),
			ownerCell( event.owner || {} ),
			el( 'td', recurrence( event ) ),
			timeCell( event.next_run, event.next_run_relative, event.next_run_local ),
			args( event ),
			el( 'td', badge( event.status ) ),
			lastRun( event.last_run ),
			actions( event )
		);
		return tr;
	}

	// #234: the hook's latest logged run, in words and an icon, never colour alone.
	function lastRun( run ) {
		if ( ! run ) {
			const none = el( 'td', '—', 'perfcron-muted' );
			none.append( el( 'span', text.lastRunNone, 'screen-reader-text' ) );
			return none;
		}
		const cell = el( 'td' );
		cell.dataset.lastRun = run.status;
		if ( run.status === 'failed' ) {
			const icon = el( 'span', null, 'dashicons dashicons-warning' );
			icon.setAttribute( 'aria-hidden', 'true' );
			cell.append( icon, ' ', el( 'strong', text.lastRunFailed ) );
			if ( run.error_first_line ) {
				cell.append( el( 'br' ), el( 'span', run.error_first_line, 'perfcron-error' ) );
			}
			return cell;
		}
		const labels = { ok: text.lastRunOk, skipped: text.lastRunSkipped, no_handler: text.lastNoHandler };
		cell.append( labels[ run.status ] || run.status );
		return cell;
	}

	function badge( status ) {
		return el( 'span', data.statuses[ status ] || status, 'perfcron-status perfcron-status-' + status );
	}

	// Orphaned events get Remove instead of Run now: nothing handles them, so running would do nothing.
	// Only repeating events can be paused: WordPress drops a single event before it runs (#51).
	// Delete comes last on every row Remove isn't on.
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
		if ( ! orphaned ) {
			const remover = el( 'button', text.delete, 'button button-small perfcron-delete' );
			remover.type = 'button';
			remover.addEventListener( 'click', () => askDelete( event, remover, result ) );
			cell.append( ' ', remover );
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
		} else if ( answer.status === 'unknown' || answer.status === 'no_handler' ) {
			// No handler is not a failure (#232): its error says nothing handles the event.
			result.append( answer.error || answer.message );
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
		const body = [ el( 'p', text.removeWhy ), el( 'p', text.removeLists ), details( event ) ];
		if ( event.schedule ) {
			body.push( el( 'p', text.everyRun ) );
		}
		return ask( button, text.removeTitle, body, text.removeConfirm ).then( ( yes ) => yes && remove( event, button, result ) );
	}

	// Exactly what goes, as Remove and Delete both list it: hook, stored args, next run, recurrence.
	function details( event ) {
		const dl = el( 'dl', null, 'perfcron-remove-details' );
		dl.append(
			el( 'dt', text.hook ), el( 'dd', el( 'code', event.hook ) ),
			el( 'dt', text.arguments ), el( 'dd', el( 'pre', JSON.stringify( event.args, null, 2 ) ) ),
			el( 'dt', text.nextRun ), el( 'dd', event.next_run_local ),
			el( 'dt', text.recurrence ), el( 'dd', recurrence( event ) )
		);
		return dl;
	}

	// #176: Delete for a handled event. Its owner may put it back, so the dialog says who; core's
	// events need the route's confirmation, which this dialog is.
	function askDelete( event, button, result ) {
		result.className = 'perfcron-run-result';
		result.replaceChildren();
		const owner = event.owner || {};
		const core = owner.type === 'core';
		const body = [ el( 'p', text.deleteLists ), details( event ) ];
		if ( event.schedule ) {
			body.push( el( 'p', text.everyRun ) );
		}
		if ( core ) {
			body.push( el( 'p', text.coreOwned ) );
		} else if ( [ 'plugin', 'theme', 'mu-plugin' ].includes( owner.type ) ) {
			body.push( el( 'p', format( text.mayReschedule, owner.label ) ) );
		}
		return ask( button, text.deleteTitle, body, text.deleteConfirm ).then( ( yes ) => yes && destroy( event, button, result, core ) );
	}

	function destroy( event, button, result, confirmed ) {
		button.disabled = true;
		return window.wp
			.apiFetch( { path: data.deletePath, method: 'POST', data: { key: event.key, confirmed } } )
			.then( () => dropRow( button.closest( 'tr' ), format( text.deleted, event.hook ) ) )
			.catch( ( error ) => {
				button.disabled = false;
				button.focus();
				// The sentence ends with its own full stop; the server's message may have one too.
				const message = String( ( error && error.message ) || error ).replace( /\.$/, '' );
				showFailure( result, format( text.deleteError, message ) );
			} );
	}

	// Only this row goes; the rest of the page stays as it is. Focus moves to the next row's first
	// button, or to the table's caption when there is no next row (#176).
	function dropRow( tr, message ) {
		const next = tr.nextElementSibling;
		tr.remove();
		showNotice( message, false );
		( next ? next.querySelector( 'button' ) : table.caption ).focus();
	}

	function remove( event, button, result ) {
		button.disabled = true;
		button.textContent = text.removing;
		return window.wp
			.apiFetch( { path: data.deletePath, method: 'POST', data: { key: event.key } } )
			.then( () => {
				showNotice( format( text.removed, event.hook ), true );
				list.reload();
			} )
			.catch( ( error ) => {
				button.disabled = false;
				button.textContent = text.remove;
				button.focus();
				showFailure( result, format( text.removeError, ( error && error.message ) || error ) );
			} );
	}

	// The removed row is gone, so the message goes to a notice above the table. Remove sends focus
	// there too; Delete keeps it in the table, so the notice is announced instead.
	function showNotice( message, focus ) {
		let notice = document.getElementById( 'perfcron-events-notice' );
		if ( ! notice ) {
			notice = el( 'p', null, 'notice notice-success inline perfcron-notice' );
			notice.id = 'perfcron-events-notice';
			notice.tabIndex = -1;
			notice.setAttribute( 'role', 'status' );
			state.before( notice );
		}
		notice.textContent = message;
		if ( focus ) {
			notice.focus();
		} else {
			window.wp.a11y.speak( message, 'polite' );
		}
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

	// #233: under each type in the Owner select, one entry per plugin, theme or mu-plugin that has
	// events (`plugin:<slug>`), from the response's `owners`. The type's own option names the group.
	const ownerSelect = form.elements.namedItem( 'owner' );
	let wantedOwner = new URLSearchParams( window.location.search ).get( 'owner' ) || '';
	function showOwners( result ) {
		if ( ! ownerSelect || ! Array.isArray( result.owners ) ) {
			return;
		}
		const fromUrl = wantedOwner && wantedOwner !== ownerSelect.value;
		const selected = wantedOwner || ownerSelect.value;
		wantedOwner = '';
		ownerSelect.querySelectorAll( 'optgroup' ).forEach( ( group ) => group.remove() );
		const groups = {};
		result.owners.forEach( ( owner ) => {
			const type = String( owner.value ).split( ':' )[ 0 ];
			if ( ! groups[ type ] ) {
				const typeOption = ownerSelect.querySelector( 'option[value="' + type + '"]' );
				groups[ type ] = el( 'optgroup' );
				groups[ type ].label = typeOption ? typeOption.textContent : type;
				ownerSelect.append( groups[ type ] );
			}
			const option = el( 'option', owner.label + ' (' + owner.count + ')' );
			option.value = owner.value;
			groups[ type ].append( option );
		} );
		ownerSelect.value = selected;
		if ( ownerSelect.value !== selected ) {
			ownerSelect.value = '';
		} else if ( fromUrl ) {
			// A link's `&owner=plugin:<slug>` had no option until now: load the list filtered.
			ownerSelect.dispatchEvent( new Event( 'change' ) );
		}
	}

	const list = helpers.list( { data, form, table, state, pager, row, items: 'events', filterKeys: [ 'owner', 'status', 'search' ], onResult: showOwners } );
} )();
