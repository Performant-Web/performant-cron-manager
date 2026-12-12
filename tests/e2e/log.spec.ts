import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eLogRows, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F6 and §9 Admin UI: the Log screen lists run-log rows newest first, filters by
// hook and status, pages, and has empty, loading and error states.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=log`;
// Plain permalinks put the route in ?rest_route=, encoded; match either form.
const logRoute = ( url: URL ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/log' );

test.describe( 'Log screen', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
		e2eLogRows( 'add' );
	} );

	test.afterAll( () => e2eLogRows( 'remove' ) );

	test.beforeEach( () => clearDebugLog() );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'is a tab next to Events', async ( { admin, page } ) => {
		await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
		const tabs = page.getByRole( 'navigation', { name: 'Cron Manager screens' } );
		await expect( tabs.getByRole( 'link', { name: 'Events' } ) ).toHaveAttribute( 'aria-current', 'page' );

		await tabs.getByRole( 'link', { name: 'Log' } ).click();
		await expect( page ).toHaveURL( /tab=log/ );
		await expect( page.getByRole( 'heading', { level: 2, name: 'Log' } ) ).toBeVisible();
		await expect( tabs.getByRole( 'link', { name: 'Log' } ) ).toHaveAttribute( 'aria-current', 'page' );
	} );

	test( 'lists runs newest first with time, owner, duration, memory, status and error', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = page.locator( '#perfcron-log tbody tr' );
		const failed = rows.filter( { hasText: 'perfcron_e2e_log_failed' } );
		const ok = rows.filter( { hasText: 'perfcron_e2e_log_ok' } );
		await expect( failed ).toBeVisible();

		await expect( failed.locator( 'time' ) ).toHaveText( /^[56] minutes ago$/ );
		await expect( failed.locator( 'td' ).nth( 0 ) ).toContainText( /\d{4}-\d\d-\d\d \d\d:\d\d:\d\d/ );
		await expect( failed.locator( 'td' ).nth( 2 ) ).toHaveText( 'my-plugin' );
		await expect( failed.locator( 'td' ).nth( 3 ) ).toHaveText( '1.5 s' );
		await expect( failed.locator( 'td' ).nth( 4 ) ).toHaveText( '2 MB' );
		await expect( failed.locator( 'td' ).nth( 5 ) ).toHaveText( 'Failed' );
		await expect( failed.locator( 'td' ).nth( 6 ) ).toHaveText( 'Boom (e2e.php:7)' );

		await expect( ok.locator( 'td' ).nth( 2 ) ).toHaveText( 'WordPress core' );
		await expect( ok.locator( 'td' ).nth( 3 ) ).toHaveText( '12 ms' );
		await expect( ok.locator( 'td' ).nth( 4 ) ).toHaveText( '40 MB' );
		await expect( ok.locator( 'td' ).nth( 5 ) ).toHaveText( 'Completed' );
		await expect( ok.locator( 'td' ).nth( 6 ) ).toHaveText( 'None' );

		// Newest first: the failed run started 5 minutes after the other one.
		const hooks = await rows.locator( 'code' ).allTextContents();
		expect( hooks.indexOf( 'perfcron_e2e_log_failed' ) ).toBeLessThan( hooks.indexOf( 'perfcron_e2e_log_ok' ) );
	} );

	test( 'filters by hook and status', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = page.locator( '#perfcron-log tbody tr' );
		await expect( rows.filter( { hasText: 'perfcron_e2e_log_ok' } ) ).toBeVisible();

		await page.getByLabel( 'Status' ).selectOption( 'failed' );
		// Retrying assertions: the table reloads after the filter changes.
		await expect( page.locator( '#perfcron-log tbody tr:not([data-status="failed"])' ) ).toHaveCount( 0 );
		await expect( rows.filter( { hasText: 'perfcron_e2e_log_failed' } ) ).toBeVisible();

		await page.getByLabel( 'Status' ).selectOption( '' );
		await page.getByLabel( 'Hook' ).selectOption( 'perfcron_e2e_log_ok' );
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toContainText( 'perfcron_e2e_log_ok' );
		await expect( page.getByRole( 'status' ) ).toHaveText( '1 run' );

		await page.getByLabel( 'Status' ).selectOption( 'failed' );
		await expect( rows ).toHaveCount( 0 );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No runs match these filters.' );
	} );

	test( 'pages through the log', async ( { admin, page } ) => {
		// The screen asks for 50 rows a page; ask for 1 instead, so the fixture's two rows make two pages.
		await page.route( logRoute, ( route ) => route.continue( { url: route.request().url().replace( /per_page(=|%3D)50/, 'per_page$11' ) } ) );
		await admin.visitAdminPage( SCREEN );
		const pager = page.getByRole( 'navigation', { name: 'Log pages' } );
		await expect( pager ).toContainText( /Page 1 of \d+/ );
		await expect( pager.getByRole( 'button', { name: 'Previous page' } ) ).toBeDisabled();
		await pager.getByRole( 'button', { name: 'Next page' } ).click();
		await expect( pager ).toContainText( /Page 2 of \d+/ );
		await expect( page.locator( '#perfcron-log tbody tr' ) ).toHaveCount( 1 );
	} );

	test( 'shows the empty state when nothing is logged', async ( { admin, page } ) => {
		// The tests site runs cron as it is visited, so its log is rarely empty: answer for the route.
		await page.route( logRoute, ( route ) =>
			route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( { total: 0, page: 1, per_page: 50, pages: 0, rows: [] } ),
			} )
		);
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No runs are logged yet. Hooks appear here after cron next runs them.' );
		await expect( page.locator( '#perfcron-log tbody tr' ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'navigation', { name: 'Log pages' } ) ).toBeHidden();
	} );

	test( 'shows loading, then an error with a retry when the request fails', async ( { admin, page } ) => {
		let fail = true;
		await page.route( logRoute, async ( route ) => {
			if ( ! fail ) {
				return route.continue();
			}
			await new Promise( ( resolve ) => setTimeout( resolve, 500 ) );
			return route.fulfill( {
				status: 500,
				contentType: 'application/json',
				body: JSON.stringify( { code: 'perfcron_log_unavailable', message: 'Run log unavailable: table missing.', data: { status: 500 } } ),
			} );
		} );

		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'Loading the log…' );
		await expect( page.getByRole( 'status' ) ).toContainText( 'Could not load the log: Run log unavailable: table missing.' );

		fail = false;
		await page.getByRole( 'button', { name: 'Try again' } ).click();
		await expect( page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_log_ok' } ) ).toBeVisible();
	} );

	test( 'has no axe-core violations', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await expect( page.locator( '#perfcron-log tbody tr' ).first() ).toBeVisible();

		await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
		const violations = await page.evaluate( async () => {
			// @ts-expect-error axe is injected above.
			const result = await window.axe.run( '.perfcron' );
			return result.violations.map( ( v: { id: string; nodes: unknown[] } ) => `${ v.id } (${ v.nodes.length })` );
		} );
		expect( violations ).toEqual( [] );
	} );
} );
