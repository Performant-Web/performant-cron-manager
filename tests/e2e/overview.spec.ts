import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eLastRun, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F1: Tools → Cron Manager opens on the overview: a status header, the last cron run,
// past-due and failure counts. Server-rendered, so it needs no script.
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
