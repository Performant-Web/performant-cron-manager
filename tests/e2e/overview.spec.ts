import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eLastRun, e2eLog, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F1: Tools → Cron Manager opens on the overview: a status header, the last cron run,
// past-due and failure counts. Server-rendered: its one script is Repair's, loaded only while the
// run log table is missing (F6).
const SLUG = 'performant-cron-manager';

test.describe( 'Overview screen', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => clearDebugLog() );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'is the default tab, with the header and the counts', async ( { admin, page } ) => {
		await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
		const tabs = page.getByRole( 'navigation', { name: 'Cron Manager screens' } );
		await expect( tabs.getByRole( 'link', { name: 'Overview' } ) ).toHaveAttribute( 'aria-current', 'page' );
		await expect( page.getByRole( 'heading', { level: 2, name: /^Cron status: (Healthy|Needs attention|Not working)$/ } ) ).toBeVisible();
		await expect( page.locator( '.perfcron-overview-headline' ) ).toContainText( /Cron ran .+ ago|No cron run has been recorded yet/ );
		await expect( page.locator( '.perfcron-counts dt', { hasText: 'WP-Cron events past due' } ) ).toBeVisible();
		await expect( page.locator( '.perfcron-counts dt', { hasText: 'WP-Cron runs failed in the last 24 hours' } ) ).toBeVisible();
		await expect( page.locator( 'script[src*="assets/events.js"]' ) ).toHaveCount( 0 );
	} );

	test( 'loads no script while the run log is there', async ( { admin, page } ) => {
		await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
		await expect( page.getByRole( 'heading', { level: 2, name: /^Cron status: / } ) ).toBeVisible();
		await expect( page.getByText( 'Run log unavailable' ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'button', { name: 'Repair' } ) ).toHaveCount( 0 );
		await expect( page.locator( 'script[src*="assets/overview-repair.js"]' ) ).toHaveCount( 0 );
	} );

	// SPEC §8 F6: a missing log table shows "Run log unavailable: table missing" with Repair.
	test.describe( 'with the run log table missing', () => {
		test.beforeEach( () => e2eLog( 'drop' ) );
		test.afterAll( () => e2eLog( 'remove' ) );

		test( 'Repair recreates the table and the overview reloads without the warning', async ( { admin, page } ) => {
			await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
			await expect( page.locator( '.perfcron-overview-reasons' ) ).toContainText( 'Run log unavailable: table missing' );

			await page.getByRole( 'button', { name: 'Repair' } ).click();
			await expect( page.getByText( 'Run log unavailable' ) ).toHaveCount( 0, { timeout: 15000 } );
			await expect( page.getByRole( 'button', { name: 'Repair' } ) ).toHaveCount( 0 );
			await expect( page.locator( '.perfcron-counts dt', { hasText: 'WP-Cron runs failed in the last 24 hours' } ).locator( '+ dd' ) ).toHaveText( /^\d+$/ );
		} );

		test( 'a failed repair says why, and Repair stays available', async ( { admin, page } ) => {
			await page.route(
				( url: URL ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/log/repair' ),
				( route ) =>
					route.fulfill( {
						status: 500,
						contentType: 'application/json',
						body: JSON.stringify( { code: 'perfcron_log_repair_failed', message: 'The run log table could not be created.', data: { status: 500 } } ),
					} )
			);
			await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
			await page.getByRole( 'button', { name: 'Repair' } ).click();
			await expect( page.locator( '#perfcron-log-repair-state' ) ).toHaveText( 'Could not repair the run log: The run log table could not be created.' );
			await expect( page.getByRole( 'button', { name: 'Repair' } ) ).toBeEnabled();
		} );
	} );

	test.describe( 'with an overdue event whose last run failed (#234)', () => {
		test.beforeAll( () => e2eLastRun( 'add' ) );
		test.afterAll( () => e2eLastRun( 'remove' ) );

		test( 'amber says why, and the past-due count opens Events filtered to overdue', async ( { admin, page } ) => {
			await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
			const reasons = page.locator( '.perfcron-overview-reasons li' );
			await expect( reasons.filter( { hasText: /^\d+ WP-Cron events? past due$/ } ) ).toHaveCount( 1 );

			await page.locator( '.perfcron-counts dt' ).getByRole( 'link', { name: 'WP-Cron events past due' } ).click();
			await expect( page ).toHaveURL( /tab=events&status=overdue/ );
			await expect( page.getByLabel( 'Status' ) ).toHaveValue( 'overdue' );
			const row = page.locator( '#perfcron-events tbody tr', { hasText: 'perfcron_e2e_last_failed' } );
			await expect( row ).toBeVisible();
			await expect( page.locator( '#perfcron-events tbody tr:not([data-status="overdue"])' ) ).toHaveCount( 0 );
		} );
	} );
} );
