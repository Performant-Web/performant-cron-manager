import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eLog, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F6 and §9 Admin UI: the Log screen lists run-log rows, filters by hook and status,
// and has empty, loading and error states.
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

	test( 'is a tab next to Events, reached by its link', async ( { admin, page } ) => {
		await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
		await expect( page.locator( '.nav-tab-active' ) ).toHaveText( 'Events' );
		await page.getByRole( 'link', { name: 'Log', exact: true } ).click();
		await expect( page.locator( '.nav-tab-active' ) ).toHaveText( 'Log' );
		await expect( page.locator( '.nav-tab-active' ) ).toHaveAttribute( 'aria-current', 'page' );
		await expect( page.locator( '#perfcron-log' ) ).toBeVisible();
		await expect( page.locator( '#perfcron-events' ) ).toHaveCount( 0 );
	} );

	test( 'lists runs with time, hook, owner, duration, memory, status and error', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const broken = page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_broken' } );
		await expect( broken ).toBeVisible();
		await expect( broken.locator( 'time' ) ).toHaveText( /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} \S+$/ );
		await expect( broken.locator( 'td' ).nth( 2 ) ).toHaveText( 'Plugin: E2E' );
		await expect( broken.locator( 'td' ).nth( 3 ) ).toHaveText( '1.5 s' );
		await expect( broken.locator( 'td' ).nth( 4 ) ).toHaveText( '3 MB' );
		await expect( broken.locator( 'td' ).nth( 5 ) ).toHaveText( 'Failed' );
		await expect( broken.locator( 'td' ).nth( 6 ) ).toContainText( 'RuntimeException: e2e boom' );

		const fine = page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_fine' } );
		await expect( fine.locator( 'td' ).nth( 3 ) ).toHaveText( '12 ms' );
		await expect( fine.locator( 'td' ).nth( 4 ) ).toHaveText( '2 MB' );
		await expect( fine.locator( 'td' ).nth( 5 ) ).toHaveText( 'OK' );
		await expect( fine.locator( 'td' ).nth( 6 ) ).toHaveText( 'None' );
		await expect( page.getByRole( 'status' ) ).toContainText( ' runs' );
	} );

	test( 'filters by status and by hook, and shows the empty state', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = page.locator( '#perfcron-log tbody tr' );
		await expect( rows.filter( { hasText: 'perfcron_e2e_fine' } ) ).toBeVisible();

		await page.getByLabel( 'Status' ).selectOption( 'failed' );
		// Retrying assertions: the table reloads after the filter changes.
		await expect( page.locator( '#perfcron-log tbody tr:not([data-status="failed"])' ) ).toHaveCount( 0 );
		await expect( rows.filter( { hasText: 'perfcron_e2e_broken' } ) ).toBeVisible();

		await page.getByLabel( 'Status' ).selectOption( '' );
		await page.getByLabel( 'Hook' ).fill( 'e2e_fi' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toContainText( 'perfcron_e2e_fine' );

		await page.getByLabel( 'Hook' ).fill( 'no_such_hook_anywhere' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( rows ).toHaveCount( 0 );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No runs match these filters.' );
	} );

	test( 'shows the empty state when nothing is logged', async ( { admin, page } ) => {
		await page.route( ( url ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/log' ), ( route ) =>
			route.fulfill( {
				contentType: 'application/json',
				body: JSON.stringify( { available: true, total: 0, page: 1, per_page: 50, pages: 0, rows: [] } ),
			} )
		);
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'status' ) ).toHaveText( /^No runs are logged yet/ );
		await expect( page.locator( '#perfcron-log tbody tr' ) ).toHaveCount( 0 );
	} );

	test( 'says so when the log table is missing', async ( { admin, page } ) => {
		await page.route( ( url ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/log' ), ( route ) =>
			route.fulfill( {
				contentType: 'application/json',
				body: JSON.stringify( { available: false, total: 0, page: 1, per_page: 50, pages: 0, rows: [] } ),
			} )
		);
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'Run log unavailable: table missing.' );
	} );

	test( 'pages through the rows', async ( { admin, page } ) => {
		const row = ( id: number ) => ( {
			id, hook: `perfcron_e2e_page_${ id }`, owner: 'Plugin: E2E', started_at: 1767225600 - id, started_local: '2026-01-01 00:00:00 UTC',
			duration_ms: 1, peak_mem_kb: 1, status: 'ok', error: '', context: 'cron',
		} );
		await page.route( ( url ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/log' ), ( route ) => {
			const second = decodeURIComponent( route.request().url() ).includes( 'page=2' );
			return route.fulfill( {
				contentType: 'application/json',
				body: JSON.stringify( { available: true, total: 51, page: second ? 2 : 1, per_page: 50, pages: 2, rows: second ? [ row( 51 ) ] : [ row( 1 ) ] } ),
			} );
		} );
		await admin.visitAdminPage( SCREEN );
		await expect( page.locator( '#perfcron-pager' ) ).toContainText( 'Page 1 of 2' );
		await expect( page.getByRole( 'button', { name: 'Previous page' } ) ).toBeDisabled();
		await page.getByRole( 'button', { name: 'Next page' } ).click();
		await expect( page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_page_51' } ) ).toBeVisible();
		await expect( page.locator( '#perfcron-pager' ) ).toContainText( 'Page 2 of 2' );
		await expect( page.getByRole( 'button', { name: 'Next page' } ) ).toBeDisabled();
	} );

	test( 'shows loading, then an error with a retry when the request fails', async ( { admin, page } ) => {
		let fail = true;
		await page.route( ( url ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/log' ), async ( route ) => {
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
		await expect( page.getByRole( 'status' ) ).toHaveText( 'Loading the log…' );
		await expect( page.getByRole( 'status' ) ).toContainText( 'Could not load the log: Server went away' );

		fail = false;
		await page.getByRole( 'button', { name: 'Try again' } ).click();
		await expect( page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_broken' } ) ).toBeVisible();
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
