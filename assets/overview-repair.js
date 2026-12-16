/**
 * The overview's Repair button (SPEC §8 F6): shown only while the run-log table is missing. It
 * recreates the table through POST /log/repair, then reloads the overview so every count and
 * reason is read again. Plain JS on purpose (AGENTS.md): no build step. Messages come translated
 * in the button's data-*.
 */
( function () {
	'use strict';

	const button = document.getElementById( 'perfcron-log-repair' );
	const state = document.getElementById( 'perfcron-log-repair-state' );
	if ( ! button || ! state || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}

	button.hidden = false;
	button.addEventListener( 'click', () => {
		button.disabled = true;
		state.textContent = button.dataset.working;
		window.wp
			.apiFetch( { path: button.dataset.path, method: 'POST' } )
			.then( () => window.location.reload() )
			.catch( ( error ) => {
				state.textContent = button.dataset.failed.replace( '%s', ( error && error.message ) || String( error ) );
				button.disabled = false;
			} );
	} );
} )();
