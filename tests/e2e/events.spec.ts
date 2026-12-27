import { readFileSync } from 'fs';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eEvents, e2eLastRun, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F2 and §9 Admin UI: the Events screen lists events with owner and status,
// filters by owner and status, searches hooks, and has empty, loading and error states.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=events`;

test.describe( 'Events screen', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
		e2eEvents( 'add' );
	} );

	test.afterAll( () => e2eEvents( 'remove' ) );

	test.beforeEach( () => clearDebugLog() );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'is one submenu under Tools', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'index.php' );
		const links = page.locator( '#menu-tools a', { hasText: 'Cron Manager' } );
		await expect( links ).toHaveCount( 1 );
		await expect( page.locator( '#adminmenu > li > a', { hasText: 'Cron Manager' } ) ).toHaveCount( 0 );
	} );

	test( 'lists events with owner, recurrence, next run, arguments and status', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const orphan = page.locator( '#perfcron-events tbody tr', { hasText: 'perfcron_e2e_orphan' } );
		await expect( orphan ).toBeVisible();

		await expect( orphan.locator( 'td' ).nth( 1 ) ).toHaveText( 'Handler not seen on this request' );
		await expect( orphan.locator( 'td' ).nth( 2 ) ).toHaveText( 'Once' );
		await expect( orphan.locator( 'time' ) ).toHaveText( /^in / );
		await expect( orphan.locator( 'td' ).nth( 5 ) ).toHaveText( 'Handler not seen' );

		// Arguments start collapsed.
		const args = orphan.locator( 'details' );
		await expect( args.locator( 'summary' ) ).toHaveText( '2 arguments' );
		await expect( args.locator( 'pre' ) ).toBeHidden();
		await args.locator( 'summary' ).click();
		await expect( args.locator( 'pre' ) ).toContainText( '"nested": 1' );

		const plain = page.locator( '#perfcron-events tbody tr', { hasText: 'perfcron_e2e_plain' } );
		await expect( plain.locator( 'td' ).nth( 2 ) ).toHaveText( 'Once Daily' );
		await expect( plain.locator( 'td' ).nth( 4 ) ).toHaveText( 'None' );
	} );

	test( 'filters by status and owner, and searches hooks', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = page.locator( '#perfcron-events tbody tr' );
		await expect( rows.filter( { hasText: 'perfcron_e2e_orphan' } ) ).toBeVisible();

		await page.getByLabel( 'Status' ).selectOption( 'orphaned' );
		// Retrying assertions: the table reloads after the filter changes, so reading the
		// rows once could see the old list.
		await expect( page.locator( '#perfcron-events tbody tr:not([data-status="orphaned"])' ) ).toHaveCount( 0 );
		await expect( rows.filter( { hasText: 'perfcron_e2e_orphan' } ) ).toBeVisible();

		await page.getByLabel( 'Status' ).selectOption( '' );
		await page.getByLabel( 'Owner' ).selectOption( 'core' );
		await expect( rows.filter( { hasText: 'perfcron_e2e_orphan' } ) ).toHaveCount( 0 );
		await expect( rows.filter( { hasText: 'WordPress core' } ).first() ).toBeVisible();

		await page.getByLabel( 'Owner' ).selectOption( '' );
		await page.getByLabel( 'Search hooks' ).fill( 'e2e_pla' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toContainText( 'perfcron_e2e_plain' );

		await page.getByLabel( 'Search hooks' ).fill( 'no_such_hook_anywhere' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( rows ).toHaveCount( 0 );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No events match these filters.' );
	} );

	// #233: the Owner filter offers each plugin with events, and search covers the owner's name.
	test( 'filters by one plugin, and finds a plugin\'s events by its name', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = page.locator( '#perfcron-events tbody tr' );
		const owner = page.getByLabel( 'Owner' );
		const ours = owner.locator( 'optgroup[label="Plugins"] option[value="plugin:performant-cron-manager"]' );
		await expect( ours ).toHaveText( /^Plugin: Performant Cron Manager \(\d+\)$/ );

		await owner.selectOption( 'plugin:performant-cron-manager' );
		await expect( rows.filter( { hasText: 'perfcron_prune_log' } ) ).toBeVisible();
		await expect( rows.filter( { hasNotText: 'Plugin: Performant Cron Manager' } ) ).toHaveCount( 0 );
		await expect( rows.filter( { hasText: 'wp_version_check' } ) ).toHaveCount( 0 );
		await expect( owner ).toHaveValue( 'plugin:performant-cron-manager' );

		await owner.selectOption( '' );
		await page.getByLabel( 'Search hooks' ).fill( 'performant cron' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( rows.filter( { hasText: 'perfcron_check_stopped' } ) ).toBeVisible();
		await expect( rows.filter( { hasNotText: 'Plugin: Performant Cron Manager' } ) ).toHaveCount( 0 );
	} );

	// #226: a core hook a plugin also hooks stays core's, so it keeps the core confirmation.
	test( 'a core event another plugin also hooks is core, with the other owner as "Also"', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await page.getByLabel( 'Owner' ).selectOption( 'core' );
		const row = page.locator( '#perfcron-events tbody tr', { hasText: 'wp_scheduled_delete' } );
		const owner = row.locator( 'td' ).nth( 1 );
		await expect( owner ).toContainText( 'WordPress core' );
		await expect( owner.locator( '.perfcron-muted' ) ).toHaveText( 'Also: Must-use plugin: perfcron-e2e-events.php' );

		await row.getByRole( 'button', { name: 'Pause' } ).click();
		const dialog = page.getByRole( 'dialog' );
		await expect( dialog ).toContainText( 'This event belongs to WordPress core.' );
		await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( dialog ).toHaveCount( 0 );
		await expect( row ).not.toHaveAttribute( 'data-status', 'paused' );
	} );

	test( 'shows loading, then an error with a retry when the request fails', async ( { admin, page } ) => {
		let fail = true;
		// Plain permalinks put the route in ?rest_route=, encoded; match either form.
		const eventsRoute = ( url: URL ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/events' );
		await page.route( eventsRoute, async ( route ) => {
			if ( ! fail ) {
				return route.continue();
			}
			await new Promise( ( resolve ) => setTimeout( resolve, 500 ) );
			return route.fulfill( {
				status: 500,
				contentType: 'application/json',
				body: JSON.stringify( { code: 'boom', message: 'Server went away', data: { status: 500 } } ),
			} );
		} );

		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'Loading events…' );
		await expect( page.getByRole( 'status' ) ).toContainText( 'Could not load events: Server went away' );

		fail = false;
		await page.getByRole( 'button', { name: 'Try again' } ).click();
		await expect( page.locator( '#perfcron-events tbody tr', { hasText: 'perfcron_e2e_orphan' } ) ).toBeVisible();
	} );

	test( 'the error state links to Copy diagnostics, by keyboard too, with no axe-core violations', async ( { admin, page } ) => {
		const eventsRoute = ( url: URL ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/events' );
		await page.route( eventsRoute, ( route ) =>
			route.fulfill( {
				status: 500,
				contentType: 'application/json',
				body: JSON.stringify( { code: 'boom', message: 'Server went away', data: { status: 500 } } ),
			} )
		);

		await admin.visitAdminPage( SCREEN );
		const state = page.locator( '#perfcron-events-state' );
		await expect( state ).toContainText( 'Could not load events: Server went away' );
		const retry = state.getByRole( 'button', { name: 'Try again' } );
		const link = state.getByRole( 'link', { name: 'Copy diagnostics' } );
		await expect( link ).toHaveAttribute( 'href', /tools\.php\?page=performant-cron-manager&tab=diagnosis#perfcron-diagnostics$/ );

		await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
		const violations = await page.evaluate( async () => {
			// @ts-expect-error axe is injected above.
			const result = await window.axe.run( '.perfcron' );
			return result.violations.map( ( v: { id: string; nodes: unknown[] } ) => `${ v.id } (${ v.nodes.length })` );
		} );
		expect( violations ).toEqual( [] );

		await retry.focus();
		await expect( retry ).toBeFocused();
		await page.keyboard.press( 'Tab' );
		await expect( link ).toBeFocused();
		await page.keyboard.press( 'Enter' );

		await expect( page ).toHaveURL( /tab=diagnosis#perfcron-diagnostics$/ );
		await expect( page.locator( '#perfcron-diagnostics' ) ).toBeInViewport();
	} );

	test( 'at 390 px the table stacks: no horizontal overflow, and every cell has its column label', async ( { admin, page } ) => {
		await page.setViewportSize( { width: 390, height: 844 } );
		await admin.visitAdminPage( SCREEN );
		const orphan = page.locator( '#perfcron-events tbody tr', { hasText: 'perfcron_e2e_orphan' } );
		await expect( orphan ).toBeVisible();
		const overflow = await page.evaluate( () => document.documentElement.scrollWidth > document.documentElement.clientWidth );
		expect( overflow ).toBe( false );
		expect( await orphan.locator( 'td:not([data-colname])' ).count() ).toBe( 0 );
		await expect( orphan.locator( 'td' ).nth( 1 ) ).toHaveAttribute( 'data-colname', /.+/ );
	} );

	test( 'has no axe-core violations', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await expect( page.locator( '#perfcron-events tbody tr' ).first() ).toBeVisible();
		await page.locator( '#perfcron-events details summary' ).first().click();

		// axe-core is already in the lockfile (through @wordpress/scripts); no new dependency.
		await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
		const violations = await page.evaluate( async () => {
			// @ts-expect-error axe is injected above.
			const result = await window.axe.run( '.perfcron' );
			return result.violations.map( ( v: { id: string; nodes: unknown[] } ) => `${ v.id } (${ v.nodes.length })` );
		} );
		expect( violations ).toEqual( [] );
	} );

	test( 'shows each event\'s last run: Failed with the error\'s first line, or a dash (#234)', async ( { admin, page } ) => {
		e2eLastRun( 'add' );
		try {
			await admin.visitAdminPage( SCREEN );
			await expect( page.getByRole( 'columnheader', { name: 'Last run' } ) ).toBeVisible();
			const failed = page.locator( '#perfcron-events tbody tr', { hasText: 'perfcron_e2e_last_failed' } ).locator( 'td' ).nth( 6 );
			await expect( failed ).toContainText( 'Failed' );
			await expect( failed ).toContainText( 'Uncaught Exception: e2e boom (thing.php:12)' );
			await expect( failed ).not.toContainText( 'Stack trace' );
			await expect( failed.locator( '.dashicons-warning' ) ).toHaveCount( 1 );

			const never = page.locator( '#perfcron-events tbody tr', { hasText: 'perfcron_e2e_orphan' } ).locator( 'td' ).nth( 6 );
			await expect( never ).toContainText( '—' );
		} finally {
			e2eLastRun( 'remove' );
		}
	} );
	test( 'Export CSV downloads only the events the search shows (F11)', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await page.locator( '#perfcron-search' ).fill( 'perfcron_e2e_orphan' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( page.locator( '#perfcron-events tbody tr', { hasText: 'perfcron_e2e_orphan' } ).first() ).toBeVisible();
		const exportLink = page.getByRole( 'link', { name: 'Export CSV' } );
		await expect( exportLink ).toHaveAttribute( 'href', /[?&]search=perfcron_e2e_orphan(&|$)/ );

		const [ download ] = await Promise.all( [ page.waitForEvent( 'download' ), exportLink.click() ] );
		expect( download.suggestedFilename() ).toMatch( /^cron-events-\d{4}-\d\d-\d\d\.csv$/ );
		const lines = readFileSync( ( await download.path() ) as string, 'utf8' ).replace( /^\uFEFF/, '' ).split( '\n' ).filter( Boolean );
		expect( lines[ 0 ] ).toBe( 'Hook,Owner,Also,Recurrence,"Next run",Arguments,Status,"Last run","Last error"' );
		expect( lines.length ).toBeGreaterThan( 1 );
		lines.slice( 1 ).forEach( ( line ) => expect( line ).toContain( 'perfcron_e2e_orphan' ) );
	} );

} );
