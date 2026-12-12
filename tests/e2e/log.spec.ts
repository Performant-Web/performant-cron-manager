import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eRuns, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F6 and §9 AdminScreens: the Log tab lists recent cron runs with time, hook, owner,
// duration, peak memory, status and error; filters by status and hook; pages; and has
// loading, empty, unavailable and error states.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }`;
const LOG_SCREEN = `${ SCREEN }&tab=log`;

test.describe( 'Log screen', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
		e2eRuns( 'add' );
	} );

	test.afterAll( () => e2eRuns( 'remove' ) );

	test.beforeEach( () => clearDebugLog() );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'is a tab next to Events, and the Events tab stays the default', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const tabs = page.getByRole( 'navigation', { name: 'Cron Manager screens' } );
		await expect( tabs.getByRole( 'link', { name: 'Events' } ) ).toHaveAttribute( 'aria-current', 'page' );
		await expect( page.locator( '#perfcron-events' ) ).toBeVisible();

		await tabs.getByRole( 'link', { name: 'Log' } ).click();
		await expect( page ).toHaveURL( /tab=log/ );
		await expect( tabs.getByRole( 'link', { name: 'Log' } ) ).toHaveAttribute( 'aria-current', 'page' );
		await expect( page.locator( '#perfcron-log' ) ).toBeVisible();
		await expect( page.locator( '#perfcron-events' ) ).toHaveCount( 0 );
	} );

	test( 'lists runs with time, hook, owner, duration, peak memory, status and error', async ( { admin, page } ) => {
		await admin.visitAdminPage( LOG_SCREEN );
		const failed = page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_log_broken' } );
		await expect( failed ).toBeVisible();

		await expect( failed.locator( 'time' ) ).toHaveAttribute( 'datetime', /^\d{4}-\d{2}-\d{2}T/ );
		await expect( failed.locator( 'td' ).nth( 2 ) ).toHaveText( 'e2e-plugin' );
		await expect( failed.locator( 'td' ).nth( 3 ) ).toHaveText( '1.80 s' );
		await expect( failed.locator( 'td' ).nth( 4 ) ).toHaveText( '4.0 MB' );
		await expect( failed.locator( 'td' ).nth( 5 ) ).toHaveText( 'Failed' );
		await expect( failed.locator( 'td' ).nth( 6 ) ).toHaveText( 'Boom (broken.php:3)' );

		const ok = page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_log_ok' } );
		await expect( ok.locator( 'td' ).nth( 3 ) ).toHaveText( '250 ms' );
		await expect( ok.locator( 'td' ).nth( 5 ) ).toHaveText( 'Succeeded' );
		await expect( ok.locator( 'td' ).nth( 6 ) ).toHaveText( 'None' );

		// Newest first: the failure ran after the success.
		const hooks = await page.locator( '#perfcron-log tbody tr code' ).allTextContents();
		expect( hooks.indexOf( 'perfcron_e2e_log_broken' ) ).toBeLessThan( hooks.indexOf( 'perfcron_e2e_log_ok' ) );
	} );

	test( 'filters by status and searches hooks', async ( { admin, page } ) => {
		await admin.visitAdminPage( LOG_SCREEN );
		const rows = page.locator( '#perfcron-log tbody tr' );
		await expect( rows.filter( { hasText: 'perfcron_e2e_log_ok' } ) ).toBeVisible();

		await page.getByLabel( 'Status' ).selectOption( 'failed' );
		await expect( page.locator( '#perfcron-log tbody tr:not([data-status="failed"])' ) ).toHaveCount( 0 );
		await expect( rows.filter( { hasText: 'perfcron_e2e_log_broken' } ) ).toBeVisible();

		await page.getByLabel( 'Status' ).selectOption( '' );
		await page.getByLabel( 'Search hooks' ).fill( 'E2E_LOG_OK' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toContainText( 'perfcron_e2e_log_ok' );

		await page.getByLabel( 'Search hooks' ).fill( 'no_such_hook_anywhere' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( rows ).toHaveCount( 0 );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No runs match these filters.' );
	} );

	test( 'shows the empty state when no run matches', async ( { admin, page } ) => {
		// Nothing in the database is needed: the route's answer is replaced.
		const logRoute = ( url: URL ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/log' );
		await page.route( logRoute, ( route ) =>
			route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( { available: true, total: 0, page: 1, per_page: 50, pages: 0, runs: [] } ),
			} )
		);
		await admin.visitAdminPage( LOG_SCREEN );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No runs are logged yet.' );
		await expect( page.locator( '#perfcron-log tbody tr' ) ).toHaveCount( 0 );
	} );

	test( 'shows the unavailable state when the log table is missing', async ( { admin, page } ) => {
		const logRoute = ( url: URL ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/log' );
		await page.route( logRoute, ( route ) =>
			route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( { available: false, total: 0, page: 1, per_page: 50, pages: 0, runs: [] } ),
			} )
		);
		await admin.visitAdminPage( LOG_SCREEN );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'Run log unavailable: table missing.' );
	} );

	test( 'shows loading, then an error with a retry when the request fails', async ( { admin, page } ) => {
		let fail = true;
		const logRoute = ( url: URL ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/log' );
		await page.route( logRoute, async ( route ) => {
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

		await admin.visitAdminPage( LOG_SCREEN );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'Loading runs…' );
		await expect( page.getByRole( 'status' ) ).toContainText( 'Could not load the run log: Server went away' );

		fail = false;
		await page.getByRole( 'button', { name: 'Try again' } ).click();
		await expect( page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_log_broken' } ) ).toBeVisible();
	} );

	test( 'has no axe-core violations', async ( { admin, page } ) => {
		await admin.visitAdminPage( LOG_SCREEN );
		await expect( page.locator( '#perfcron-log tbody tr' ).first() ).toBeVisible();

		// axe-core is already in the lockfile (through @wordpress/scripts); no new dependency.
		await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
		const violations = await page.evaluate( async () => {
			// @ts-expect-error axe is injected above.
			const result = await window.axe.run( '.perfcron' );
			return result.violations.map( ( v: { id: string; nodes: unknown[] } ) => `${ v.id } (${ v.nodes.length })` );
		} );
		expect( violations ).toEqual( [] );
	} );
} );
