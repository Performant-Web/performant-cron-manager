import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eLeftovers, e2eRunNow, ourLogLines, readDebugLog, wpCli } from '../utils/debug-log';

// Org pain suite (factory QUALITY §3 lifecycle.spec, §3.1 leftover scan). SPEC §8 F9, §12 P8, §14:
// activate → every screen → main flow → deactivate → uninstall with a clean debug.log and nothing
// left behind; with "keep data on uninstall" ticked, the log and settings stay.
//
// The plugin folder is the repo checkout, so uninstall runs uninstall.php through WP-CLI and keeps
// the files (never the Plugins screen's Delete link). Every test ends with the plugin active again.
const SLUG = 'performant-cron-manager';
// SPEC §9 Data; perfcron_failure_summary is F12's daily summary (#359).
const OUR_EVENTS = [ 'perfcron_check_stopped', 'perfcron_failure_summary', 'perfcron_prune_log' ];
const NOTHING_LEFT = { options: [], usermeta: [], postmeta: [], sitemeta: [], cron: [], tables: [], uploads: false };

type State = { hooks: string[]; table: boolean; options: string[] };

const state = (): State => JSON.parse( e2eLeftovers( 'state' ) );
const scan = () => JSON.parse( e2eLeftovers( 'scan' ) );

function uninstall(): void {
	expect( wpCli( `plugin uninstall ${ SLUG } --deactivate --skip-delete 2>&1` ) ).toContain( 'Success' );
	expect( wpCli( `plugin get ${ SLUG } --field=status` ).trim() ).toBe( 'inactive' );
}

async function pluginRowLink( page: Page, admin: { visitAdminPage: ( path: string ) => Promise< unknown > }, name: RegExp ) {
	await admin.visitAdminPage( 'plugins.php' );
	await page.locator( `tr[data-slug="${ SLUG }"]` ).getByRole( 'link', { name } ).click();
}

test.describe( 'Lifecycle', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.deactivatePlugin( SLUG ).catch( () => {} );
		clearDebugLog();
	} );

	test.afterEach( async ( { requestUtils } ) => {
		e2eRunNow( 'remove' );
		e2eLeftovers( 'remove-leftover' );
		await requestUtils.activatePlugin( SLUG );
	} );

	test( 'activate, every screen, Run now, deactivate, uninstall: nothing left behind', async ( { admin, page, requestUtils } ) => {
		await test.step( 'activate from the Plugins screen', async () => {
			await pluginRowLink( page, admin, /^Activate/ );
			await expect( page.locator( `tr[data-slug="${ SLUG }"].active` ) ).toBeVisible();
			expect( state().hooks ).toEqual( OUR_EVENTS );
		} );

		await test.step( 'visit every Cron Manager tab and Site Health', async () => {
			await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
			const tabs = page.getByRole( 'navigation', { name: 'Cron Manager screens' } ).getByRole( 'link' );
			const urls = await tabs.evaluateAll( ( links ) => links.map( ( link ) => ( link as HTMLAnchorElement ).href ) );
			expect( urls.length ).toBeGreaterThan( 1 );
			for ( const url of urls ) {
				const response = await page.goto( url );
				expect( response?.status(), url ).toBe( 200 );
				await expect( page.locator( '.perfcron h1, .wrap h1' ).first() ).toBeVisible();
			}
			await admin.visitAdminPage( 'site-health.php' );
			// Site Health removes "loading" once every test, ours included, has reported.
			await expect( page.locator( '.site-health-progress' ) ).not.toHaveClass( /loading/, { timeout: 60_000 } );
		} );

		await test.step( 'save a setting, and Run now on a test event, so the log has a row', async () => {
			await requestUtils.rest( { method: 'POST', path: '/performant-cron/v1/settings', data: { stopped_after_hours: 3 } } );
			e2eRunNow( 'add' );
			await admin.visitAdminPage( `tools.php?page=${ SLUG }&tab=events` );
			await page.getByLabel( 'Search hooks' ).fill( 'perfcron_e2e_run_ok' );
			await page.getByRole( 'button', { name: 'Filter' } ).click();
			const row = page.locator( '#perfcron-events tbody tr', { hasText: 'perfcron_e2e_run_ok' } );
			await expect( row ).toHaveCount( 1 );
			await row.getByRole( 'button', { name: 'Run now' } ).click();
			await expect( row.getByRole( 'status' ) ).toHaveText( /^Ran in / );
			await admin.visitAdminPage( `tools.php?page=${ SLUG }&tab=log` );
			await expect( page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_run_ok' } ) ).not.toHaveCount( 0 );
			// The fixture's own events, option and must-use plugin go first, so they don't count as leftovers.
			e2eRunNow( 'remove' );
		} );

		await test.step( 'deactivate: our events stop, the log and settings stay', async () => {
			await pluginRowLink( page, admin, /^Deactivate/ );
			await expect( page.locator( `tr[data-slug="${ SLUG }"].inactive` ) ).toBeVisible();
			const after = state();
			expect( after.hooks ).toEqual( [] );
			expect( after.table ).toBe( true );
			expect( after.options ).toContain( 'perfcron_settings' );
			expect( after.options ).toContain( 'perfcron_db_version' );
		} );

		await test.step( 'uninstall: the leftover scan is empty', async () => {
			uninstall();
			expect( scan() ).toEqual( NOTHING_LEFT );
		} );

		await test.step( 'self-check: the scan reports a deliberate leftover', async () => {
			// Added after uninstall: uninstall would remove it, since it has our prefix.
			e2eLeftovers( 'add-leftover' );
			expect( scan() ).toEqual( { ...NOTHING_LEFT, options: [ 'perfcron_e2e_leftover' ] } );
		} );

		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'with "keep data on uninstall" ticked, the log and settings stay', async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
		await requestUtils.rest( { method: 'POST', path: '/performant-cron/v1/settings', data: { keep_data_on_uninstall: true } } );

		uninstall();
		// perfcron_db_version describes the kept table, so it stays with it (Plugin::lifecycle()); custom
		// schedules are kept with the settings (SPEC §9 row 17, #347).
		expect( state() ).toEqual( { hooks: [], table: true, options: [ 'perfcron_db_version', 'perfcron_schedules', 'perfcron_settings' ] } );

		// Clean up: untick, and uninstall again, which now removes everything.
		await requestUtils.activatePlugin( SLUG );
		await requestUtils.rest( { method: 'POST', path: '/performant-cron/v1/settings', data: { keep_data_on_uninstall: false } } );
		uninstall();
		expect( scan() ).toEqual( NOTHING_LEFT );

		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test.afterAll( () => {
		// The plugin's files are still there and it is active, so later specs start as usual.
		expect( wpCli( `plugin get ${ SLUG } --field=status` ).trim() ).toBe( 'active' );
	} );
} );
