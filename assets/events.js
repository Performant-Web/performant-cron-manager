/**
 * Events tab (SPEC §8 F2): fills the table from GET /events. Paging and the loading, empty and
 * error states come from table.js. Each row's Run now button (F3) calls POST /events/run and shows
 * the result in the row; it never reloads the table, since Run now leaves the schedule alone. It then
 * looks the row up again by key (#235): a single event that is gone leaves the table, and a row that
 * is still there takes its current status (a recurring event keeps its next run).
 * An orphaned row's Remove button confirms, calls POST /events/delete, then reloads the table.
 * Every other row has Delete (#176): the same dialog and route, then only its row leaves the table.
 * A repeating event's Pause / Resume button calls POST /events/pause and updates its row in place:
 * pausing never moves the schedule, so nothing else in the row changes.
 * Edit (#170) opens a dialog for the next run (site time) and the recurrence, calls POST /events/edit,
 * then redraws its row from GET /events, since the event's key changes with its next run.
 * Bulk delete (F10, #340): tick rows, pick Delete, Apply; one dialog lists every ticked event as Delete's
 * does, then POST /events/delete-many. Selection is per page: every load draws fresh, unticked rows.
 * The Add event form (add-event.js) asks for a reload through the `perfcron-events-changed` event.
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
			tickCell( event ),
			el( 'td', helpers.hookName( event.hook ), 'perfcron-hook' ),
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
		button.holdLabels = orphaned ? [ text.remove, text.removing ] : [ text.runNow, text.running ];
		const result = el( 'span', null, 'perfcron-run-result' );
		result.setAttribute( 'role', 'status' );
		result.setAttribute( 'aria-live', 'polite' );
		button.addEventListener( 'click', () => ( orphaned ? askRemove( event, button, result ) : runNow( event, button, result, false ) ) );
		cell.append( button );
		if ( ! orphaned && ( event.schedule || event.status === 'paused' ) ) {
			const paused = event.status === 'paused';
			const toggle = el( 'button', paused ? text.resume : text.pause, 'button button-small perfcron-pause' );
			toggle.type = 'button';
			toggle.holdLabels = [ text.pause, text.resume ];
			toggle.addEventListener( 'click', () => setPaused( event, toggle, result, ! paused, false ) );
			cell.append( ' ', toggle );
		}
		if ( ! orphaned ) {
			const editor = el( 'button', text.edit, 'button button-small perfcron-edit' );
			editor.type = 'button';
			editor.addEventListener( 'click', () => askEdit( event, editor, result ) );
			cell.append( ' ', editor );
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

	// A button keeps the width of its widest label (#390): measured from its own labels, so translations
	// fit. Run once the buttons are in the page, in the same task, so nothing is painted before it.
	function holdWidths( scope ) {
		scope.querySelectorAll( 'button' ).forEach( ( button ) => {
			if ( ! button.holdLabels ) {
				return;
			}
			const current = button.textContent;
			let widest = button.offsetWidth;
			button.holdLabels.forEach( ( label ) => {
				button.textContent = label;
				widest = Math.max( widest, button.offsetWidth );
			} );
			button.textContent = current;
			button.style.minWidth = widest + 'px';
		} );
	}

	function setPaused( event, toggle, result, paused, confirmed ) {
		const hadFocus = document.activeElement === toggle;
		toggle.disabled = true;
		result.className = 'perfcron-run-result';
		result.replaceChildren();
		return window.wp
			.apiFetch( { path: data.pausePath, method: 'POST', data: { key: event.key, paused, confirmed } } )
			.then( ( answer ) => {
				// WordPress may have moved the event since the page loaded (#457): the answer carries its current key.
				adoptKey( event, toggle.closest( 'tr' ), answer.key );
				const updated = Object.assign( {}, event, { status: paused ? 'paused' : unpausedStatus( event ) } );
				const tr = toggle.closest( 'tr' );
				tr.dataset.status = updated.status;
				tr.querySelector( '.perfcron-status' ).replaceWith( badge( updated.status ) );
				// A new cell, so the buttons' handlers see the new status (a resumed orphan gets Remove).
				const cell = actions( updated );
				// The phone layout shows each cell's column heading (table.js labelCells): keep it on the new cell.
				cell.dataset.colname = toggle.closest( 'td' ).dataset.colname || '';
				toggle.closest( 'td' ).replaceWith( cell );
				holdWidths( cell );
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
			.then( ( answer ) => {
				if ( showResult( result, answer ) ) {
					return refreshAfterRun( event, button.closest( 'tr' ), result );
				}
			} )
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

	// WordPress moves a repeating event to its next run after a skipped run, so a key from earlier
	// can be stale (#457). The same hook and args find it again when only one event has them.
	function sameEvent( item, event ) {
		return item.hook === event.hook && JSON.stringify( item.args ) === JSON.stringify( event.args );
	}

	function findCurrent( events, event ) {
		const byKey = events.find( ( item ) => item.key === event.key );
		if ( byKey ) {
			return byKey;
		}
		const same = events.filter( ( item ) => sameEvent( item, event ) );
		return same.length === 1 ? same[ 0 ] : undefined;
	}

	// The next click on this row uses the current key: the row's attribute and the event the buttons read.
	function adoptKey( event, tr, key ) {
		if ( key && key !== event.key ) {
			event.key = key;
			tr.dataset.key = key;
		}
	}

	// After a run, the row as GET /events has it now. A failed lookup leaves the row as it was.
	// One page of at most 100 rows (RestController::MAX_PER_PAGE): when the hook has more matches
	// than that, "not found" proves nothing, so the row stays (#315).
	function refreshAfterRun( event, tr, result ) {
		const query = new URLSearchParams( { search: event.hook, per_page: 100 } );
		return window.wp
			.apiFetch( { path: data.path + '?' + query } )
			.then( ( answer ) => {
				const events = answer.events || [];
				const found = findCurrent( events, event );
				if ( ! found ) {
					const complete = Number( answer.total ) <= events.length;
					const twins = events.some( ( item ) => sameEvent( item, event ) );
					if ( complete && ! twins && tr.isConnected ) {
						dropRow( tr, format( text.ranGone, event.hook, result.textContent ) );
					}
					return;
				}
				adoptKey( event, tr, found.key );
				if ( found.status !== tr.dataset.status ) {
					tr.dataset.status = found.status;
					tr.querySelector( '.perfcron-status' ).replaceWith( badge( found.status ) );
				}
				// The run just logged: the Last run cell says so too (it kept "No run logged"). Keep its phone label.
				const old = tr.cells[ 7 ];
				if ( old ) {
					const fresh = lastRun( found.last_run );
					fresh.dataset.colname = old.dataset.colname || '';
					old.replaceWith( fresh );
				}
			} )
			.catch( () => {} );
	}

	// Shows the answer in the row; true when the hook ran (not a failure).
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
			return false;
		}
		window.wp.a11y.speak( result.textContent, 'polite' );
		return true;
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

	// A modal <dialog>, made fresh each time: focus starts on Cancel (or `options.focus`), Escape
	// closes it, and focus goes back to the row's button. Resolves true for the OK button. With
	// `options.submit( ok )`, OK closes the dialog only once that promise resolves true (Edit).
	function ask( button, title, body, okLabel, options = {} ) {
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
		cancel.autofocus = ! options.focus;
		choices.append( ok, ' ', cancel );
		let busy = false;
		choices.addEventListener( 'submit', ( submitted ) => {
			if ( ! options.submit || submitted.submitter !== ok ) {
				return;
			}
			submitted.preventDefault();
			if ( ! busy ) {
				busy = true;
				options.submit( ok ).then( ( done ) => {
					busy = false;
					return done && dialog.close( 'ok' );
				} );
			}
		} );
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
			if ( options.focus ) {
				options.focus.focus();
			}
		} );
	}

	// #170: the next run is site time, never the browser's: a zone name or a manual ±HH:MM offset.
	const fixedOffset = /^([+-])(\d{2}):(\d{2})$/.exec( data.timezone || '' );
	const zoneParts = fixedOffset ? null : new Intl.DateTimeFormat( 'en-US', { timeZone: data.timezone || 'UTC', hourCycle: 'h23', year: 'numeric', month: 'numeric', day: 'numeric', hour: 'numeric', minute: 'numeric', second: 'numeric' } );

	// Milliseconds the site's clock is ahead of UTC at this moment.
	function siteOffset( ms ) {
		if ( fixedOffset ) {
			return ( fixedOffset[ 1 ] === '-' ? -1 : 1 ) * ( fixedOffset[ 2 ] * 3600 + fixedOffset[ 3 ] * 60 ) * 1000;
		}
		const whole = Math.floor( ms / 1000 ) * 1000;
		const part = {};
		zoneParts.formatToParts( new Date( whole ) ).forEach( ( p ) => ( part[ p.type ] = Number( p.value ) ) );
		return Date.UTC( part.year, part.month - 1, part.day, part.hour % 24, part.minute, part.second ) - whole;
	}

	// Unix time → the datetime-local value, in site time.
	function toInput( timestamp ) {
		return new Date( timestamp * 1000 + siteOffset( timestamp * 1000 ) ).toISOString().slice( 0, 19 );
	}

	// The datetime-local value, in site time → Unix time. The offset is looked up twice, at the guess
	// and at the result, so a time on the far side of a DST change gets that side's offset.
	function fromInput( value ) {
		const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?/.exec( value );
		if ( ! m ) {
			return 0;
		}
		const wall = Date.UTC( m[ 1 ], m[ 2 ] - 1, m[ 3 ], m[ 4 ], m[ 5 ], m[ 6 ] || 0 );
		const first = wall - siteOffset( wall );
		return Math.round( ( wall - siteOffset( first ) ) / 1000 );
	}

	function field( tag, id, label ) {
		const control = el( tag );
		control.id = id;
		const name = el( 'label', label );
		name.htmlFor = id;
		const wrap = el( 'p', null, 'perfcron-field' );
		wrap.append( name, el( 'br' ), control );
		return { wrap, control };
	}

	function scheduleSelect( event ) {
		const every = field( 'select', 'perfcron-edit-schedule', text.recurrence );
		const choices = Object.assign( {}, data.schedules );
		if ( event.schedule && ! choices[ event.schedule ] ) {
			choices[ event.schedule ] = recurrence( event ); // A schedule whose plugin is gone.
		}
		Object.keys( choices ).forEach( ( name ) => {
			const option = el( 'option', choices[ name ] );
			option.value = name;
			every.control.append( option );
		} );
		const once = el( 'option', text.nonRepeating );
		once.value = '';
		every.control.append( once );
		every.control.value = event.schedule || '';
		return every;
	}

	// #170: the next run and the recurrence only; the hook and args never change. Core's events
	// answer 409 first: the dialog says so and the next Save sends `confirmed`.
	function askEdit( event, button, result ) {
		result.className = 'perfcron-run-result';
		result.replaceChildren();
		const when = field( 'input', 'perfcron-edit-next', text.nextRun );
		Object.assign( when.control, { type: 'datetime-local', step: 1, required: true, value: toInput( event.next_run ) } );
		const hint = el( 'p', format( text.siteTime, data.timezone ), 'description' );
		hint.id = 'perfcron-edit-next-hint';
		when.control.setAttribute( 'aria-describedby', hint.id );
		const every = scheduleSelect( event );
		const message = el( 'p', null, 'perfcron-edit-message' );
		message.setAttribute( 'role', 'alert' );
		let confirmed = false;
		let saved = null;
		const say = ( words, failed ) => {
			message.className = 'perfcron-edit-message' + ( failed ? ' perfcron-run-failed' : '' );
			message.textContent = words;
		};
		const submit = ( ok ) => {
			const timestamp = fromInput( when.control.value );
			if ( ! timestamp ) {
				say( text.noTime, true );
				when.control.focus();
				return Promise.resolve( false );
			}
			const body = { key: event.key, schedule: every.control.value, timestamp, confirmed };
			return window.wp
				.apiFetch( { path: data.editPath, method: 'POST', data: body } )
				.then( ( answer ) => ( saved = answer ) && true )
				.catch( ( error ) => {
					if ( error && error.code === 'perfcron_confirm_required' && ! confirmed ) {
						confirmed = true;
						say( text.coreOwned, false );
						ok.textContent = text.saveAnyway;
						ok.focus();
						return false;
					}
					say( format( text.editError, String( ( error && error.message ) || error ).replace( /\.$/, '' ) ), true );
					return false;
				} );
		};
		const body = [ when.wrap, hint, every.wrap, message ];
		return ask( button, format( text.editTitle, event.hook ), body, text.save, { focus: when.control, submit } )
			.then( ( yes ) => yes && saved && redraw( button.closest( 'tr' ), saved.key, event.hook ) );
	}

	// The row's key, next run, recurrence and status all change, so it comes again from GET /events.
	function redraw( tr, key, hook ) {
		const message = format( text.saved, hook );
		const query = new URLSearchParams( { search: hook, per_page: 100 } );
		return window.wp
			.apiFetch( { path: data.path + '?' + query } )
			.then( ( answer ) => {
				const found = ( answer.events || [] ).find( ( item ) => item.key === key );
				if ( ! found ) {
					throw new Error( 'not listed' );
				}
				const fresh = row( found );
				Array.from( tr.cells ).forEach( ( old, i ) => {
					fresh.cells[ i ].dataset.colname = old.dataset.colname || '';
				} );
				tr.replaceWith( fresh );
				holdWidths( fresh );
				fresh.querySelector( '.perfcron-run-result' ).append( message );
				window.wp.a11y.speak( message, 'polite' );
				fresh.querySelector( '.perfcron-edit' ).focus();
			} )
			.catch( () => {
				showNotice( message, false );
				list.reload();
			} );
	}

	// F10 bulk delete (#340). Each row's checkbox remembers its event, so the dialog lists exactly it.
	const ticked = new WeakMap();
	const tickAll = document.getElementById( 'perfcron-select-all' );
	const bulkAction = document.getElementById( 'perfcron-bulk-action' );
	const bulkApply = document.getElementById( 'perfcron-bulk-apply' );
	const bulkMessage = document.getElementById( 'perfcron-bulk-message' );
	const rowBoxes = () => Array.from( table.querySelectorAll( 'tbody .perfcron-tick' ) );

	function tickCell( event ) {
		const cell = el( 'th', null, 'check-column' );
		cell.scope = 'row';
		const box = el( 'input', null, 'perfcron-tick' );
		box.type = 'checkbox';
		box.setAttribute( 'aria-label', format( text.selectRow, event.hook ) );
		box.addEventListener( 'change', syncTickAll );
		ticked.set( box, event );
		cell.append( box );
		return cell;
	}

	function syncTickAll() {
		if ( ! tickAll ) {
			return;
		}
		const boxes = rowBoxes();
		const on = boxes.filter( ( box ) => box.checked ).length;
		tickAll.checked = on > 0 && on === boxes.length;
		tickAll.indeterminate = on > 0 && on < boxes.length;
	}

	function askBulkDelete() {
		bulkMessage.textContent = '';
		const events = rowBoxes().filter( ( box ) => box.checked ).map( ( box ) => ticked.get( box ) );
		if ( bulkAction.value !== 'delete' || events.length === 0 ) {
			bulkMessage.textContent = events.length === 0 ? text.selectSome : text.selectAction;
			window.wp.a11y.speak( bulkMessage.textContent, 'polite' );
			return;
		}
		const body = [ el( 'p', text.bulkLists ) ];
		const core = events.filter( ( event ) => ( event.owner || {} ).type === 'core' ).length;
		events.forEach( ( event ) => body.push( bulkItem( event ) ) );
		if ( core ) {
			body.push( el( 'p', format( text.bulkCore, core ) ) );
		}
		ask( bulkApply, format( text.bulkTitle, events.length ), body, text.bulkConfirm ).then( ( yes ) => yes && destroyMany( events, core > 0 ) );
	}

	// One event as Delete's dialog lists it: what goes, "its future runs go too", the owner's line.
	function bulkItem( event ) {
		const owner = event.owner || {};
		const item = el( 'div', null, 'perfcron-bulk-item' );
		item.append( details( event ) );
		if ( event.schedule ) {
			item.append( el( 'p', text.everyRun ) );
		}
		if ( owner.type === 'core' ) {
			item.append( el( 'p', text.coreOwned ) );
		} else if ( [ 'plugin', 'theme', 'mu-plugin' ].includes( owner.type ) ) {
			item.append( el( 'p', format( text.mayReschedule, owner.label ) ) );
		}
		return item;
	}

	function destroyMany( events, confirmed ) {
		bulkApply.disabled = true;
		const keys = events.map( ( event ) => event.key );
		return window.wp
			.apiFetch( { path: data.deleteManyPath, method: 'POST', data: { keys, confirmed } } )
			.then( ( answer ) => {
				const rows = Array.from( table.tBodies[ 0 ].rows );
				const rowFor = ( key ) => rows.find( ( tr ) => tr.dataset.key === key );
				( answer.deleted || [] ).forEach( ( key ) => rowFor( key ) && rowFor( key ).remove() );
				( answer.failed || [] ).forEach( ( failure ) => {
					const tr = rowFor( failure.key );
					if ( tr ) {
						showFailure( tr.querySelector( '.perfcron-run-result' ), format( text.deleteError, String( failure.message ).replace( /\.$/, '' ) ) );
					}
				} );
				const count = ( answer.deleted || [] ).length;
				showNotice( count === 1 ? text.bulkDeletedOne : format( text.bulkDeleted, count ), false );
			} )
			.catch( ( error ) => {
				bulkMessage.textContent = format( text.deleteError, String( ( error && error.message ) || error ).replace( /\.$/, '' ) );
				window.wp.a11y.speak( bulkMessage.textContent, 'polite' );
			} )
			.finally( () => {
				bulkApply.disabled = false;
				syncTickAll();
				table.caption.focus();
			} );
	}

	if ( tickAll && bulkAction && bulkApply && bulkMessage ) {
		tickAll.addEventListener( 'change', () => rowBoxes().forEach( ( box ) => ( box.checked = tickAll.checked ) ) );
		bulkApply.addEventListener( 'click', askBulkDelete );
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

	// Each load draws fresh rows, so a new page, filter or search starts with nothing ticked (#340).
	function onResult( result ) {
		showOwners( result );
		if ( tickAll ) {
			tickAll.checked = false;
			tickAll.indeterminate = false;
		}
	}

	// Export CSV downloads what the filters show (SPEC §8 F11). A plain link, so without JavaScript
	// it still exports every event.
	const exportLink = document.getElementById( 'perfcron-events-export' );
	function syncExport() {
		if ( ! exportLink ) {
			return;
		}
		const url = new URL( exportLink.href );
		[ 'owner', 'status', 'search' ].forEach( ( key ) => {
			const value = form.elements[ key ] ? form.elements[ key ].value.trim() : '';
			if ( value ) {
				url.searchParams.set( key, value );
			} else {
				url.searchParams.delete( key );
			}
		} );
		exportLink.href = url.toString();
	}
	form.addEventListener( 'change', syncExport );
	form.addEventListener( 'input', syncExport );
	syncExport();

	const list = helpers.list( { data, form, table, state, pager, row, items: 'events', filterKeys: [ 'owner', 'status', 'search' ], onResult, onRows: () => holdWidths( table ) } );
	// add-event.js (F10, #339) added an event: load the open page again.
	document.addEventListener( 'perfcron-events-changed', () => list.reload() );
} )();
