import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eRuns, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F6 and §9 Admin UI: the Log tab lists recent runs, newest first, filters by hook and
// status, and has empty, loading and error states.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=log`;
const logRoute = ( url: URL ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/log' );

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

	test( 'is a tab next to Events', async ( { admin, page } ) => {
		await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
		await page.getByRole( 'link', { name: 'Log', exact: true } ).click();
		await expect( page ).toHaveURL( /tab=log/ );
		await expect( page.getByRole( 'link', { name: 'Log', exact: true } ) ).toHaveAttribute( 'aria-current', 'page' );
		await expect( page.getByRole( 'heading', { name: 'Log', level: 2 } ) ).toBeVisible();
	} );

	test( 'lists runs newest first with time, owner, duration, memory, status and error', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = page.locator( '#perfcron-log tbody tr' ).filter( { hasText: 'perfcron_e2e_log_' } );
		await expect( rows ).toHaveCount( 2 );

		const failed = rows.nth( 0 );
		await expect( failed ).toContainText( 'perfcron_e2e_log_failed' );
		await expect( failed.locator( 'time' ) ).toHaveAttribute( 'datetime', /T.*\+00:00$/ );
		await expect( failed.locator( 'td' ).nth( 0 ) ).toContainText( 'ago' );
		await expect( failed.locator( 'td' ).nth( 2 ) ).toHaveText( 'my-plugin' );
		await expect( failed.locator( 'td' ).nth( 3 ) ).toHaveText( '2.50 s' );
		await expect( failed.locator( 'td' ).nth( 4 ) ).toHaveText( '30.0 MB' );
		await expect( failed.locator( 'td' ).nth( 5 ) ).toHaveText( 'Failed' );
		await expect( failed.locator( 'td' ).nth( 6 ) ).toHaveText( 'Boom (my-plugin.php:12)' );

		const ok = rows.nth( 1 );
		await expect( ok ).toContainText( 'perfcron_e2e_log_ok' );
		await expect( ok.locator( 'td' ).nth( 2 ) ).toHaveText( 'WordPress core' );
		await expect( ok.locator( 'td' ).nth( 3 ) ).toHaveText( '42 ms' );
		await expect( ok.locator( 'td' ).nth( 5 ) ).toHaveText( 'Succeeded' );
		await expect( ok.locator( 'td' ).nth( 6 ) ).toHaveText( 'None' );
	} );

	test( 'filters by hook and status, and says when nothing matches', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = page.locator( '#perfcron-log tbody tr' );
		await expect( rows.filter( { hasText: 'perfcron_e2e_log_ok' } ) ).toBeVisible();

		await page.getByLabel( 'Hook' ).selectOption( 'perfcron_e2e_log_ok' );
		// Retrying assertions: the table reloads after the filter changes.
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toContainText( 'perfcron_e2e_log_ok' );
		await expect( page.getByRole( 'status' ) ).toHaveText( '1 run' );

		await page.getByLabel( 'Status' ).selectOption( 'failed' );
		await expect( rows ).toHaveCount( 0 );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No runs match these filters.' );

		await page.getByLabel( 'Hook' ).selectOption( '' );
		await expect( page.locator( '#perfcron-log tbody tr:not([data-status="failed"])' ) ).toHaveCount( 0 );
		await expect( rows.filter( { hasText: 'perfcron_e2e_log_failed' } ) ).toBeVisible();
	} );

	test( 'shows the empty state when nothing is logged', async ( { admin, page } ) => {
		await page.route( logRoute, ( route ) =>
			route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( { total: 0, page: 1, per_page: 50, pages: 0, runs: [] } ),
			} )
		);
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No runs logged yet. Runs appear here after the next cron request.' );
		await expect( page.locator( '#perfcron-log tbody tr' ) ).toHaveCount( 0 );
	} );

	test( 'shows loading, then an error with a retry when the request fails', async ( { admin, page } ) => {
		let fail = true;
		await page.route( logRoute, async ( route ) => {
			if ( ! fail ) {
				return route.continue();
			}
			await new Promise( ( resolve ) => setTimeout( resolve, 500 ) );
			return route.fulfill( {
				status: 503,
				contentType: 'application/json',
				body: JSON.stringify( { code: 'perfcron_log_missing', message: 'Run log unavailable: table missing.', data: { status: 503 } } ),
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
