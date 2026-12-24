import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eLog, ourLogLines, readDebugLog } from './utils/debug-log';
import { expectEveryCellLabelled } from './utils/labels';

// SPEC §8 F10 (#337): the Schedules section of the Settings tab adds and removes custom schedules,
// and shows the route's refusal for a name WordPress already uses.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=settings`;
const NAME = 'every_ten_minutes';

test.describe( 'Schedules section', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => {
		clearDebugLog();
		e2eLog( 'add' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		e2eLog( 'remove' );
		await requestUtils.rest( { path: '/performant-cron/v1/schedules/delete', method: 'POST', data: { name: NAME } } ).catch( () => undefined );
	} );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'adds a schedule, removes it, and refuses a name WordPress uses', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const table = page.locator( '#perfcron-schedules' );
		await expect( page.getByRole( 'heading', { name: 'Schedules', level: 2 } ) ).toBeVisible();
		await expect( table.locator( 'tr[data-name="hourly"]' ) ).toContainText( 'WordPress' );
		await expect( page.getByText( 'No custom schedules yet.' ) ).toBeVisible();

		const form = page.locator( '#perfcron-schedule-add' );
		await form.getByLabel( 'Name' ).fill( NAME );
		await form.getByLabel( 'Label' ).fill( 'Every ten minutes' );
		await form.getByLabel( 'Interval' ).fill( '10' );
		await form.getByLabel( 'Unit' ).selectOption( { label: 'minutes' } );
		await form.getByRole( 'button', { name: 'Add schedule' } ).click();

		const row = table.locator( `tr[data-name="${ NAME }"]` );
		await expect( row ).toContainText( 'Every 10 minutes' );
		await expect( row ).toContainText( 'Custom' );
		await expect( page.locator( '#perfcron-schedule-add-result' ) ).toHaveText( 'Added Every ten minutes.' );
		await expect( page.getByText( 'No custom schedules yet.' ) ).toBeHidden();

		page.once( 'dialog', ( dialog ) => {
			expect( dialog.message() ).toBe( 'Remove the schedule Every ten minutes?' );
			return dialog.accept();
		} );
		await row.getByRole( 'button', { name: 'Remove' } ).click();
		await expect( row ).toHaveCount( 0 );
		await expect( page.locator( '#perfcron-schedules-state' ) ).toHaveText( 'Removed Every ten minutes.' );
		await expect( table.locator( 'caption' ) ).toBeFocused();

		await form.getByLabel( 'Name' ).fill( 'daily' );
		await form.getByLabel( 'Label' ).fill( 'Daily' );
		await form.getByLabel( 'Interval' ).fill( '1' );
		await form.getByLabel( 'Unit' ).selectOption( { label: 'days' } );
		await form.getByRole( 'button', { name: 'Add schedule' } ).click();
		await expect( page.locator( '#perfcron-schedule-add-result' ) ).toHaveText( /already has a schedule called daily/ );
		await expect( table.locator( 'tr[data-name="daily"]' ) ).toHaveCount( 1 );
	} );

	test( 'at 390 px every row is labelled, with no custom schedules', async ( { admin, page } ) => {
		await page.setViewportSize( { width: 390, height: 844 } );
		await admin.visitAdminPage( SCREEN );
		// No custom schedules (the test above removes its own): the note shows, and the core rows still stack.
		await expect( page.getByText( 'No custom schedules yet.' ) ).toBeVisible();
		await expectEveryCellLabelled( page.locator( '#perfcron-schedules' ) );
	} );
} );
