import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eLog, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F6 and §9 Admin UI: the Log tab lists recent cron runs with time, hook, owner,
// duration, peak memory, status and error, filters by hook and status, pages, and has
// loading, empty and error states.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=log`;

test.describe( 'Log screen', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
		e2eLog( 'add' );
	} );

	test.afterAll( () => e2eLog( 'remove' ) );

	test.beforeEach( () => clearDebugLog() );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'is a tab next to Events on the same Tools screen', async ( { admin, page } ) => {
		await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
		await page.getByRole( 'link', { name: 'Log', exact: true } ).click();
		await expect( page ).toHaveURL( /tab=log/ );
		await expect( page.getByRole( 'heading', { name: 'Run log' } ) ).toBeVisible();
		await page.getByRole( 'link', { name: 'Events', exact: true } ).click();
		await expect( page.locator( '#perfcron-events' ) ).toBeVisible();
	} );

	test( 'lists runs with time, hook, owner, duration, memory, status and error', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const failed = page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_broken' } );
		await expect( failed ).toBeVisible();

		await expect( failed.locator( 'td' ).nth( 1 ) ).toHaveText( 'perfcron_e2e_broken' );
		await expect( failed.locator( 'td' ).nth( 2 ) ).toHaveText( 'e2e-plugin' );
		await expect( failed.locator( 'td' ).nth( 3 ) ).toHaveText( '1.5 s' );
		await expect( failed.locator( 'td' ).nth( 4 ) ).toHaveText( '4.0 MB' );
		await expect( failed.locator( 'td' ).nth( 5 ) ).toHaveText( 'Failed' );
		await expect( failed.locator( 'td' ).nth( 6 ) ).toContainText( 'Call to undefined function broken() (broken.php:7)' );
		// The time keeps its UTC instant for machines; the visible text is in the site's timezone.
		await expect( failed.locator( 'time' ) ).toHaveAttribute( 'datetime', /^\d{4}-\d{2}-\d{2}T/ );

		const fine = page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_fine' } );
		await expect( fine.locator( 'td' ).nth( 3 ) ).toHaveText( '12 ms' );
		await expect( fine.locator( 'td' ).nth( 5 ) ).toHaveText( 'OK' );
		await expect( fine.locator( 'td' ).nth( 6 ) ).toHaveText( 'None' );
	} );

	test( 'filters by status and by hook, and says when nothing matches', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = page.locator( '#perfcron-log tbody tr' );
		await expect( rows.filter( { hasText: 'perfcron_e2e_fine' } ) ).toBeVisible();

		await page.getByLabel( 'Status' ).selectOption( 'failed' );
		// Retrying assertions: the table reloads after the filter changes.
		await expect( page.locator( '#perfcron-log tbody tr:not([data-status="failed"])' ) ).toHaveCount( 0 );
		await expect( rows.filter( { hasText: 'perfcron_e2e_broken' } ) ).toBeVisible();

		await page.getByLabel( 'Status' ).selectOption( '' );
		await page.getByLabel( 'Hook' ).fill( 'perfcron_e2e_fine' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toContainText( 'perfcron_e2e_fine' );

		await page.getByLabel( 'Hook' ).fill( 'no_such_hook_anywhere' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( rows ).toHaveCount( 0 );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No runs match these filters.' );
	} );

	test( 'shows the empty state when the log has no runs', async ( { admin, page } ) => {
		// The route is mocked: WordPress's own due events can log runs on any cron request,
		// so a real empty table is not stable on a live test site.
		await page.route(
			( url ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/log' ),
			( route ) =>
				route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( { total: 0, page: 1, per_page: 50, pages: 0, rows: [] } ),
				} )
		);
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No cron runs are recorded yet.' );
		await expect( page.locator( '#perfcron-log tbody tr' ) ).toHaveCount( 0 );
		await expect( page.locator( '#perfcron-log-pager' ) ).toBeHidden();
	} );

	test( 'shows loading, then an error with a retry when the request fails', async ( { admin, page } ) => {
		let fail = true;
		await page.route(
			( url ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/log' ),
			async ( route ) => {
				if ( ! fail ) {
					return route.continue();
				}
				await new Promise( ( resolve ) => setTimeout( resolve, 500 ) );
				return route.fulfill( {
					status: 503,
					contentType: 'application/json',
					body: JSON.stringify( { code: 'perfcron_log_unavailable', message: 'Run log unavailable: table missing.', data: { status: 503 } } ),
				} );
			}
		);

		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'Loading runs…' );
		await expect( page.getByRole( 'status' ) ).toContainText( 'Could not load the run log: Run log unavailable: table missing.' );

		fail = false;
		await page.getByRole( 'button', { name: 'Try again' } ).click();
		await expect( page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_fine' } ) ).toBeVisible();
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
