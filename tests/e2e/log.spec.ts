import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eLog, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F6 and §9 Admin UI: the Log screen lists run-log rows newest first, filters by
// hook and status, pages, and has empty, loading and error states.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&view=log`;
const logRoute = ( url: URL ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/log' );

const tabs = ( page: Page ) => page.getByRole( 'navigation', { name: 'Cron Manager sections' } );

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

	test( 'is a tab next to Events', async ( { admin, page } ) => {
		await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
		await expect( tabs( page ).getByRole( 'link', { name: 'Events' } ) ).toHaveAttribute( 'aria-current', 'page' );
		await tabs( page ).getByRole( 'link', { name: 'Log' } ).click();
		await expect( page.getByRole( 'heading', { name: 'Log', level: 2 } ) ).toBeVisible();
		await expect( tabs( page ).getByRole( 'link', { name: 'Log' } ) ).toHaveAttribute( 'aria-current', 'page' );
	} );

	test( 'lists runs newest first with time, hook, owner, duration, memory, status and error', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		// Real cron runs may be newer than the fixture rows, so narrow to ours first.
		await page.getByLabel( 'Hook' ).fill( 'perfcron_e2e_' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		const rows = page.locator( '#perfcron-log tbody tr' );
		await expect( rows.first() ).toContainText( 'perfcron_e2e_broken' );
		await expect( rows.nth( 1 ) ).toContainText( 'perfcron_e2e_fine' );

		const broken = rows.filter( { hasText: 'perfcron_e2e_broken' } );
		await expect( broken.locator( 'td' ).nth( 0 ) ).toHaveText( /^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d \S+$/ );
		await expect( broken.locator( 'td' ).nth( 2 ) ).toHaveText( 'my-plugin' );
		await expect( broken.locator( 'td' ).nth( 3 ) ).toHaveText( '1.50 s' );
		await expect( broken.locator( 'td' ).nth( 4 ) ).toHaveText( '3.0 MB' );
		await expect( broken.locator( 'td' ).nth( 5 ) ).toHaveText( 'Failed' );
		await expect( broken.locator( 'td' ).nth( 6 ) ).toHaveText( 'Uncaught Exception: e2e boom (my-plugin.php:12)' );

		const fine = rows.filter( { hasText: 'perfcron_e2e_fine' } );
		await expect( fine.locator( 'td' ).nth( 3 ) ).toHaveText( '250 ms' );
		await expect( fine.locator( 'td' ).nth( 4 ) ).toHaveText( '2.0 MB' );
		await expect( fine.locator( 'td' ).nth( 5 ) ).toHaveText( 'OK' );
		await expect( fine.locator( 'td' ).nth( 6 ) ).toHaveText( 'None' );
	} );

	test( 'filters by hook and by status', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = page.locator( '#perfcron-log tbody tr' );
		await expect( rows.first() ).toBeVisible();

		await page.getByLabel( 'Status' ).selectOption( 'failed' );
		await expect( page.locator( '#perfcron-log tbody tr:not([data-status="failed"])' ) ).toHaveCount( 0 );
		await expect( rows.filter( { hasText: 'perfcron_e2e_broken' } ) ).toBeVisible();
		await expect( rows.filter( { hasText: 'perfcron_e2e_fine' } ) ).toHaveCount( 0 );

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

	test( 'pages through the rows', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await page.getByLabel( 'Hook' ).fill( 'perfcron_e2e_' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		const rows = page.locator( '#perfcron-log tbody tr' );
		await expect( rows ).toHaveCount( 50 );
		await expect( page.getByRole( 'status' ) ).toHaveText( '54 runs' );
		await expect( page.getByText( 'Page 1 of 2' ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Previous page' } ) ).toBeDisabled();

		await page.getByRole( 'button', { name: 'Next page' } ).click();
		await expect( page.getByText( 'Page 2 of 2' ) ).toBeVisible();
		await expect( rows ).toHaveCount( 4 );
		await expect( page.getByRole( 'button', { name: 'Next page' } ) ).toBeDisabled();
	} );

	test( 'shows the empty state when nothing is logged', async ( { admin, page } ) => {
		await page.route( logRoute, ( route ) =>
			route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( { available: true, total: 0, page: 1, per_page: 50, pages: 0, rows: [] } ),
			} )
		);
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'status' ) ).toContainText( 'Nothing has been logged yet.' );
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
