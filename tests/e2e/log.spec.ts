import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eLogRows, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F6 and §9 Admin UI: the Log tab lists run-log rows newest first, filters by hook and
// status, pages, and has loading, empty and error states.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=log`;
const rowsOf = ( page: import( '@playwright/test' ).Page ) => page.locator( '#perfcron-log tbody tr' );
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
		await expect( page.getByRole( 'link', { name: 'Events' } ) ).toHaveAttribute( 'aria-current', 'page' );
		await page.getByRole( 'link', { name: 'Log' } ).click();
		await expect( page.getByRole( 'link', { name: 'Log' } ) ).toHaveAttribute( 'aria-current', 'page' );
		await expect( page.locator( '#perfcron-log' ) ).toBeVisible();
		await expect( page.locator( '#perfcron-events' ) ).toHaveCount( 0 );
	} );

	test( 'renders rows with time, hook, owner, duration, memory, status and error', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const failed = rowsOf( page ).filter( { hasText: 'perfcron_e2e_log_fail' } );
		await expect( failed ).toBeVisible();
		await expect( failed.locator( 'td' ).nth( 0 ).locator( 'time' ) ).toHaveText( /^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d \S+$/ );
		await expect( failed.locator( 'td' ).nth( 2 ) ).toHaveText( 'other-plugin' );
		await expect( failed.locator( 'td' ).nth( 3 ) ).toHaveText( '2.5 s' );
		await expect( failed.locator( 'td' ).nth( 4 ) ).toHaveText( '20.0 MB' );
		await expect( failed.locator( 'td' ).nth( 5 ) ).toHaveText( 'Failed' );
		await expect( failed.locator( 'td' ).nth( 6 ) ).toContainText( 'Boom in /var/www/x.php:3' );

		const ok = rowsOf( page ).filter( { hasText: 'perfcron_e2e_log_ok' } );
		await expect( ok.locator( 'td' ).nth( 3 ) ).toHaveText( '42 ms' );
		await expect( ok.locator( 'td' ).nth( 4 ) ).toHaveText( '2.0 MB' );
		await expect( ok.locator( 'td' ).nth( 6 ) ).toHaveText( 'None' );

		// Newest first.
		const times = await rowsOf( page ).locator( 'time' ).evaluateAll( ( nodes ) => nodes.map( ( n ) => ( n as HTMLTimeElement ).dateTime ) );
		expect( [ ...times ].sort().reverse() ).toEqual( times );
	} );

	test( 'filters by status and by hook, and shows the empty state', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await expect( rowsOf( page ).filter( { hasText: 'perfcron_e2e_log_ok' } ) ).toBeVisible();

		await page.getByLabel( 'Status' ).selectOption( 'failed' );
		await expect( page.locator( '#perfcron-log tbody tr:not([data-status="failed"])' ) ).toHaveCount( 0 );
		await expect( rowsOf( page ).filter( { hasText: 'perfcron_e2e_log_fail' } ) ).toBeVisible();

		await page.getByLabel( 'Status' ).selectOption( '' );
		await page.getByLabel( 'Hook' ).fill( 'e2e_log_o' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( rowsOf( page ) ).toHaveCount( 1 );
		await expect( rowsOf( page ).first() ).toContainText( 'perfcron_e2e_log_ok' );

		await page.getByLabel( 'Hook' ).fill( 'no_such_hook_anywhere' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( rowsOf( page ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No runs match these filters.' );
	} );

	test( 'pages through the rows', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await page.getByLabel( 'Hook' ).fill( 'perfcron_e2e_page' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( page.getByRole( 'status' ) ).toHaveText( '60 runs' );
		await expect( rowsOf( page ) ).toHaveCount( 50 );
		await expect( page.getByText( 'Page 1 of 2' ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Previous page' } ) ).toBeDisabled();

		await page.getByRole( 'button', { name: 'Next page' } ).click();
		await expect( rowsOf( page ) ).toHaveCount( 10 );
		await expect( page.getByText( 'Page 2 of 2' ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Next page' } ) ).toBeDisabled();
	} );

	test( 'shows the empty state when nothing has run', async ( { admin, page } ) => {
		await page.route( logRoute, ( route ) =>
			route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( { available: true, total: 0, page: 1, per_page: 50, pages: 0, rows: [] } ),
			} )
		);
		await admin.visitAdminPage( SCREEN );
		await expect( rowsOf( page ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'status' ) ).toContainText( 'Nothing has run yet' );
	} );

	test( 'says so when the log table is missing', async ( { admin, page } ) => {
		await page.route( logRoute, ( route ) =>
			route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( { available: false, total: 0, page: 1, per_page: 50, pages: 0, rows: [] } ),
			} )
		);
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'Run log unavailable: table missing.' );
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
				body: JSON.stringify( { code: 'boom', message: 'Server went away', data: { status: 500 } } ),
			} );
		} );

		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'Loading the run log…' );
		await expect( page.getByRole( 'status' ) ).toContainText( 'Could not load the run log: Server went away' );

		fail = false;
		await page.getByRole( 'button', { name: 'Try again' } ).click();
		await expect( rowsOf( page ).filter( { hasText: 'perfcron_e2e_log_ok' } ) ).toBeVisible();
	} );

	test( 'has no axe-core violations', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await expect( rowsOf( page ).first() ).toBeVisible();
		await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
		const violations = await page.evaluate( async () => {
			// @ts-expect-error axe is injected above.
			const result = await window.axe.run( '.perfcron' );
			return result.violations.map( ( v: { id: string; nodes: unknown[] } ) => `${ v.id } (${ v.nodes.length })` );
		} );
		expect( violations ).toEqual( [] );
	} );
} );
