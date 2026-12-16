/**
 * Diagnosis tab (SPEC §8 F4): one button calls POST /diagnose and lists every check's result in
 * the order returned, with its status as a word (never colour alone) and, unless it passed, the
 * cause, the fix and a "Learn more" link to its guide. Text from the route goes in as text, never as HTML.
 * Plain JS on purpose (AGENTS.md): no build step. Text comes translated from
 * DiagnosisScreen::screen_data().
 */
( function () {
	'use strict';

	const data = window.perfcronDiagnosis;
	const helpers = window.perfcronTable;
	const button = document.getElementById( 'perfcron-diagnose' );
	const state = document.getElementById( 'perfcron-diagnosis-state' );
	const results = document.getElementById( 'perfcron-diagnosis-results' );
	if ( ! data || ! helpers || ! button || ! state || ! results ) {
		return;
	}
	const { el, format } = helpers;
	const text = data.text;
	const icons = { pass: '✓', warn: '!', fail: '✗', error: '?' };

	// The status as an icon (hidden from screen readers) and a word.
	function badge( status ) {
		const node = el( 'span', null, 'perfcron-status perfcron-check-' + status );
		const icon = el( 'span', icons[ status ] || '?', 'perfcron-check-icon' );
		icon.setAttribute( 'aria-hidden', 'true' );
		node.append( icon, ' ', data.statuses[ status ] || status );
		return node;
	}

	function line( label, value ) {
		const p = el( 'p', el( 'strong', label ) );
		p.append( ' ', value );
		return p;
	}

	function details( facts ) {
		const keys = Object.keys( facts || {} );
		if ( keys.length === 0 ) {
			return null;
		}
		const list = el( 'dl', null, 'perfcron-check-details' );
		keys.forEach( ( key ) => {
			const value = facts[ key ];
			list.append( el( 'dt', key ), el( 'dd', typeof value === 'object' && value !== null ? JSON.stringify( value ) : String( value ) ) );
		} );
		const node = el( 'details', el( 'summary', text.details ) );
		node.append( list );
		return node;
	}

	// A plain link to the check's guide; href set as a property, never as HTML.
	function learnMore( check ) {
		const link = el( 'a', text.learnMore, 'perfcron-learn-more' );
		link.href = check.learn_more;
		link.setAttribute( 'aria-label', format( text.learnMoreAbout, check.label ) );
		return link;
	}

	function item( check ) {
		const li = el( 'li', null, 'perfcron-check' );
		li.dataset.id = check.id;
		li.dataset.status = check.status;
		const head = el( 'h3', check.label, 'perfcron-check-label' );
		li.append( head, badge( check.status ) );
		if ( check.status !== 'pass' ) {
			if ( check.cause ) {
				li.append( line( text.cause, check.cause ) );
			}
			if ( check.fix ) {
				li.append( line( text.fix, check.fix ) );
			}
			// The line to copy gets its own code block, with nothing after it (#235).
			if ( check.command ) {
				li.append( el( 'p', el( 'code', check.command, 'perfcron-command' ) ) );
			}
			if ( check.learn_more ) {
				li.append( el( 'p', learnMore( check ) ) );
			}
		}
		const more = details( check.details );
		if ( more ) {
			li.append( more );
		}
		return li;
	}

	function show( result ) {
		const overall = format( text.overall, data.statuses[ result.status ] || result.status );
		const list = el( 'ul', null, 'perfcron-checks' );
		list.append( ...( result.checks || [] ).map( item ) );
		results.replaceChildren( el( 'p', el( 'strong', overall ), 'perfcron-diagnosis-overall' ), list );
		state.className = 'perfcron-state';
		state.textContent = '';
		window.wp.a11y.speak( overall );
	}

	function showError( error ) {
		state.className = 'perfcron-state notice notice-error inline';
		state.textContent = format( text.error, ( error && error.message ) || error );
	}

	button.addEventListener( 'click', () => {
		button.disabled = true;
		results.replaceChildren();
		results.setAttribute( 'aria-busy', 'true' );
		state.className = 'perfcron-state';
		state.textContent = text.loading;
		window.wp
			.apiFetch( { path: data.path, method: 'POST' } )
			.then( show )
			.catch( showError )
			.finally( () => {
				// Disabling the button dropped keyboard focus to the page; give it back.
				const refocus = ! document.activeElement || document.activeElement === document.body;
				button.disabled = false;
				results.removeAttribute( 'aria-busy' );
				if ( refocus ) {
					button.focus();
				}
			} );
	} );
} )();
