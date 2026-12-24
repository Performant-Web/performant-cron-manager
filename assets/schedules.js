/**
 * The Schedules section of the Settings tab (SPEC §8 F10): adds a schedule through POST /schedules
 * and removes one of ours through POST /schedules/delete. The table is server-rendered
 * (SchedulesScreen); this script adds and removes rows in place.
 * Plain JS on purpose (AGENTS.md): no build step. Text comes translated from SchedulesScreen::screen_data(),
 * apart from a new row's interval words, which use wp.i18n for the language's plural forms.
 */
( function () {
	'use strict';

	const data = window.perfcronSchedules;
	const table = document.getElementById( 'perfcron-schedules' );
	const form = document.getElementById( 'perfcron-schedule-add' );
	const result = document.getElementById( 'perfcron-schedule-add-result' );
	const state = document.getElementById( 'perfcron-schedules-state' );
	const empty = document.getElementById( 'perfcron-schedules-empty' );
	if ( ! data || ! window.wp || ! window.wp.apiFetch || ! table || ! form || ! result || ! state ) {
		return;
	}
	const apiFetch = window.wp.apiFetch;
	const { _n, sprintf } = window.wp.i18n;
	const speak = ( message ) => window.wp.a11y && window.wp.a11y.speak( message );
	const text = data.text;
	const body = table.querySelector( 'tbody' );
	const labelCells = window.perfcronTable ? window.perfcronTable.labelCells : () => {};
	labelCells( table );
	const format = ( template, ...values ) => {
		let i = 0;
		return template.replace( /%(\d\$)?[sd]/g, ( match, position ) => String( values[ position ? parseInt( position, 10 ) - 1 : i++ ] ) );
	};

	function el( tag, content, className ) {
		const node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( content !== undefined && content !== null ) {
			node.append( content );
		}
		return node;
	}

	// As SchedulesScreen::interval_words(): the largest whole unit, else seconds.
	function intervalWords( seconds ) {
		const n = ( count ) => count.toLocaleString( document.documentElement.lang || undefined );
		if ( seconds % 86400 === 0 ) {
			/* translators: %s: number of days. */
			return sprintf( _n( 'Every %s day', 'Every %s days', seconds / 86400, 'performant-cron-manager' ), n( seconds / 86400 ) );
		}
		if ( seconds % 3600 === 0 ) {
			/* translators: %s: number of hours. */
			return sprintf( _n( 'Every %s hour', 'Every %s hours', seconds / 3600, 'performant-cron-manager' ), n( seconds / 3600 ) );
		}
		if ( seconds % 60 === 0 ) {
			/* translators: %s: number of minutes. */
			return sprintf( _n( 'Every %s minute', 'Every %s minutes', seconds / 60, 'performant-cron-manager' ), n( seconds / 60 ) );
		}
		/* translators: %s: number of seconds. */
		return sprintf( _n( 'Every %s second', 'Every %s seconds', seconds, 'performant-cron-manager' ), n( seconds ) );
	}

	function removeButton() {
		const button = el( 'button', text.remove, 'button perfcron-schedule-remove' );
		button.type = 'button';
		return button;
	}

	function row( schedule ) {
		const tr = el( 'tr' );
		tr.dataset.name = schedule.name;
		tr.dataset.label = schedule.label;
		tr.dataset.interval = String( schedule.interval );
		const actions = el( 'td', removeButton() );
		tr.append( el( 'td', el( 'code', schedule.name ) ), el( 'td', schedule.label ), el( 'td', intervalWords( schedule.interval ) ), el( 'td', data.sources.ours ), el( 'td', text.unused ), actions );
		return tr;
	}

	// In GET /schedules's order: interval, then name.
	function insert( tr, schedule ) {
		const before = Array.from( body.rows ).find( ( r ) => {
			const interval = Number( r.dataset.interval );
			return interval > schedule.interval || ( interval === schedule.interval && r.dataset.name > schedule.name );
		} );
		body.insertBefore( tr, before || null );
		labelCells( table );
	}

	function updateEmpty() {
		if ( empty ) {
			empty.hidden = !! body.querySelector( '.perfcron-schedule-remove' );
		}
	}

	// A request that failed for another reason than the route's own refusal (#201): the error,
	// Try again, and the Copy diagnostics link.
	function showFailure( target, error, retry ) {
		target.className = 'perfcron-error';
		target.textContent = format( text.error, ( error && error.message ) || '' );
		const again = el( 'button', text.retry, 'button-link' );
		again.type = 'button';
		again.addEventListener( 'click', retry );
		const link = el( 'a', text.copyDiagnostics, 'perfcron-diagnostics-link' );
		link.href = data.diagnosticsUrl;
		target.append( ' ', again, ' ', link );
	}

	const refused = ( error ) => error && typeof error.code === 'string' && error.code.indexOf( 'perfcron_schedule_' ) === 0;

	function add() {
		const submit = form.querySelector( '[type="submit"]' );
		const schedule = {
			name: form.elements.name.value.trim(),
			label: form.elements.label.value.trim(),
			interval: parseInt( form.elements.interval.value, 10 ) * parseInt( form.elements.unit.value, 10 ),
		};
		submit.disabled = true;
		result.className = '';
		result.textContent = text.adding;
		apiFetch( { path: data.path, method: 'POST', data: schedule } )
			.then( ( added ) => {
				insert( row( added ), added );
				updateEmpty();
				form.reset();
				result.textContent = format( text.added, added.label );
				speak( result.textContent );
			} )
			.catch( ( error ) => {
				if ( refused( error ) ) {
					result.className = 'perfcron-error';
					result.textContent = error.message;
					return;
				}
				showFailure( result, error, add );
			} )
			.finally( () => {
				submit.disabled = false;
			} );
	}

	// The 409's events, up to 20, then "and <n> more".
	function inUse( error ) {
		const events = ( error.data && error.data.events ) || [];
		const total = ( error.data && error.data.total ) || events.length;
		const list = el( 'ul' );
		events.forEach( ( event ) => list.append( el( 'li', `${ event.hook } (${ event.next_run })` ) ) );
		if ( total > events.length ) {
			list.append( el( 'li', format( text.more, total - events.length ) ) );
		}
		state.className = 'perfcron-state perfcron-error';
		state.textContent = error.message;
		state.append( list );
	}

	// Focus as the Events table's Delete (#176): the next row's Remove, else the caption.
	function focusAfter( tr ) {
		let next = tr.nextElementSibling;
		while ( next && ! next.querySelector( '.perfcron-schedule-remove' ) ) {
			next = next.nextElementSibling;
		}
		( next ? next.querySelector( '.perfcron-schedule-remove' ) : table.querySelector( 'caption' ) ).focus();
	}

	function remove( button ) {
		const tr = button.closest( 'tr' );
		if ( ! window.confirm( format( text.confirm, tr.dataset.label ) ) ) {
			return;
		}
		button.disabled = true;
		state.className = 'perfcron-state';
		state.textContent = '';
		apiFetch( { path: data.deletePath, method: 'POST', data: { name: tr.dataset.name } } )
			.then( () => {
				focusAfter( tr );
				tr.remove();
				updateEmpty();
				state.textContent = format( text.removed, tr.dataset.label );
				speak( state.textContent );
			} )
			.catch( ( error ) => {
				button.disabled = false;
				if ( error && error.code === 'perfcron_schedule_in_use' ) {
					inUse( error );
				} else if ( refused( error ) ) {
					state.className = 'perfcron-state perfcron-error';
					state.textContent = error.message;
				} else {
					showFailure( state, error, () => remove( button ) );
				}
			} );
	}

	form.addEventListener( 'submit', ( event ) => {
		event.preventDefault();
		add();
	} );
	table.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( '.perfcron-schedule-remove' );
		if ( button ) {
			remove( button );
		}
	} );
} )();
