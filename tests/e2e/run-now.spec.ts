import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eEvents, e2eLog, e2eRunNow, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F3, §12 P1: Run now on the Events tab runs the hook in a background request (or
// directly when the site can't call itself), shows the result in the row, asks first for core
// hooks, and never touches the schedule.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=events`;

/** The hook's row, found through the search so paging can't hide it. */
async function rowFor( page: Page, hook: string ) {
	await page.getByLabel( 'Search hooks' ).fill( hook );
	await page.getByRole( 'button', { name: 'Filter' } ).click();
	const rows = page.locator( '#perfcron-events tbody tr' );
	await expect( rows ).toHaveCount( 1 );
	await expect( rows.first() ).toContainText( hook );
	return rows.first();
}

type Run = { hook: string; context: string; status: string };

async function runsOf( requestUtils: { rest: ( options: object ) => Promise< unknown > }, hook: string ): Promise< Run[] > {
	const result = ( await requestUtils.rest( { path: '/performant-cron/v1/log', params: { hook } } ) ) as { runs: Run[] };
	return result.runs.filter( ( run ) => run.hook === hook );
}

test.describe( 'Run now', () => {
	let nextRun = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
		e2eEvents( 'add' );
	} );

	test.beforeEach( () => {
		clearDebugLog();
		e2eLog( 'remove' );
		nextRun = Number( e2eRunNow( 'add' ).trim() );
	} );

	test.afterEach( () => {
		e2eRunNow( 'remove' );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test.afterAll( () => {
		e2eRunNow( 'remove' );
		e2eEvents( 'remove' );
	} );

	test( 'runs in a background request, logs it, and leaves the schedule alone', async ( { admin, page, requestUtils } ) => {
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'columnheader', { name: 'Actions' } ) ).toBeVisible();
		const row = await rowFor( page, 'perfcron_e2e_run_ok' );
		const nextRunCell = await row.locator( 'td' ).nth( 3 ).textContent();

		await row.getByRole( 'button', { name: 'Run now' } ).click();
		await expect( row.getByRole( 'status' ) ).toHaveText( /^Ran in [\d.,]+ s\.$/ );
		await expect( row.getByRole( 'button', { name: 'Run now' } ) ).toBeEnabled();
		await expect( row.locator( 'td' ).nth( 3 ) ).toHaveText( nextRunCell ?? '' );
		await test.info().attach( 'row-after-run', { body: await row.screenshot(), contentType: 'image/png' } );

		const runs = await runsOf( requestUtils, 'perfcron_e2e_run_ok' );
		expect( runs.map( ( run ) => run.context ) ).toEqual( [ 'run_now_loopback' ] );
		await admin.visitAdminPage( `tools.php?page=${ SLUG }&tab=log` );
		await expect( page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_run_ok' } ) ).toHaveCount( 1 );

		expect( JSON.parse( e2eRunNow( 'list' ) ) ).toEqual( [ { next_run: nextRun, schedule: 'hourly' } ] );
	} );

	test( 'runs directly when the site cannot call itself, and says so', async ( { admin, page, requestUtils } ) => {
		e2eRunNow( 'block' );
		await admin.visitAdminPage( SCREEN );
		const row = await rowFor( page, 'perfcron_e2e_run_ok' );

		await row.getByRole( 'button', { name: 'Run now' } ).click();
		await expect( row.getByRole( 'status' ) ).toHaveText(
			/^Ran in [\d.,]+ s\. Ran directly because this site can't call itself; see Diagnosis\.$/
		);
		const runs = await runsOf( requestUtils, 'perfcron_e2e_run_ok' );
		expect( runs.map( ( run ) => run.context ) ).toEqual( [ 'run_now_inline' ] );
		expect( JSON.parse( e2eRunNow( 'list' ) ) ).toEqual( [ { next_run: nextRun, schedule: 'hourly' } ] );
	} );

	// #270: like core's update hooks, this fixture hook has a callback only outside admin-ajax.
	test( 'runs directly when only this request handles the hook, and logs one row', async ( { admin, page, requestUtils } ) => {
		await admin.visitAdminPage( SCREEN );
		const row = await rowFor( page, 'perfcron_e2e_run_not_in_ajax' );

		await row.getByRole( 'button', { name: 'Run now' } ).click();
		await expect( row.getByRole( 'status' ) ).toHaveText(
			/^Ran in [\d.,]+ s\. Ran directly because WordPress doesn't load this event's handler in a background request\.$/
		);
		const runs = await runsOf( requestUtils, 'perfcron_e2e_run_not_in_ajax' );
		expect( runs.map( ( run ) => [ run.context, run.status ] ) ).toEqual( [ [ 'run_now_inline', 'ok' ] ] );
		await admin.visitAdminPage( `tools.php?page=${ SLUG }&tab=log` );
		const logRows = page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_run_not_in_ajax' } );
		await expect( logRows ).toHaveCount( 1 );
		await expect( logRows.first() ).toContainText( 'Succeeded' );
	} );

	test( 'shows Failed with the message and file:line when the hook throws', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const row = await rowFor( page, 'perfcron_e2e_run_throws' );

		await row.getByRole( 'button', { name: 'Run now' } ).click();
		const result = row.getByRole( 'status' );
		await expect( result ).toHaveText( /^Failed: RuntimeException: perfcron e2e boom \(run-now-hooks\.php:\d+\)$/ );
		await expect( result ).toHaveClass( /perfcron-run-failed/ );

		// The page keeps working: the filters still reload the table.
		await rowFor( page, 'perfcron_e2e_run_ok' );
	} );

	// wp_scheduled_delete, not wp_version_check: core adds its update hooks' callbacks only outside
	// admin-ajax, so wp_version_check would run inline (#270), not in the background request.
	test( 'asks before running a core hook; Cancel sends nothing more', async ( { admin, page, requestUtils } ) => {
		await admin.visitAdminPage( SCREEN );
		const row = await rowFor( page, 'wp_scheduled_delete' );
		const button = row.getByRole( 'button', { name: 'Run now' } );
		const dialog = page.getByRole( 'dialog' );
		let runRequests = 0;
		page.on( 'request', ( request ) => {
			if ( request.method() === 'POST' && /events(%2F|\/)run/.test( request.url() ) ) {
				runRequests++;
			}
		} );

		await button.click();
		await expect( dialog ).toBeVisible();
		await expect( dialog ).toContainText( 'This event belongs to WordPress core. Run it now anyway?' );
		await expect( dialog.getByRole( 'button', { name: 'Cancel' } ) ).toBeFocused();
		await test.info().attach( 'core-dialog', { body: await page.screenshot(), contentType: 'image/png' } );
		await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( dialog ).toBeHidden();
		await expect( button ).toBeFocused();
		await expect( row.getByRole( 'status' ) ).toHaveText( '' );
		expect( runRequests ).toBe( 1 );
		expect( await runsOf( requestUtils, 'wp_scheduled_delete' ) ).toEqual( [] );

		await button.click();
		await dialog.getByRole( 'button', { name: 'Run now' } ).click();
		await expect( row.getByRole( 'status' ) ).toHaveText( /^Ran in [\d.,]+ s\./ );
		expect( runRequests ).toBe( 3 );
		expect( ( await runsOf( requestUtils, 'wp_scheduled_delete' ) ).length ).toBe( 1 );
	} );

	test( 'removes the row of a single overdue event once it has run, without a reload', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const row = await rowFor( page, 'perfcron_e2e_run_once' );
		await expect( row ).toHaveAttribute( 'data-status', 'overdue' );
		const reloads: string[] = [];
		page.on( 'framenavigated', ( frame ) => frame === page.mainFrame() && reloads.push( frame.url() ) );

		await row.getByRole( 'button', { name: 'Run now' } ).click();

		await expect( page.locator( '#perfcron-events tbody tr', { hasText: 'perfcron_e2e_run_once' } ) ).toHaveCount( 0 );
		await expect( page.locator( '#perfcron-events-notice' ) ).toHaveText(
			/^perfcron_e2e_run_once: Ran in [\d.,]+ s\. It ran once and is no longer scheduled\.$/
		);
		expect( reloads ).toEqual( [] );
	} );

	// #315: the lookup after the run finds the recurring event again; its row keeps its next run and status.
	test( 'keeps the row of a recurring event, with its next run and status', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const row = await rowFor( page, 'perfcron_e2e_run_ok' );
		const status = await row.getAttribute( 'data-status' );
		const nextRunCell = await row.locator( 'td' ).nth( 3 ).textContent();

		await row.getByRole( 'button', { name: 'Run now' } ).click();
		await expect( row.getByRole( 'status' ) ).toHaveText( /^Ran in [\d.,]+ s\.$/ );
		// The button comes back only after the lookup has answered.
		await expect( row.getByRole( 'button', { name: 'Run now' } ) ).toBeEnabled();

		const rows = page.locator( '#perfcron-events tbody tr', { hasText: 'perfcron_e2e_run_ok' } );
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toHaveAttribute( 'data-status', status ?? '' );
		await expect( rows.first().locator( 'td' ).nth( 3 ) ).toHaveText( nextRunCell ?? '' );
		// No notice at all: the box is made only when a row leaves the list.
		await expect( page.locator( '#perfcron-events-notice' ) ).toHaveCount( 0 );
	} );

	// #315: GET /events answers at most 100 rows (RestController::MAX_PER_PAGE). The 101st event of
	// a hook is not in the lookup's answer, but it is still scheduled, so its row stays.
	test( 'keeps the row when the lookup answer is incomplete (101 events on one hook)', async ( { admin, page } ) => {
		e2eRunNow( 'many' );
		await admin.visitAdminPage( `${ SCREEN }&search=perfcron_e2e_run_many` );
		const pager = page.locator( '#perfcron-pager' );
		await expect( pager ).toContainText( 'of 3' );
		await pager.getByRole( 'button', { name: /Next/ } ).click();
		await expect( pager ).toContainText( '2 of 3' );
		await pager.getByRole( 'button', { name: /Next/ } ).click();
		await expect( pager ).toContainText( '3 of 3' );
		const rows = page.locator( '#perfcron-events tbody tr' );
		await expect( rows ).toHaveCount( 1 );
		const row = rows.first();
		await expect( row ).toContainText( 'perfcron_e2e_run_many' );

		await row.getByRole( 'button', { name: 'Run now' } ).click();
		await expect( row.getByRole( 'status' ) ).toHaveText( /^Ran in [\d.,]+ s\.$/ );
		// The button comes back only after the lookup has answered.
		await expect( row.getByRole( 'button', { name: 'Run now' } ) ).toBeEnabled();

		await expect( rows ).toHaveCount( 1 );
		expect( await row.evaluate( ( tr ) => tr.isConnected ) ).toBe( true );
		// No notice at all: the box is made only when a row leaves the list.
		await expect( page.locator( '#perfcron-events-notice' ) ).toHaveCount( 0 );
	} );

	test( 'has no Run now button for an orphaned event', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const row = await rowFor( page, 'perfcron_e2e_orphan' );
		await expect( row.getByRole( 'button', { name: 'Run now' } ) ).toHaveCount( 0 );
	} );

	test( 'works from the keyboard, and axe-core finds nothing serious', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const row = await rowFor( page, 'wp_scheduled_delete' );
		const button = row.getByRole( 'button', { name: 'Run now' } );
		const dialog = page.getByRole( 'dialog' );

		await button.focus();
		await page.keyboard.press( 'Enter' );
		await expect( dialog.getByRole( 'button', { name: 'Cancel' } ) ).toBeFocused();
		await page.keyboard.press( 'Escape' );
		await expect( dialog ).toBeHidden();
		await expect( button ).toBeFocused();

		await page.keyboard.press( 'Enter' );
		await expect( dialog ).toBeVisible();
		// axe on the open dialog too.
		await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
		expect( await seriousViolations( page ) ).toEqual( [] );

		await page.keyboard.press( 'Shift+Tab' );
		await expect( dialog.getByRole( 'button', { name: 'Run now' } ) ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await expect( row.getByRole( 'status' ) ).toHaveText( /^Ran in / );
		await expect( button ).toBeFocused();
		expect( await seriousViolations( page ) ).toEqual( [] );
	} );
} );

async function seriousViolations( page: Page ): Promise< string[] > {
	return page.evaluate( async () => {
		// @ts-expect-error axe is injected by the test.
		const result = await window.axe.run( '.perfcron' );
		return result.violations
			.filter( ( v: { impact: string } ) => v.impact === 'serious' || v.impact === 'critical' )
			.map( ( v: { id: string; nodes: unknown[] } ) => `${ v.id } (${ v.nodes.length })` );
	} );
}
