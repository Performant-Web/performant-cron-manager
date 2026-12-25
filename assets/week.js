/**
 * Week tab (SPEC §8 F13): draws both halves from GET /week: the coming seven days' events by
 * site-time day, and the last seven days' failed runs. Each half has its own empty state; a
 * missing run log costs only the right half; a failed request is one inline error.
 * Plain JS on purpose (AGENTS.md): no build step. Text comes translated from WeekScreen::screen_data().
 * Everything is added as DOM nodes, never as HTML.
 */
( function () {
	'use strict';

	const data = window.perfcronWeek;
	const helpers = window.perfcronTable;
	const upcoming = document.getElementById( 'perfcron-week-upcoming' );
	const failures = document.getElementById( 'perfcron-week-failures' );
	if ( ! data || ! helpers || ! window.wp || ! window.wp.apiFetch || ! upcoming || ! failures ) {
		return;
	}
	const { el, hookName } = helpers;
	const text = data.text;
	const date = window.wp.date;

	function format( template, ...values ) {
		return template.replace( /%(?:(\d)\$)?[sd]/g, ( match, position ) => String( values[ Number( position || 1 ) - 1 ] ) );
	}

	function body( section ) {
		return section.querySelector( '.perfcron-week-body' );
	}

	function finish( section, ...nodes ) {
		body( section ).replaceChildren( ...nodes );
		section.removeAttribute( 'aria-busy' );
	}

	function dayHeading( day ) {
		if ( day === 'overdue' ) {
			return text.overdue;
		}
		const today = date.dateI18n( 'Y-m-d', new Date() );
		const tomorrow = date.dateI18n( 'Y-m-d', new Date( new Date( today + 'T12:00:00' ).getTime() + 86400000 ) );
		if ( day === today ) {
			return text.today;
		}
		return day === tomorrow ? text.tomorrow : date.dateI18n( data.dateFormat, day + 'T12:00:00' );
	}

	function eventLine( event ) {
		const item = el( 'li', null, 'perfcron-week-line' );
		const when = el( 'time', date.dateI18n( data.timeFormat, new Date( event.timestamp * 1000 ) ) );
		when.dateTime = new Date( event.timestamp * 1000 ).toISOString();
		item.append( when, ' ', hookName( event.hook ), ' ', el( 'span', event.owner.label, 'perfcron-muted' ), ' ', el( 'span', event.recurrence, 'perfcron-muted' ) );
		if ( event.paused ) {
			item.append( ' ', el( 'span', text.paused, 'perfcron-status perfcron-status-paused' ) );
		}
		if ( event.overdue ) {
			item.append( ' ', el( 'span', text.overdue, 'perfcron-status perfcron-status-overdue' ) );
		}
		return item;
	}

	function moreLine( more ) {
		const item = el( 'li', null, 'perfcron-week-line' );
		const link = el( 'a', format( text.more, more.count, more.hook ) );
		link.href = data.eventsUrl + '&search=' + encodeURIComponent( more.hook );
		item.append( link );
		return item;
	}

	function drawUpcoming( groups ) {
		if ( groups.length === 0 ) {
			finish( upcoming, el( 'p', text.emptyUpcoming ) );
			return;
		}
		const nodes = [];
		groups.forEach( ( group ) => {
			const list = el( 'ul', null, 'perfcron-week-list' );
			list.append( ...group.events.map( eventLine ), ...group.more.map( moreLine ) );
			nodes.push( el( 'h3', dayHeading( group.day ) ), list );
		} );
		finish( upcoming, ...nodes );
	}

	function failureLine( entry ) {
		const item = el( 'li', null, 'perfcron-week-line' );
		const mark = el( 'span', null, 'perfcron-status perfcron-status-failed' );
		mark.append( el( 'span', null, 'dashicons dashicons-warning' ), ' ', text.failed );
		const times = entry.count === 1 ? text.failedOnce : format( text.failedTimes, entry.count );
		const link = el( 'a', text.viewInLog );
		link.href = data.logUrl + '&hook=' + encodeURIComponent( entry.hook ) + '&status=failed';
		item.append( mark, ' ', hookName( entry.hook ), ' ', el( 'span', entry.owner, 'perfcron-muted' ), ' ', times );
		if ( entry.last_error ) {
			item.append( ' ', el( 'span', entry.last_error, 'perfcron-error-first' ) );
		}
		item.append( ' ', link );
		return item;
	}

	function drawLogError( error ) {
		const notice = el( 'div', null, 'notice notice-error inline' );
		const message = el( 'p', error.message + ' ' );
		notice.append( message );
		if ( error.code === 'perfcron_log_missing' ) {
			const status = el( 'span', null );
			status.setAttribute( 'role', 'status' );
			const repair = el( 'button', text.repair, 'button button-primary' );
			repair.type = 'button';
			repair.addEventListener( 'click', () => {
				repair.disabled = true;
				status.textContent = text.repairing;
				window.wp
					.apiFetch( { path: data.repairPath, method: 'POST' } )
					.then( () => window.location.reload() )
					.catch( ( e ) => {
						status.textContent = format( text.repairFailed, ( e && e.message ) || e );
						repair.disabled = false;
					} );
			} );
			message.append( repair, ' ', status );
		}
		finish( failures, notice );
	}

	function drawFailures( days, error ) {
		if ( error ) {
			drawLogError( error );
			return;
		}
		if ( days.length === 0 ) {
			finish( failures, el( 'p', text.emptyFailures ) );
			return;
		}
		const nodes = [];
		days.forEach( ( day ) => {
			const list = el( 'ul', null, 'perfcron-week-list' );
			list.append( ...day.hooks.map( failureLine ) );
			nodes.push( el( 'h3', dayHeading( day.day ) ), list );
		} );
		finish( failures, ...nodes );
	}

	function drawRequestError( error ) {
		const notice = el( 'div', null, 'notice notice-error inline' );
		const status = error && error.data && error.data.status ? error.data.status : '';
		const message = el( 'p', text.error );
		if ( status ) {
			message.append( ' ', format( text.status, status ) );
		}
		const link = el( 'a', text.copyDiagnostics, 'perfcron-diagnostics-link' );
		link.href = data.diagnosticsUrl;
		message.append( ' ', link );
		notice.append( message );
		finish( upcoming, notice );
		failures.hidden = true;
	}

	window.wp
		.apiFetch( { path: data.path, parse: false } )
		.then( ( response ) => response.json() )
		.then( ( result ) => {
			drawUpcoming( result.upcoming || [] );
			drawFailures( result.failures || [], result.log_error );
		} )
		.catch( ( error ) => {
			// With parse:false a failed status rejects with the Response itself.
			drawRequestError( error && error.status ? { data: { status: error.status } } : error );
		} );
} )();
