import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eDelete, ourLogLines, readDebugLog } from './utils/debug-log';

// F10 bulk delete (#340): tick rows, pick Delete, Apply; one dialog lists exactly the ticked events,
// then POST /events/delete-many deletes those and nothing else (SPEC §12 P12). Reuses Delete's fixture:
// each hook has a target and a sibling with other args.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=events`;

type Left = { hook: string; args: unknown };
const left = (): Left[] => JSON.parse( e2eDelete( 'list' ) ) as Left[];

test.describe( 'Bulk delete events', () => {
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

	test( 'tick two events, Apply Delete: the dialog lists both, then both go and it is announced', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		// The bulk bar adds no second status region: the list's state stays the page's only one.
		await page.getByLabel( 'Search hooks' ).fill( 'perfcron_e2e_no_such_hook' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( page.locator( '#perfcron-events tbody tr' ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No events match these filters.' );

		await page.getByLabel( 'Search hooks' ).fill( 'perfcron_e2e_delete_' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		const rows = page.locator( '#perfcron-events tbody tr' );
		await expect( rows ).toHaveCount( 9 );

		// Apply with nothing ticked does nothing but say so.
		await page.getByLabel( 'Select bulk action' ).selectOption( 'delete' );
		await page.getByRole( 'button', { name: 'Apply' } ).click();
		await expect( page.locator( '#perfcron-bulk-message' ) ).toHaveText( 'Select one or more events.' );
		await expect( page.getByRole( 'dialog' ) ).toHaveCount( 0 );

		const nested = rows.filter( { hasText: 'perfcron_e2e_delete_nested' } ).filter( { has: page.locator( 'pre', { hasText: '"target"' } ) } );
		const keyed = rows.filter( { hasText: 'perfcron_e2e_delete_keyed' } ).filter( { has: page.locator( 'pre', { hasText: '"target"' } ) } );
		await nested.getByRole( 'checkbox' ).check();
		await keyed.getByRole( 'checkbox' ).check();
		await page.getByRole( 'button', { name: 'Apply' } ).click();

		const dialog = page.getByRole( 'dialog', { name: 'Delete 2 events?' } );
		await expect( dialog ).toBeVisible();
		await expect( dialog.locator( 'dl' ) ).toHaveCount( 2 );
		await expect( dialog ).toContainText( 'perfcron_e2e_delete_nested' );
		await expect( dialog ).toContainText( 'perfcron_e2e_delete_keyed' );
		await expect( dialog ).toContainText( '"site": "target"' );
		await expect( dialog ).not.toContainText( 'sibling' );
		await expect( dialog ).toContainText( 'may schedule this event again the next time it loads.' );
		await expect( dialog.getByRole( 'button', { name: 'Cancel' } ) ).toBeFocused();
		await test.info().attach( 'bulk-delete-dialog', { body: await page.screenshot(), contentType: 'image/png' } );

		await dialog.getByRole( 'button', { name: 'Delete events' } ).click();

		await expect( page.locator( '#perfcron-events-notice' ) ).toHaveText( 'Deleted 2 events.' );
		await expect( rows ).toHaveCount( 7 );
		await expect( page.locator( '#perfcron-events caption' ) ).toBeFocused();
		const remaining = left();
		expect( remaining ).toHaveLength( 7 );
		expect( remaining.filter( ( event ) => JSON.stringify( event.args ).includes( 'target' ) && /nested|keyed/.test( event.hook ) ) ).toEqual( [] );
		expect( remaining.filter( ( event ) => /nested|keyed/.test( event.hook ) ) ).toHaveLength( 2 );
	} );
} );
