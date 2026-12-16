import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eEdit, ourLogLines, readDebugLog, wpCli } from './utils/debug-log';

// #170, SPEC §7 ("edit schedule") and §9 component 3: Edit changes an event's next run and its
// recurrence through POST /events/edit, never its hook or args. The next run is site time.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=events`;
const LOG = `tools.php?page=${ SLUG }&tab=log`;
const HOOK = 'perfcron_e2e_edit';
const CORE_HOOK = 'wp_site_health_scheduled_check'; // Weekly, so no cron run moves it mid-test.

type Stored = { timestamp: number; schedule: string | false; args: string[] };
const stored = (): Stored[] => JSON.parse( e2eEdit( 'state' ) ) as Stored[];

/** The one row for a hook, found through the search so paging can't hide it. */
async function rowFor( page: Page, hook: string ) {
	await page.getByLabel( 'Search hooks' ).fill( hook );
	// Wait for the filtered list, so a row of the page before it can't be the one we find.
	const loaded = page.waitForResponse( ( response ) => response.url().includes( 'events' ) && response.url().includes( 'search=' ) );
	await page.getByRole( 'button', { name: 'Filter' } ).click();
	await loaded;
	const rows = shownRow( page, hook );
	await expect( rows ).toHaveCount( 1 );
	return rows.first();
}

/** The row for a hook as the table shows it now, without filtering again. */
const shownRow = ( page: Page, hook: string ) => page.locator( '#perfcron-events tbody tr', { has: page.locator( 'code', { hasText: new RegExp( `^${ hook }$` ) } ) } );

/** The core event's next run and recurrence, as WP-CLI lists them. */
function coreEvent(): string {
	const list = JSON.parse( wpCli( 'cron event list --fields=hook,next_run_gmt,recurrence --format=json' ) ) as { hook: string }[];
	return JSON.stringify( list.filter( ( event ) => event.hook === CORE_HOOK ) );
}

