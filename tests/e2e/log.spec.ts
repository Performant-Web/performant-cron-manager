import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eRunLog, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F6: the Log view lists recent cron runs, newest first, filters by hook and status,
// and has loading, empty and error states. It sits beside Events as a tab on the same screen.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }`;
const LOG = `${ SCREEN }&view=log`;

test.describe( 'Log screen', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
		e2eRunLog( 'add' );
	} );

	test.afterAll( () => e2eRunLog( 'remove' ) );

	test.beforeEach( () => clearDebugLog() );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'is a tab beside Events, and opens the Log view', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await page.getByRole( 'link', { name: 'Log', exact: true } ).click();
		await expect( page ).toHaveURL( /view=log/ );
		await expect( page.getByRole( 'link', { name: 'Log', exact: true } ) ).toHaveAttribute( 'aria-current', 'page' );
		await expect( page.locator( '#perfcron-log' ) ).toBeVisible();
		await expect( page.locator( '#perfcron-events' ) ).toHaveCount( 0 );
	} );

	// The site's own cron writes rows too, so every check below narrows to the e2e hooks.
	test( 'lists runs newest first with time, hook, owner, duration, memory, status and error', async ( { admin, page } ) => {
		await admin.visitAdminPage( LOG );
		const rows = page.locator( '#perfcron-log tbody tr' );

		await page.getByLabel( 'Hook (exact name)' ).fill( 'perfcron_e2e_sync' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( rows ).toHaveCount( 1 );
		const failed = rows.first();
		await expect( failed.locator( 'td' ).nth( 1 ) ).toHaveText( 'perfcron_e2e_sync' );
		await expect( failed.locator( 'td' ).nth( 2 ) ).toHaveText( 'plugin-y' );
		await expect( failed.locator( 'td' ).nth( 3 ) ).toHaveText( '340 ms' );
		await expect( failed.locator( 'td' ).nth( 4 ) ).toHaveText( '2048 KB' );
		await expect( failed.locator( 'td' ).nth( 5 ) ).toHaveText( 'Failed' );
		await expect( failed.locator( 'td' ).nth( 6 ) ).toHaveText( 'Call to undefined function sync() in plugin-y/sync.php:14' );
		// The site's clock: a date and a time, not a relative phrase.
		await expect( failed.locator( 'time' ) ).toHaveText( /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/ );

		// Two nightly runs: the newer one (60 ms) is first.
		await page.getByLabel( 'Hook (exact name)' ).fill( 'perfcron_e2e_nightly' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( rows ).toHaveCount( 2 );
		await expect( rows.first().locator( 'td' ).nth( 3 ) ).toHaveText( '60 ms' );
		await expect( rows.first().locator( 'td' ).nth( 5 ) ).toHaveText( 'OK' );
		await expect( rows.nth( 1 ).locator( 'td' ).nth( 3 ) ).toHaveText( '12 ms' );
		await expect( page.getByRole( 'status' ) ).toHaveText( '2 runs' );
	} );

	test( 'filters by status and by hook', async ( { admin, page } ) => {
		await admin.visitAdminPage( LOG );
		const rows = page.locator( '#perfcron-log tbody tr' );
		const e2eRows = rows.filter( { hasText: 'perfcron_e2e_' } );
		await expect( e2eRows ).toHaveCount( 3 );

		await page.getByLabel( 'Status' ).selectOption( 'failed' );
		// Retrying assertions: the table reloads after the filter changes, so reading the rows once could see the old list.
		await expect( page.locator( '#perfcron-log tbody tr:not([data-status="failed"])' ) ).toHaveCount( 0 );
		await expect( e2eRows ).toHaveCount( 1 );
		await expect( rows.filter( { hasText: 'perfcron_e2e_sync' } ) ).toBeVisible();

		await page.getByLabel( 'Status' ).selectOption( '' );
		await page.getByLabel( 'Hook (exact name)' ).fill( 'perfcron_e2e_nightly' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_nightly' } ) ).toHaveCount( 2 );
		await expect( page.locator( '#perfcron-log tbody tr:not([data-status="ok"])' ) ).toHaveCount( 0 );
	} );

	test( 'shows the empty state when nothing matches, and when nothing has run', async ( { admin, page } ) => {
		await admin.visitAdminPage( LOG );
		await expect( page.getByRole( 'status' ) ).toContainText( 'runs' );

		await page.getByLabel( 'Hook (exact name)' ).fill( 'no_such_run_anywhere' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( page.locator( '#perfcron-log tbody tr' ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No runs match these filters.' );

		// A log with no rows at all: the table is empty and the screen says nothing has run yet.
		await page.route( ( url ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/log' ), ( route ) =>
			route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( { total: 0, page: 1, per_page: 50, pages: 0, rows: [] } ),
			} )
		);
		await page.getByLabel( 'Hook (exact name)' ).fill( '' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No runs have been logged yet.' );
	} );

	test( 'has no axe-core violations', async ( { admin, page } ) => {
		await admin.visitAdminPage( LOG );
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
