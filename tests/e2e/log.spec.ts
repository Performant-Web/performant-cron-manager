import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eLog, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F6 and §9 Admin UI: the Log tab lists run-log rows newest first, filters by hook and
// status, pages, and has empty, loading and error states.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=log`;

test.describe( 'Log screen', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => {
		clearDebugLog();
		e2eLog( 'add' );
	} );

	test.afterAll( () => e2eLog( 'remove' ) );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'is a tab next to Events', async ( { admin, page } ) => {
		await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
		const tabs = page.getByRole( 'navigation', { name: 'Cron Manager screens' } );
		await expect( tabs.getByRole( 'link', { name: 'Events' } ) ).toHaveAttribute( 'aria-current', 'page' );

		await tabs.getByRole( 'link', { name: 'Log' } ).click();
		await expect( page ).toHaveURL( /tab=log/ );
		await expect( tabs.getByRole( 'link', { name: 'Log' } ) ).toHaveAttribute( 'aria-current', 'page' );
		await expect( page.getByRole( 'heading', { name: 'Log', level: 2 } ) ).toBeVisible();
	} );

	test( 'lists runs newest first with time, owner, duration, memory, status and error', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = page.locator( '#perfcron-log tbody tr' );
		await expect( rows ).toHaveCount( 50 );
		await expect( page.getByRole( 'status' ) ).toHaveText( '62 runs' );

		const failed = rows.first();
		await expect( failed ).toContainText( 'perfcron_e2e_log_failed' );
		const cells = failed.locator( 'td' );
		await expect( cells.nth( 0 ).locator( 'time' ) ).toHaveText( /ago$/ );
		await expect( cells.nth( 0 ).locator( '.perfcron-muted' ) ).toHaveText( /^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d / );
		await expect( cells.nth( 2 ) ).toHaveText( 'e2e-plugin' );
		await expect( cells.nth( 3 ) ).toHaveText( '1.5 s' );
		await expect( cells.nth( 4 ) ).toHaveText( '20 MB' );
		await expect( cells.nth( 5 ) ).toHaveText( 'Failed' );
		await expect( cells.nth( 6 ) ).toHaveText( 'Something broke (thing.php:12)' );

		const ok = rows.nth( 1 );
		await expect( ok ).toContainText( 'perfcron_e2e_log_ok' );
		await expect( ok.locator( 'td' ).nth( 3 ) ).toHaveText( '250 ms' );
		await expect( ok.locator( 'td' ).nth( 5 ) ).toHaveText( 'Succeeded' );
		await expect( ok.locator( 'td' ).nth( 6 ) ).toHaveText( 'None' );
	} );

	test( 'filters by hook and status', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = page.locator( '#perfcron-log tbody tr' );
		await expect( rows ).toHaveCount( 50 );

		await page.getByLabel( 'Status' ).selectOption( 'failed' );
		// Retrying assertions: the table reloads after the filter changes.
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toContainText( 'perfcron_e2e_log_failed' );

		await page.getByLabel( 'Status' ).selectOption( '' );
		await page.getByLabel( 'Hook' ).selectOption( 'perfcron_e2e_log_ok' );
		await expect( rows ).toHaveCount( 1 );
		await expect( page.getByRole( 'status' ) ).toHaveText( '1 run' );

		await page.getByLabel( 'Status' ).selectOption( 'failed' );
		await expect( rows ).toHaveCount( 0 );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No runs match these filters.' );
	} );

	test( 'pages through the log', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const pager = page.getByRole( 'navigation', { name: 'Log pages' } );
		await expect( pager ).toContainText( 'Page 1 of 2' );
		await expect( pager.getByRole( 'button', { name: 'Previous page' } ) ).toBeDisabled();

		await pager.getByRole( 'button', { name: 'Next page' } ).click();
		await expect( pager ).toContainText( 'Page 2 of 2' );
		await expect( page.locator( '#perfcron-log tbody tr' ) ).toHaveCount( 12 );
		await expect( pager.getByRole( 'button', { name: 'Next page' } ) ).toBeDisabled();
	} );

	test( 'shows the empty state when nothing has run', async ( { admin, page } ) => {
		e2eLog( 'empty' );
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No runs logged yet. Each time WP-Cron runs a due event, it appears here.' );
		await expect( page.locator( '#perfcron-log tbody tr' ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'navigation', { name: 'Log pages' } ) ).toBeHidden();
	} );

	test( 'shows loading, then an error with a retry when the request fails', async ( { admin, page } ) => {
		let fail = true;
		// Plain permalinks put the route in ?rest_route=, encoded; match either form.
		const logRoute = ( url: URL ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/log' );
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
		await expect( page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_log_failed' } ) ).toBeVisible();
	} );

	test( 'has no axe-core violations', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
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
