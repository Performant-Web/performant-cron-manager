/**
 * Copy diagnostics (SPEC §9 component 16, #156). The block is already in a read-only textarea,
 * so without JavaScript it can be selected and copied by hand; this shows the Copy button and
 * copies the textarea's text. When the clipboard API is missing or refused (plain HTTP, no
 * permission), it selects the text and says how to copy it.
 * Plain JS on purpose (AGENTS.md): no build step. Messages come translated in the button's data-*.
 */
( function () {
	'use strict';

	const button = document.getElementById( 'perfcron-copy-diagnostics' );
	const field = document.getElementById( 'perfcron-diagnostics' );
	const state = document.getElementById( 'perfcron-copy-diagnostics-state' );
	if ( ! button || ! field || ! state ) {
		return;
	}

	function say( message ) {
		state.textContent = message;
		if ( window.wp && window.wp.a11y && window.wp.a11y.speak ) {
			window.wp.a11y.speak( message, 'polite' );
		}
	}

	function fallback() {
		field.focus();
		field.select();
		say( button.dataset.fallback );
	}

	button.addEventListener( 'click', function () {
		state.textContent = '';
		if ( ! navigator.clipboard || ! navigator.clipboard.writeText ) {
			fallback();
			return;
		}
		navigator.clipboard.writeText( field.value ).then( function () {
			say( button.dataset.copied );
		}, fallback );
	} );

	button.hidden = false;
} )();
