import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2ePause, ourLogLines, readDebugLog, wpCli } from './utils/debug-log';

// #169, SPEC §7 and §9 component 3: a repeating event's Pause / Resume button calls POST
// /events/pause. A paused event stays scheduled, its cron run is skipped and logged as such, and
// the run after Resume executes it. Its sibling with other args keeps running throughout.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=events`;
const LOG = `tools.php?page=${ SLUG }&tab=log`;
const HOOK = 'perfcron_e2e_pause';

type State = { runs: Record< string, number >; next: Record< string, number >; paused: string[] };
const state = (): State => JSON.parse( e2ePause( 'state' ) ) as State;

/** The rows for a hook, found through the search so paging can't hide them. */
async function rowsFor( page: Page, hook: string, count: number ) {
	await page.getByLabel( 'Search hooks' ).fill( hook );
	await page.getByRole( 'button', { name: 'Filter' } ).click();
	const rows = page.locator( '#perfcron-events tbody tr' );
	await expect( rows ).toHaveCount( count );
	return rows;
}

/** The row whose args show this first arg. */
async function rowWith( page: Page, arg: string ) {
	const rows = await rowsFor( page, HOOK, 2 );
	return rows.filter( { has: page.locator( 'pre', { hasText: `"${ arg }"` } ) } );
}

/** Run every event on the hook as a server cron would, through WP-CLI (a cron request). */
const runCron = () => wpCli( `cron event run ${ HOOK }` );

test.describe( 'Pause and resume an event', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => {
		clearDebugLog();
		e2ePause( 'add' );
	} );

	test.afterEach( () => {
		e2ePause( 'remove' );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'only repeating, handled events have Pause', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const single = ( await rowsFor( page, 'perfcron_e2e_once_pause', 1 ) ).first();
		await expect( single.getByRole( 'button', { name: 'Run now' } ) ).toBeVisible();
		await expect( single.getByRole( 'button', { name: 'Pause' } ) ).toHaveCount( 0 );

		const row = await rowWith( page, 'a' );
		await expect( row.getByRole( 'button', { name: 'Pause' } ) ).toBeVisible();
	} );

	test( 'pause skips the cron run and logs it; resume runs it again; the schedule never moves', async ( { admin, page } ) => {
		const before = state();
		await admin.visitAdminPage( SCREEN );
		const row = await rowWith( page, 'a' );

		await row.getByRole( 'button', { name: 'Pause' } ).click();
		await expect( row.getByRole( 'status' ) ).toHaveText( `Paused ${ HOOK }.` );
		await expect( row.locator( '.perfcron-status' ) ).toHaveText( 'Paused' );
		await expect( row.getByRole( 'button', { name: 'Resume' } ) ).toBeFocused();
		const sibling = await rowWith( page, 'b' );
		await expect( sibling.locator( '.perfcron-status' ) ).toHaveText( 'Scheduled' );
		await test.info().attach( 'paused', { body: await page.screenshot(), contentType: 'image/png' } );
		expect( state().next ).toEqual( before.next );
		expect( state().paused ).toHaveLength( 1 );

		runCron();
		expect( state().runs ).toEqual( { b: 1 } );

		await admin.visitAdminPage( LOG );
		await page.getByLabel( 'Hook', { exact: true } ).selectOption( HOOK );
		await page.getByRole( 'button', { name: 'Refresh' } ).click();
		await expect( page.locator( '#perfcron-log tbody tr', { hasText: 'Skipped (paused)' } ) ).toHaveCount( 1 );
		await expect( page.locator( '#perfcron-log tbody tr', { hasText: 'Paused' } ).first() ).toBeVisible();

		// The cron run rescheduled the events, so their keys changed: list them again.
		await admin.visitAdminPage( SCREEN );
		const paused = await rowWith( page, 'a' );
		await expect( paused.locator( '.perfcron-status' ) ).toHaveText( 'Paused' );
		const next = state().next;
		await paused.getByRole( 'button', { name: 'Resume' } ).click();
		await expect( paused.getByRole( 'status' ) ).toHaveText( `Resumed ${ HOOK }.` );
		await expect( paused.locator( '.perfcron-status' ) ).toHaveText( 'Scheduled' );
		await expect( paused.getByRole( 'button', { name: 'Pause' } ) ).toBeVisible();
		expect( state().next ).toEqual( next );
		expect( state().paused ).toEqual( [] );

		runCron();
		expect( state().runs ).toEqual( { a: 1, b: 2 } );
	} );

	// #457: the cron run moved the paused event to a new time; Resume with the row as it was, no reload.
	test( 'resume works without a reload after a skipped run moved the event, and the error keeps the column width', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const row = await rowWith( page, 'a' );
		await row.getByRole( 'button', { name: 'Pause' } ).click();
		await expect( row.locator( '.perfcron-status' ) ).toHaveText( 'Paused' );
		const next = state().next;
		runCron();
		expect( state().next ).not.toEqual( next );

		await row.getByRole( 'button', { name: 'Resume' } ).click();
		await expect( row.getByRole( 'status' ) ).toHaveText( `Resumed ${ HOOK }.` );
		await expect( row.locator( '.perfcron-status' ) ).toHaveText( 'Scheduled' );
		expect( state().paused ).toEqual( [] );

		// A failure with a long message must not widen the table.
		const table = page.locator( '#perfcron-events' );
		const width = ( await table.boundingBox() )?.width;
		wpCli( `cron event delete ${ HOOK }` );
		await row.getByRole( 'button', { name: 'Pause' } ).click();
		await expect( row.getByRole( 'status' ) ).toHaveClass( /perfcron-run-failed/ );
		expect( ( await table.boundingBox() )?.width ).toEqual( width );
	} );

	test( 'an event that is gone shows the error in its row', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const row = await rowWith( page, 'a' );
		wpCli( `cron event delete ${ HOOK }` );

		await row.getByRole( 'button', { name: 'Pause' } ).click();
		const result = row.getByRole( 'status' );
		await expect( result ).toHaveText( "Couldn't pause the event: This event is no longer scheduled. Reload the list." );
		await expect( result ).toHaveClass( /perfcron-run-failed/ );
		await expect( row.getByRole( 'button', { name: 'Pause' } ) ).toBeEnabled();
		await expect( row.locator( '.perfcron-status' ) ).toHaveText( 'Scheduled' );
	} );

	test( 'works from the keyboard, and axe-core finds nothing serious', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const row = await rowWith( page, 'a' );

		await row.getByRole( 'button', { name: 'Run now' } ).focus();
		await page.keyboard.press( 'Tab' );
		await expect( row.getByRole( 'button', { name: 'Pause' } ) ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await expect( row.locator( '.perfcron-status' ) ).toHaveText( 'Paused' );
		await expect( row.getByRole( 'button', { name: 'Resume' } ) ).toBeFocused();
		await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
		expect( await seriousViolations( page ) ).toEqual( [] );

		await page.keyboard.press( 'Enter' );
		await expect( row.getByRole( 'status' ) ).toHaveText( `Resumed ${ HOOK }.` );
		await expect( row.getByRole( 'button', { name: 'Pause' } ) ).toBeFocused();
		expect( state().paused ).toEqual( [] );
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
