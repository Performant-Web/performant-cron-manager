/**
 * Missed scheduled posts (SPEC §8 F7), on the Overview after the status header: shown only when GET /missed finds any.
 * Publish now first lists the posts in a confirmation (they go live), then POSTs their ids.
 * Plain JS on purpose (AGENTS.md): no build step. Text comes translated from MissedScreen::screen_data().
 */
( function () {
	'use strict';

	const data = window.perfcronMissed;
	const helpers = window.perfcronTable;
	const section = document.getElementById( 'perfcron-missed' );
	const state = document.getElementById( 'perfcron-missed-state' );
	const table = document.getElementById( 'perfcron-missed-posts' );
	const confirmBox = document.getElementById( 'perfcron-missed-confirm' );
	const publish = document.getElementById( 'perfcron-missed-publish' );
	if ( ! data || ! helpers || ! section || ! state || ! table || ! confirmBox || ! publish ) {
		return;
	}
	const { el, format, timeCell, labelCells } = helpers;
	const text = data.text;
	const body = table.querySelector( 'tbody' );
	let posts = [];
	let outcome = [];

	function number( value ) {
		return Number( value ).toLocaleString( document.documentElement.lang || undefined );
	}

	function titleCell( post ) {
		if ( ! post.edit_link ) {
			return el( 'td', post.title );
		}
		const link = el( 'a', post.title );
		link.href = post.edit_link;
		return el( 'td', link );
	}

	function row( post ) {
		const tr = el( 'tr' );
		tr.dataset.id = post.id;
		tr.append( titleCell( post ), el( 'td', post.post_type_label ), timeCell( post.scheduled, post.scheduled_relative, post.scheduled_local ) );
		return tr;
	}

	function summary( result ) {
		const total = Number( result.total );
		let line = total === 1 ? text.one : format( text.count, number( total ) );
		if ( total > posts.length ) {
			line += ' ' + format( text.showing, number( posts.length ), number( total ) );
		}
		return line;
	}

	// The outcome of the last publish stays above the list, so it isn't lost when the list reloads.
	function showState( message, isError ) {
		state.className = 'perfcron-state' + ( isError ? ' notice notice-error inline' : '' );
		state.replaceChildren( ...outcome.flatMap( ( line ) => [ line, el( 'br' ) ] ), message );
	}

	function showError( message ) {
		const retry = el( 'button', text.retry, 'button-link' );
		retry.type = 'button';
		retry.addEventListener( 'click', load );
		section.hidden = false;
		showState( message, true );
		state.append( ' ', retry );
	}

	function show( result ) {
		posts = result.posts || [];
		body.replaceChildren( ...posts.map( row ) );
		labelCells( table );
		table.hidden = posts.length === 0;
		publish.hidden = posts.length === 0;
		section.hidden = posts.length === 0 && outcome.length === 0;
		showState( posts.length ? summary( result ) : '', false );
	}

	function load() {
		table.setAttribute( 'aria-busy', 'true' );
		return window.wp
			.apiFetch( { path: data.path } )
			.then( show )
			.catch( ( error ) => showError( format( text.error, ( error && error.message ) || error ) ) )
			.finally( () => table.removeAttribute( 'aria-busy' ) );
	}

	function closeConfirm() {
		confirmBox.hidden = true;
		confirmBox.replaceChildren();
		publish.disabled = false;
	}

	function report( result ) {
		const done = result.published || [];
		const titles = new Map( posts.map( ( post ) => [ post.id, post.title ] ) );
		outcome = [ done.length === 1 ? text.publishedOne : format( text.published, number( done.length ) ) ];
		( result.skipped || [] ).forEach( ( skip ) => outcome.push( format( text.skipped, titles.get( skip.id ) || '#' + skip.id, skip.reason ) ) );
	}

	function publishPosts() {
		const ids = posts.map( ( post ) => post.id );
		closeConfirm();
		publish.disabled = true;
		outcome = [];
		showState( text.publishing, false );
		window.wp
			.apiFetch( { path: data.publishPath, method: 'POST', data: { ids } } )
			.then( ( result ) => {
				report( result );
				return load();
			} )
			.catch( ( error ) => showState( format( text.failed, ( error && error.message ) || error ), true ) )
			.finally( () => {
				publish.disabled = false;
			} );
	}

	function button( label, className, onClick ) {
		const node = el( 'button', label, className );
		node.type = 'button';
		node.addEventListener( 'click', onClick );
		return node;
	}

	function askConfirm() {
		const list = el( 'ul' );
		list.append( ...posts.map( ( post ) => el( 'li', post.title ) ) );
		const yes = button( text.confirmYes, 'button button-primary', publishPosts );
		const no = button( text.cancel, 'button', () => {
			closeConfirm();
			publish.focus();
		} );
		const heading = el( 'p', text.confirm );
		heading.id = 'perfcron-missed-confirm-text';
		confirmBox.setAttribute( 'role', 'group' );
		confirmBox.setAttribute( 'aria-labelledby', heading.id );
		const actions = el( 'p' );
		actions.append( yes, ' ', no );
		confirmBox.replaceChildren( heading, list, actions );
		confirmBox.hidden = false;
		publish.disabled = true;
		yes.focus();
	}

	publish.addEventListener( 'click', askConfirm );
	load();
} )();
