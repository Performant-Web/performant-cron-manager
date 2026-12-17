/**
 * Settings tab (SPEC §8 F8): saves the form through POST /settings, and sends a test email
 * through POST /alerts/test, showing whether wp_mail took it and the mail error if not.
 * Plain JS on purpose (AGENTS.md): no build step. Text comes translated from SettingsScreen::screen_data().
 */
( function () {
	'use strict';

	const data = window.perfcronSettings;
	const form = document.getElementById( 'perfcron-settings' );
	const state = document.getElementById( 'perfcron-settings-state' );
	const button = document.getElementById( 'perfcron-alert-test' );
	const result = document.getElementById( 'perfcron-alert-test-result' );
	const lastTest = document.getElementById( 'perfcron-last-test' );
	if ( ! data || ! window.wp || ! window.wp.apiFetch || ! form || ! state || ! button || ! result ) {
		return;
	}
	const apiFetch = window.wp.apiFetch;
	const text = data.text;
	const format = ( template, ...values ) => {
		let i = 0;
		return template.replace( /%(\d\$)?[sd]/g, ( match, position ) => String( values[ position ? parseInt( position, 10 ) - 1 : i++ ] ) );
	};

	function values() {
		const body = {};
		form.querySelectorAll( 'input[name]' ).forEach( ( input ) => {
			if ( input.type === 'checkbox' ) {
				body[ input.name ] = input.checked;
			} else if ( input.type === 'number' ) {
				body[ input.name ] = parseInt( input.value, 10 );
			} else {
				body[ input.name ] = input.value;
			}
		} );
		return body;
	}

	form.addEventListener( 'submit', ( event ) => {
		event.preventDefault();
		const submit = form.querySelector( '[type="submit"]' );
		submit.disabled = true;
		state.className = 'perfcron-state';
		state.textContent = text.saving;
		apiFetch( { path: data.settingsPath, method: 'POST', data: values() } )
			.then( () => {
				state.textContent = text.saved;
			} )
			.catch( ( error ) => {
				state.className = 'perfcron-state perfcron-error';
				state.textContent = format( text.saveError, ( error && error.message ) || '' );
			} )
			.finally( () => {
				submit.disabled = false;
			} );
	} );

	// The send just happened, so "Last test email" says so now rather than after a reload (#235).
	function showLastTest( response ) {
		if ( ! lastTest ) {
			return;
		}
		// The site's format and timezone, as delivery() prints it after a reload (#315).
		const when = window.wp.date.dateI18n( data.dateFormat, new Date() );
		lastTest.textContent = response.sent
			? format( text.sentAt, text.lastTest, when )
			: format( text.notSentAt, text.lastTest, when, response.error || text.noError );
	}

	button.addEventListener( 'click', () => {
		button.disabled = true;
		result.className = '';
		result.textContent = text.sending;
		apiFetch( { path: data.testPath, method: 'POST' } )
			.then( ( response ) => {
				showLastTest( response );
				if ( response.sent ) {
					result.className = 'perfcron-success';
					result.textContent = format( text.sent, response.to );
					return;
				}
				result.className = 'perfcron-error';
				result.textContent = format( text.failed, response.to, response.error || text.noError );
			} )
			.catch( ( error ) => {
				result.className = 'perfcron-error';
				result.textContent = format( text.requestError, ( error && error.message ) || '' );
			} )
			.finally( () => {
				button.disabled = false;
			} );
	} );
} )();
