/**
 * The Add event form on the Events tab (SPEC §8 F10, #339). The button beside the heading opens
 * the form above the table; Add sends POST /events/add. 201: "Added <hook>." is announced, the
 * form resets and closes, and events.js reloads the list's open page (the `perfcron-events-changed`
 * event). 400: the route's message beside the field it names (`data.field`), focus on that field.
 * 409 perfcron_confirm_required (a hook nothing handles): the warning above the button, which
 * becomes "Add anyway" and resends with `confirmed: true`. Anything else: the message, "Try again"
 * and the Copy diagnostics link (#201).
 * Plain JS on purpose (AGENTS.md): no build step. Text comes translated from AddEventForm::screen_data().
 */
( function () {
	'use strict';

	const data = window.perfcronAddEvent;
	const toggle = document.getElementById( 'perfcron-add-event-toggle' );
	const form = document.getElementById( 'perfcron-add-event' );
	const result = document.getElementById( 'perfcron-add-event-result' );
	const notice = document.getElementById( 'perfcron-add-event-notice' );
	if ( ! data || ! toggle || ! form || ! result || ! notice || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	const text = data.text;
	const submit = form.querySelector( 'button[type="submit"]' );
	const submitLabel = submit.textContent;
	// The route's field names, as `data.field` gives them, and the form's ids.
	const fields = { hook: 'hook', args: 'args', first_run: 'first-run', schedule: 'schedule' };
	let confirmed = false;

	const speak = ( message ) => window.wp.a11y && window.wp.a11y.speak( message, 'polite' );
	const control = ( id ) => document.getElementById( 'perfcron-add-' + id );
	const errorSlot = ( id ) => document.getElementById( 'perfcron-add-' + id + '-error' );
	const format = ( template, value ) => template.replace( '%s', value );

	function fillSchedules() {
		const select = control( 'schedule' );
		data.schedules.forEach( ( schedule ) => {
			const option = document.createElement( 'option' );
			option.value = schedule.name;
			option.textContent = schedule.label;
			select.append( option );
		} );
	}

	// Each control is described by its help (if any) and its error slot.
	function describe() {
		Object.values( fields ).forEach( ( id ) => {
			const ids = [ 'perfcron-add-' + id + '-help', 'perfcron-add-' + id + '-error' ].filter( ( each ) => document.getElementById( each ) );
			control( id ).setAttribute( 'aria-describedby', ids.join( ' ' ) );
		} );
	}

	function clearMessages() {
		Object.values( fields ).forEach( ( id ) => {
			const slot = errorSlot( id );
			slot.textContent = '';
			slot.hidden = true;
			control( id ).removeAttribute( 'aria-invalid' );
		} );
		notice.replaceChildren();
		notice.className = 'perfcron-add-event-notice';
		confirmed = false;
		submit.textContent = submitLabel;
	}

	function open( show ) {
		form.hidden = ! show;
		toggle.setAttribute( 'aria-expanded', show ? 'true' : 'false' );
		if ( show ) {
			result.textContent = '';
			control( 'hook' ).focus();
		} else {
			clearMessages();
			toggle.focus();
		}
	}

	// datetime-local gives `2027-01-10T09:30` (or with seconds); the route takes `Y-m-d H:i`.
	function body() {
		const firstRun = control( 'first-run' ).value;
		return {
			hook: control( 'hook' ).value.trim(),
			args: control( 'args' ).value.trim(),
			first_run: firstRun ? firstRun.slice( 0, 16 ).replace( 'T', ' ' ) : '',
			schedule: control( 'schedule' ).value,
			confirmed,
		};
	}

	function added( hook ) {
		const message = format( text.added, hook );
		form.reset();
		open( false );
		result.textContent = message;
		speak( message );
		document.dispatchEvent( new CustomEvent( 'perfcron-events-changed' ) );
	}

	function fieldError( field, message ) {
		const id = fields[ field ] || 'hook';
		const slot = errorSlot( id );
		slot.textContent = message;
		slot.hidden = false;
		control( id ).setAttribute( 'aria-invalid', 'true' );
		control( id ).focus();
	}

	function confirmOrphan( message ) {
		confirmed = true;
		notice.className = 'perfcron-add-event-notice notice notice-warning inline';
		notice.replaceChildren( Object.assign( document.createElement( 'p' ), { textContent: message } ) );
		submit.textContent = text.addAnyway;
		submit.focus();
	}

	function failed( message ) {
		notice.className = 'perfcron-add-event-notice notice notice-error inline';
		const line = document.createElement( 'p' );
		const retry = Object.assign( document.createElement( 'button' ), { type: 'button', className: 'button-link', textContent: text.retry } );
		retry.addEventListener( 'click', send );
		const link = Object.assign( document.createElement( 'a' ), { href: data.diagnosticsUrl, className: 'perfcron-diagnostics-link', textContent: text.copyDiagnostics } );
		line.append( format( text.error, message ), ' ', retry, ' ', link );
		notice.replaceChildren( line );
	}

	function send() {
		const sent = body();
		const wasConfirmed = confirmed;
		clearMessages();
		confirmed = wasConfirmed;
		submit.disabled = true;
		submit.textContent = text.adding;
		return window.wp
			.apiFetch( { path: data.path, method: 'POST', data: sent } )
			.then( () => {
				submit.disabled = false;
				added( sent.hook );
			} )
			.catch( ( error ) => {
				// Enabled again first: a disabled button can't take focus ("Add anyway").
				submit.disabled = false;
				submit.textContent = submitLabel;
				const message = String( ( error && error.message ) || error );
				if ( error && error.code === 'perfcron_confirm_required' && ! wasConfirmed ) {
					confirmOrphan( message );
				} else if ( error && error.data && error.data.status === 400 ) {
					fieldError( error.data.field, message );
				} else {
					failed( message );
				}
			} );
	}

	fillSchedules();
	describe();
	toggle.hidden = false;
	toggle.addEventListener( 'click', () => open( form.hidden ) );
	form.querySelector( '.perfcron-add-event-cancel' ).addEventListener( 'click', () => open( false ) );
	form.addEventListener( 'submit', ( event ) => {
		event.preventDefault();
		send();
	} );
	// Editing the hook or arguments makes it a different event: ask again if it is orphaned.
	[ 'hook', 'args' ].forEach( ( id ) => control( id ).addEventListener( 'input', () => {
		if ( confirmed ) {
			clearMessages();
		}
	} ) );
} )();
