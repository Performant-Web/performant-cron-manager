import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eAddEvent, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F10 (#339): the Add event form on the Events tab sends POST /events/add. A valid event
// is added and listed; invalid JSON is refused beside Arguments; a hook nothing handles is added
// only after its warning and "Add anyway".
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=events`;
const HOOK = 'perfcron_e2e_added';
const ORPHAN = 'perfcron_e2e_added_orphan';
// A first run far ahead, so no cron run during the test moves or runs the event.
const FIRST_RUN = '2030-01-10T09:30';

type Stored = { hook: string; timestamp: number; schedule: string | false; args: unknown[] };
const stored = (): Stored[] => JSON.parse( e2eAddEvent( 'state' ) ) as Stored[];

/** The one row for a hook, found through the search so paging can't hide it. */
async function rowFor( page: Page, hook: string ) {
	await page.getByLabel( 'Search hooks' ).fill( hook );
	const loaded = page.waitForResponse( ( response ) => response.url().includes( 'events' ) && response.url().includes( 'search=' ) );
	await page.getByRole( 'button', { name: 'Filter' } ).click();
	await loaded;
	const rows = page.locator( '#perfcron-events tbody tr', { has: page.locator( 'code', { hasText: new RegExp( `^${ hook }$` ) } ) } );
	await expect( rows ).toHaveCount( 1 );
	return rows.first();
}

test.describe( 'Add an event', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => {
		clearDebugLog();
		e2eAddEvent( 'add' );
	} );

	test.afterEach( () => {
		e2eAddEvent( 'remove' );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'adds an hourly event, refuses invalid JSON beside Arguments, and adds an orphaned hook after its warning', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const toggle = page.locator( '#perfcron-add-event-toggle' );
		const form = page.locator( '#perfcron-add-event' );
		await expect( form ).toBeHidden();
		await expect( toggle ).toHaveAttribute( 'aria-expanded', 'false' );
		await toggle.click();
		await expect( form ).toBeVisible();
		await expect( form.getByLabel( 'Hook' ) ).toBeFocused();
		await expect( form.getByLabel( 'Recurrence' ).locator( 'option' ).first() ).toHaveText( 'Once' );

		// A valid hourly event with [1].
		await form.getByLabel( 'Hook' ).fill( HOOK );
		await form.getByLabel( 'Arguments' ).fill( '[1]' );
		await form.getByLabel( 'First run' ).fill( FIRST_RUN );
		await form.getByLabel( 'Recurrence' ).selectOption( 'hourly' );
		await form.getByRole( 'button', { name: 'Add event' } ).click();

		await expect( page.locator( '#perfcron-add-event-result' ) ).toHaveText( `Added ${ HOOK }.` );
		await expect( page.locator( '#a11y-speak-polite' ) ).toContainText( `Added ${ HOOK }.` );
		await expect( form ).toBeHidden();
		await expect( toggle ).toBeFocused();
		expect( stored() ).toEqual( [ expect.objectContaining( { hook: HOOK, schedule: 'hourly', args: [ 1 ] } ) ] );
		const row = await rowFor( page, HOOK );
		await expect( row ).toContainText( 'Hourly' );
		await expect( row ).toContainText( '1 argument' );
		expect( JSON.parse( ( await row.locator( 'pre' ).textContent() ) ?? '' ) ).toEqual( [ 1 ] );

		// Invalid JSON: the message beside Arguments, focus there, nothing added.
		await toggle.click();
		await expect( form.getByLabel( 'Hook' ) ).toHaveValue( '' );
		await form.getByLabel( 'Hook' ).fill( HOOK );
		await form.getByLabel( 'Arguments' ).fill( '[1,' );
		await form.getByRole( 'button', { name: 'Add event' } ).click();
		await expect( page.locator( '#perfcron-add-args-error' ) ).toContainText( 'JSON array' );
		await expect( form.getByLabel( 'Arguments' ) ).toBeFocused();
		await expect( form.getByLabel( 'Arguments' ) ).toHaveAttribute( 'aria-invalid', 'true' );
		await expect( form ).toBeVisible();
		expect( stored() ).toHaveLength( 1 );

		// A hook nothing handles: the warning first, then "Add anyway" adds it.
		await form.getByLabel( 'Hook' ).fill( ORPHAN );
		await form.getByLabel( 'Arguments' ).fill( '' );
		await form.getByLabel( 'First run' ).fill( FIRST_RUN );
		await form.getByRole( 'button', { name: 'Add event' } ).click();
		await expect( page.locator( '#perfcron-add-event-notice' ) ).toContainText( 'Nothing handles this event' );
		await expect( page.locator( '#perfcron-add-args-error' ) ).toBeHidden();
		expect( stored().filter( ( event ) => event.hook === ORPHAN ) ).toHaveLength( 0 );
		const anyway = form.getByRole( 'button', { name: 'Add anyway' } );
		await expect( anyway ).toBeFocused();
		await anyway.click();
		await expect( page.locator( '#perfcron-add-event-result' ) ).toHaveText( `Added ${ ORPHAN }.` );
		expect( stored().filter( ( event ) => event.hook === ORPHAN ) ).toEqual( [ expect.objectContaining( { schedule: false, args: [] } ) ] );
		await rowFor( page, ORPHAN );
	} );
} );
