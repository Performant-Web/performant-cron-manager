import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eRemove, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F2, criterion 2: an orphaned event has a Remove button that asks for confirmation and
// lists exactly what will be removed. The confirmation says the limit of "orphaned" (#37): only
// the callbacks registered on this screen's request are known. Removal goes through EventActions,
// so it is logged.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=events`;

/** The rows for a hook, found through the search so paging can't hide them. */
async function rowsFor( page: Page, hook: string, count: number ) {
	await page.getByLabel( 'Search hooks' ).fill( hook );
	await page.getByRole( 'button', { name: 'Filter' } ).click();
	const rows = page.locator( '#perfcron-events tbody tr' );
	await expect( rows ).toHaveCount( count );
	return rows;
}

type Left = { hook: string; args: unknown[]; schedule: string | false };
const left = (): Left[] => JSON.parse( e2eRemove( 'list' ) );

type Run = { hook: string; context: string; status: string };

async function logOf( requestUtils: { rest: ( options: object ) => Promise< unknown > }, hook: string ): Promise< Run[] > {
	const result = ( await requestUtils.rest( { path: '/performant-cron/v1/log', params: { hook } } ) ) as { runs: Run[] };
	return result.runs.filter( ( run ) => run.hook === hook );
}

test.describe( 'Remove an orphaned event', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => {
		clearDebugLog();
		e2eRemove( 'add' );
	} );

	test.afterEach( () => {
		e2eRemove( 'remove' );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'only orphaned events have Remove, and they have no Run now', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const orphan = ( await rowsFor( page, 'perfcron_e2e_remove_daily', 1 ) ).first();
		await expect( orphan.getByRole( 'button', { name: 'Remove' } ) ).toBeVisible();
		await expect( orphan.getByRole( 'button', { name: 'Run now' } ) ).toHaveCount( 0 );

		const core = ( await rowsFor( page, 'wp_version_check', 1 ) ).first();
		await expect( core.getByRole( 'button', { name: 'Run now' } ) ).toBeVisible();
		await expect( core.getByRole( 'button', { name: 'Remove' } ) ).toHaveCount( 0 );
	} );

	test( 'lists exactly what will be removed and says why it looks orphaned; Cancel removes nothing', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const row = ( await rowsFor( page, 'perfcron_e2e_remove_once', 2 ) ).first();
		const nextRun = ( await row.locator( 'td' ).nth( 3 ).locator( '.perfcron-muted' ).textContent() ) ?? '';
		let deletes = 0;
		page.on( 'request', ( request ) => {
			if ( request.method() === 'POST' && /events(%2F|\/)delete/.test( request.url() ) ) {
				deletes++;
			}
		} );

		await row.getByRole( 'button', { name: 'Remove' } ).click();
		const dialog = page.getByRole( 'dialog', { name: 'Remove this event?' } );
		await expect( dialog ).toBeVisible();
		await expect( dialog ).toContainText( "no callback is registered for this hook on this screen's request" );
		await expect( dialog ).toContainText( 'only while cron runs' );
		const details = dialog.locator( 'dl' );
		await expect( details ).toContainText( 'perfcron_e2e_remove_once' );
		await expect( details ).toContainText( '"site-a"' );
		await expect( details ).toContainText( '"batch": 7' );
		await expect( details ).not.toContainText( 'site-b' );
		await expect( details ).toContainText( nextRun );
		await expect( details ).toContainText( 'Once' );
		await expect( dialog.getByRole( 'button', { name: 'Cancel' } ) ).toBeFocused();
		await test.info().attach( 'remove-dialog', { body: await page.screenshot(), contentType: 'image/png' } );

		await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( dialog ).toBeHidden();
		await expect( row.getByRole( 'button', { name: 'Remove' } ) ).toBeFocused();
		expect( deletes ).toBe( 0 );
		expect( left() ).toHaveLength( 3 );
	} );

	test( 'removes exactly that event, logs it, and says so', async ( { admin, page, requestUtils } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = await rowsFor( page, 'perfcron_e2e_remove_once', 2 );

		await rows.first().getByRole( 'button', { name: 'Remove' } ).click();
		await page.getByRole( 'dialog' ).getByRole( 'button', { name: 'Remove event' } ).click();

		const notice = page.locator( '#perfcron-events-notice' );
		await expect( notice ).toHaveText( 'Removed perfcron_e2e_remove_once.' );
		await expect( notice ).toBeFocused();
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first().locator( 'pre' ) ).toContainText( 'site-b' );
		await test.info().attach( 'after-remove', { body: await page.screenshot(), contentType: 'image/png' } );

		expect( left().filter( ( event ) => event.hook === 'perfcron_e2e_remove_once' ) ).toEqual( [
			{ hook: 'perfcron_e2e_remove_once', args: [ 'site-b' ], schedule: false },
		] );
		const log = await logOf( requestUtils, 'perfcron_e2e_remove_once' );
		expect( log.map( ( run ) => [ run.status, run.context ] ) ).toEqual( [ [ 'deleted', 'admin' ] ] );
	} );

	test( 'a repeating event says every future run goes', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const row = ( await rowsFor( page, 'perfcron_e2e_remove_daily', 1 ) ).first();

		await row.getByRole( 'button', { name: 'Remove' } ).click();
		const dialog = page.getByRole( 'dialog' );
		await expect( dialog.locator( 'dl' ) ).toContainText( 'Once Daily' );
		await expect( dialog ).toContainText( 'It repeats, so all its future runs are removed too.' );
		await dialog.getByRole( 'button', { name: 'Remove event' } ).click();

		await expect( page.locator( '#perfcron-events-notice' ) ).toHaveText( 'Removed perfcron_e2e_remove_daily.' );
		await expect( page.locator( '#perfcron-events tbody tr' ) ).toHaveCount( 0 );
		expect( left().filter( ( event ) => event.hook === 'perfcron_e2e_remove_daily' ) ).toEqual( [] );
	} );

	test( 'an event that is already gone shows the error in its row', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const row = ( await rowsFor( page, 'perfcron_e2e_remove_once', 2 ) ).first();
		e2eRemove( 'drop-once' );

		await row.getByRole( 'button', { name: 'Remove' } ).click();
		await page.getByRole( 'dialog' ).getByRole( 'button', { name: 'Remove event' } ).click();
		const result = row.getByRole( 'status' );
		await expect( result ).toHaveText( "Couldn't remove the event: This event is no longer scheduled. Reload the list." );
		await expect( result ).toHaveClass( /perfcron-run-failed/ );
		await expect( row.getByRole( 'button', { name: 'Remove' } ) ).toBeEnabled();
	} );

	test( 'works from the keyboard, and axe-core finds nothing serious', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const row = ( await rowsFor( page, 'perfcron_e2e_remove_daily', 1 ) ).first();
		const button = row.getByRole( 'button', { name: 'Remove' } );
		const dialog = page.getByRole( 'dialog' );

		await button.focus();
		await page.keyboard.press( 'Enter' );
		await expect( dialog.getByRole( 'button', { name: 'Cancel' } ) ).toBeFocused();
		await page.keyboard.press( 'Escape' );
		await expect( dialog ).toBeHidden();
		await expect( button ).toBeFocused();

		await page.keyboard.press( 'Enter' );
		await expect( dialog ).toBeVisible();
		await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
		expect( await seriousViolations( page ) ).toEqual( [] );

		await page.keyboard.press( 'Shift+Tab' );
		await expect( dialog.getByRole( 'button', { name: 'Remove event' } ) ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await expect( page.locator( '#perfcron-events-notice' ) ).toBeFocused();
		// The list reloads after a removal and its rows sit at half opacity until it is done; axe reads that as low contrast.
		await expect( page.locator( '#perfcron-events' ) ).not.toHaveAttribute( 'aria-busy', 'true' );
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
