import { test, expect, type Page, type Request } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eDelete, ourLogLines, readDebugLog, wpCli } from './utils/debug-log';

// #176, SPEC §7 and §9 component 3: every event that still has a handler has a Delete button. It
// uses Remove's dialog and route (POST /events/delete), lists exactly what goes, says the owner
// may schedule it again (or that core owns it), and deletes only that event, whatever the shape of
// its args (SPEC §12 P12). Only the row leaves the table; the write is logged by EventActions.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=events`;
const OWNER = 'Must-use plugin: perfcron-e2e-delete.php';

type Left = { hook: string; args: unknown; schedule: string | false };
const left = ( hook: string ): Left[] => ( JSON.parse( e2eDelete( 'list' ) ) as Left[] ).filter( ( event ) => event.hook === hook );

type Run = { hook: string; context: string; status: string };

async function deletedRows( requestUtils: { rest: ( options: object ) => Promise< unknown > }, hook: string ): Promise< number > {
	const result = ( await requestUtils.rest( { path: '/performant-cron/v1/log', params: { hook } } ) ) as { runs: Run[] };
	return result.runs.filter( ( run ) => run.hook === hook && run.status === 'deleted' && run.context === 'admin' ).length;
}

/** The rows for a hook, found through the search so paging can't hide them. */
async function rowsFor( page: Page, hook: string, count: number ) {
	await page.getByLabel( 'Search hooks' ).fill( hook );
	await page.getByRole( 'button', { name: 'Filter' } ).click();
	const rows = page.locator( '#perfcron-events tbody tr' );
	await expect( rows ).toHaveCount( count );
	return rows;
}

/** Every POST /events/delete the page sends. */
function deleteRequests( page: Page ): Request[] {
	const sent: Request[] = [];
	page.on( 'request', ( request ) => {
		if ( request.method() === 'POST' && /events(%2F|\/)delete/.test( request.url() ) ) {
			sent.push( request );
		}
	} );
	return sent;
}

const deleteButton = ( row: ReturnType< Page[ 'locator' ] > ) => row.getByRole( 'button', { name: 'Delete', exact: true } );