test.describe( 'Edit an event', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => {
		clearDebugLog();
		e2eEdit( 'add' );
	} );

	test.afterEach( () => {
		e2eEdit( 'remove' );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'a daily event becomes hourly at a new time, once, and the edit is logged', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const row = await rowFor( page, HOOK );
		await expect( row ).toContainText( 'Once Daily' );
		await row.getByRole( 'button', { name: 'Edit', exact: true } ).click();

		const dialog = page.getByRole( 'dialog', { name: `Edit the schedule of ${ HOOK }` } );
		await expect( dialog.getByLabel( 'Next run' ) ).toBeFocused();
		await expect( dialog.getByLabel( 'Recurrence' ) ).toHaveValue( 'daily' );
		await dialog.getByLabel( 'Next run' ).fill( '2027-01-10T09:30' );
		await dialog.getByLabel( 'Recurrence' ).selectOption( 'hourly' );
		await dialog.getByRole( 'button', { name: 'Save' } ).click();
		await expect( dialog ).toHaveCount( 0 );

		const fresh = shownRow( page, HOOK );
		await expect( fresh ).toContainText( 'Once Hourly' );
		await expect( fresh ).toContainText( '2027-01-10 09:30:00' );
		await expect( fresh.locator( '.perfcron-run-result' ) ).toHaveText( `Saved ${ HOOK }.` );
		expect( stored() ).toEqual( [ { timestamp: 1799573400, schedule: 'hourly', args: [ 'x' ] } ] );

		await admin.visitAdminPage( LOG );
		await page.getByLabel( 'Hook', { exact: true } ).selectOption( HOOK );
		await page.getByRole( 'button', { name: 'Refresh' } ).click();
		await expect( page.locator( '#perfcron-log tbody tr' ) ).toHaveCount( 1 );
		await expect( page.locator( '#perfcron-log tbody tr' ) ).toContainText( 'Edited' );
	} );

	test( 'the next run is site time, on the far side of a DST change too', async ( { admin, page } ) => {
		// Now is CET (+01:00); 1 July 2027 is CEST (+02:00): 12:00 there is 10:00 UTC.
		e2eEdit( 'tz', 'Europe/Berlin' );
		await admin.visitAdminPage( SCREEN );
		const row = await rowFor( page, HOOK );
		await row.getByRole( 'button', { name: 'Edit', exact: true } ).click();
		const dialog = page.getByRole( 'dialog' );
		await expect( dialog ).toContainText( 'Site time (Europe/Berlin).' );
		await dialog.getByLabel( 'Next run' ).fill( '2027-07-01T12:00' );
		await dialog.getByRole( 'button', { name: 'Save' } ).click();
		await expect( dialog ).toHaveCount( 0 );

		expect( stored() ).toEqual( [ { timestamp: 1814436000, schedule: 'daily', args: [ 'x' ] } ] );
		await expect( shownRow( page, HOOK ) ).toContainText( '2027-07-01 12:00:00' );
	} );

	test( 'a core event asks first; Cancel changes nothing; Save anyway saves', async ( { admin, page } ) => {
		const before = coreEvent();
		await admin.visitAdminPage( SCREEN );
		const row = await rowFor( page, CORE_HOOK );
		const edit = row.getByRole( 'button', { name: 'Edit', exact: true } );
		await edit.click();
		const dialog = page.getByRole( 'dialog' );
		await dialog.getByRole( 'button', { name: 'Save' } ).click();
		await expect( dialog ).toContainText( 'This event belongs to WordPress core.' );
		await expect( dialog.getByRole( 'button', { name: 'Save anyway' } ) ).toBeFocused();
		await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( dialog ).toHaveCount( 0 );
		await expect( edit ).toBeFocused();
		expect( coreEvent() ).toBe( before );

		// Save anyway with the values as they were: the event comes back unchanged, under a new log row.
		await edit.click();
		await dialog.getByRole( 'button', { name: 'Save' } ).click();
		await dialog.getByRole( 'button', { name: 'Save anyway' } ).click();
		await expect( dialog ).toHaveCount( 0 );
		await expect( shownRow( page, CORE_HOOK ).locator( '.perfcron-run-result' ) ).toHaveText( `Saved ${ CORE_HOOK }.` );
		expect( coreEvent() ).toBe( before );
	} );

	test( 'works by keyboard alone, and the open dialog has no serious axe-core violation', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const row = await rowFor( page, HOOK );
		await row.getByRole( 'button', { name: 'Edit', exact: true } ).focus();
		await page.keyboard.press( 'Enter' );
		const dialog = page.getByRole( 'dialog' );
		const when = dialog.getByLabel( 'Next run' );
		await expect( when ).toBeFocused();

		await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
		const violations = await page.evaluate( async () => {
			// @ts-expect-error axe is injected above.
			const result = await window.axe.run( 'dialog' );
			return result.violations
				.filter( ( v: { impact: string } ) => [ 'serious', 'critical' ].includes( v.impact ) )
				.map( ( v: { id: string; nodes: unknown[] } ) => `${ v.id } (${ v.nodes.length })` );
		} );
		expect( violations ).toEqual( [] );

		await when.fill( '2027-01-11T08:15' );
		// Tab steps through the date and time's own fields first, then leaves for Recurrence.
		const recurrence = dialog.getByLabel( 'Recurrence' );
		for ( let i = 0; i < 10 && ! ( await recurrence.evaluate( ( select ) => select === document.activeElement ) ); i++ ) {
			await page.keyboard.press( 'Tab' );
		}
		await expect( recurrence ).toBeFocused();
		await page.keyboard.press( 'Tab' );
		await expect( dialog.getByRole( 'button', { name: 'Save' } ) ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await expect( dialog ).toHaveCount( 0 );

		const fresh = shownRow( page, HOOK );
		await expect( fresh.getByRole( 'button', { name: 'Edit', exact: true } ) ).toBeFocused();
		expect( stored() ).toEqual( [ { timestamp: 1799655300, schedule: 'daily', args: [ 'x' ] } ] );
	} );
} );