test.describe( 'Delete an event', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => {
		clearDebugLog();
		e2eDelete( 'add' );
	} );

	test.afterEach( () => {
		e2eDelete( 'remove' );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'lists exactly what goes and who may put it back; Cancel deletes nothing', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = await rowsFor( page, 'perfcron_e2e_delete_keyed', 2 );
		const row = rows.filter( { has: page.locator( 'pre', { hasText: '"target"' } ) } );
		await expect( row.locator( 'td' ).nth( 1 ) ).toHaveText( OWNER );
		const nextRun = ( await row.locator( 'td' ).nth( 3 ).locator( '.perfcron-muted' ).textContent() ) ?? '';
		const sent = deleteRequests( page );

		await deleteButton( row ).click();
		const dialog = page.getByRole( 'dialog', { name: 'Delete this event?' } );
		await expect( dialog ).toBeVisible();
		const details = dialog.locator( 'dl' );
		await expect( details ).toContainText( 'perfcron_e2e_delete_keyed' );
		await expect( details ).toContainText( '"site": "target"' );
		await expect( details ).toContainText( '"batch": 7' );
		await expect( details ).not.toContainText( 'sibling' );
		await expect( details ).toContainText( nextRun );
		await expect( details ).toContainText( 'Once' );
		await expect( dialog ).toContainText( `${ OWNER } may schedule this event again the next time it loads.` );
		await expect( dialog ).not.toContainText( 'orphaned' );
		await expect( dialog.getByRole( 'button', { name: 'Cancel' } ) ).toBeFocused();
		await test.info().attach( 'delete-dialog', { body: await page.screenshot(), contentType: 'image/png' } );

		await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( dialog ).toBeHidden();
		await expect( deleteButton( row ) ).toBeFocused();
		await expect( rows ).toHaveCount( 2 );
		expect( sent ).toHaveLength( 0 );
		expect( left( 'perfcron_e2e_delete_keyed' ) ).toHaveLength( 2 );
	} );

	test( 'a repeating event: the dialog shows its recurrence; it goes from the tab, WP-CLI and into the log', async ( { admin, page, requestUtils } ) => {
		const logged = await deletedRows( requestUtils, 'perfcron_e2e_delete_daily' );
		await admin.visitAdminPage( SCREEN );
		const rows = await rowsFor( page, 'perfcron_e2e_delete_daily', 1 );

		await deleteButton( rows.first() ).click();
		const dialog = page.getByRole( 'dialog' );
		await expect( dialog.locator( 'dl' ) ).toContainText( 'Once Daily' );
		await expect( dialog ).toContainText( 'It repeats, so all its future runs are removed too.' );
		await expect( dialog ).toContainText( `${ OWNER } may schedule this event again the next time it loads.` );
		await dialog.getByRole( 'button', { name: 'Delete event' } ).click();

		await expect( page.locator( '#perfcron-events-notice' ) ).toHaveText( 'Deleted perfcron_e2e_delete_daily.' );
		await expect( rows ).toHaveCount( 0 );
		// The page is empty, so focus goes to the table's caption.
		await expect( page.locator( '#perfcron-events caption' ) ).toBeFocused();
		expect( left( 'perfcron_e2e_delete_daily' ) ).toEqual( [] );
		expect( wpCli( 'cron event list --fields=hook --format=csv' ) ).not.toContain( 'perfcron_e2e_delete_daily' );
		expect( await deletedRows( requestUtils, 'perfcron_e2e_delete_daily' ) ).toBe( logged + 1 );
	} );

	// SPEC §12 P12: each argument shape deletes exactly that event; the sibling with other args stays.
	const shapes: Array< [ string, string, unknown, unknown ] > = [
		[ 'no args', 'perfcron_e2e_delete_none', [], [ 'sibling' ] ],
		[ 'a scalar', 'perfcron_e2e_delete_scalar', [ 'target' ], [ 'sibling' ] ],
		[ 'a nested array', 'perfcron_e2e_delete_nested', [ [ 'target', { ids: [ 1, 2 ] } ] ], [ [ 'sibling', { ids: [ 1, 2 ] } ] ] ],
		[ 'keyed args', 'perfcron_e2e_delete_keyed', { site: 'target', batch: 7 }, { site: 'sibling', batch: 7 } ],
	];
	for ( const [ name, hook, target, sibling ] of shapes ) {
		test( `${ name }: deletes exactly that event and moves focus to the next row`, async ( { admin, page, requestUtils } ) => {
			const logged = await deletedRows( requestUtils, hook );
			await admin.visitAdminPage( SCREEN );
			const rows = await rowsFor( page, hook, 2 );
			// The target runs an hour ahead, its sibling two: the target is the first row.
			const row = rows.first();
			await expect( row.locator( 'td' ).nth( 4 ) ).not.toContainText( 'sibling' );

			await deleteButton( row ).click();
			await page.getByRole( 'dialog' ).getByRole( 'button', { name: 'Delete event' } ).click();

			await expect( page.locator( '#perfcron-events-notice' ) ).toHaveText( `Deleted ${ hook }.` );
			await expect( rows ).toHaveCount( 1 );
			await expect( rows.first() ).toContainText( 'sibling' );
			await expect( rows.first().getByRole( 'button', { name: 'Run now' } ) ).toBeFocused();
			expect( left( hook ) ).toEqual( [ { hook, args: sibling, schedule: false } ] );
			expect( left( hook ) ).not.toContainEqual( { hook, args: target, schedule: false } );
			expect( await deletedRows( requestUtils, hook ) ).toBe( logged + 1 );
		} );
	}

	test( 'the last row: with no next row, focus goes to the caption and the other rows stay', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = await rowsFor( page, 'perfcron_e2e_delete_scalar', 2 );

		await deleteButton( rows.last() ).click();
		await page.getByRole( 'dialog' ).getByRole( 'button', { name: 'Delete event' } ).click();

		await expect( page.locator( '#perfcron-events-notice' ) ).toHaveText( 'Deleted perfcron_e2e_delete_scalar.' );
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).not.toContainText( 'sibling' );
		await expect( page.locator( '#perfcron-events caption' ) ).toBeFocused();
	} );

	test( 'an event that is already gone: the error shows in its row and the row stays', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = await rowsFor( page, 'perfcron_e2e_delete_scalar', 2 );
		const row = rows.first();
		e2eDelete( 'drop' );

		await deleteButton( row ).click();
		await page.getByRole( 'dialog' ).getByRole( 'button', { name: 'Delete event' } ).click();
		const result = row.getByRole( 'status' );
		await expect( result ).toHaveText( "Couldn't delete the event: This event is no longer scheduled. Reload the list." );
		await expect( result ).toHaveClass( /perfcron-run-failed/ );
		await expect( rows ).toHaveCount( 2 );
		await expect( deleteButton( row ) ).toBeFocused();
	} );

	test( 'a core event says so, and the route gets its confirmation', async ( { admin, page } ) => {
		// Core schedules this one again on the next page load, so deleting it changes nothing for long.
		const hook = 'wp_privacy_delete_old_export_files';
		await admin.visitAdminPage( SCREEN );
		const row = ( await rowsFor( page, hook, 1 ) ).first();
		const sent = deleteRequests( page );

		await deleteButton( row ).click();
		const dialog = page.getByRole( 'dialog' );
		await expect( dialog ).toContainText( 'This event belongs to WordPress core.' );
		await expect( dialog ).not.toContainText( 'may schedule this event again' );
		await dialog.getByRole( 'button', { name: 'Delete event' } ).click();

		await expect( page.locator( '#perfcron-events-notice' ) ).toHaveText( `Deleted ${ hook }.` );
		expect( sent ).toHaveLength( 1 );
		expect( sent[ 0 ].postDataJSON() ).toMatchObject( { confirmed: true } );
	} );

	test( 'works from the keyboard, and axe-core finds nothing serious', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = await rowsFor( page, 'perfcron_e2e_delete_scalar', 2 );
		const button = deleteButton( rows.first() );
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
		await expect( dialog.getByRole( 'button', { name: 'Delete event' } ) ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first().getByRole( 'button', { name: 'Run now' } ) ).toBeFocused();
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
