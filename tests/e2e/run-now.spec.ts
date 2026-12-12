import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eRunNow, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F3 and §12 (P1 / F3, F3 fallback): Run now on the Events screen runs the hook with its
// arguments, never moves or duplicates the event, falls back to running inline when the site
// can't call itself, shows "Failed" for a hook that throws, and asks first for core's events.
const SCREEN = 'tools.php?page=performant-cron-manager';

type State = {
	next: number;
	count: number;
	ran: { args: unknown[] } | null;
	log: { hook: string; status: string; context: string; error: string | null }[];
};

function state(): State {
	return JSON.parse( e2eRunNow( 'state' ) ) as State;
}

test.describe( 'Run now', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'performant-cron-manager' );
	} );

	test.beforeEach( () => {
		e2eRunNow( 'add' );
		clearDebugLog();
	} );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test.afterAll( () => e2eRunNow( 'remove' ) );

	async function runRow( admin, page, hook: string ) {
		await admin.visitAdminPage( SCREEN );
		await page.getByLabel( 'Search hooks' ).fill( hook );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		const row = page.locator( '#perfcron-events tbody tr', { hasText: hook } );
		await expect( row ).toHaveCount( 1 );
		await row.getByRole( 'button', { name: `Run now: ${ hook }` } ).click();
	}

	test( 'runs the hook with its arguments and keeps the schedule', async ( { admin, page } ) => {
		const before = state();
		await runRow( admin, page, 'perfcron_e2e_run' );

		const result = page.locator( '#perfcron-run-result' );
		await expect( result ).toHaveText( 'perfcron_e2e_run: Ran in a background request.' );
		await expect( result ).toHaveClass( /notice-success/ );

		const after = state();
		expect( after.ran ).toEqual( { args: [ 'alpha', 2 ] } );
		expect( after.next ).toBe( before.next );
		expect( after.count ).toBe( 1 );
		expect( after.log ).toEqual( [ { hook: 'perfcron_e2e_run', status: 'ok', context: 'run_now_loopback', error: null } ] );
	} );

	test( 'runs inline when the loopback is blocked', async ( { admin, page } ) => {
		e2eRunNow( 'block' );
		const before = state();
		await runRow( admin, page, 'perfcron_e2e_run' );

		await expect( page.locator( '#perfcron-run-result' ) ).toHaveText(
			"perfcron_e2e_run: Ran directly because this site can't call itself; see Diagnosis."
		);
		const after = state();
		expect( after.ran ).toEqual( { args: [ 'alpha', 2 ] } );
		expect( after.next ).toBe( before.next );
		expect( after.count ).toBe( 1 );
		expect( after.log ).toEqual( [ { hook: 'perfcron_e2e_run', status: 'ok', context: 'run_now_inline', error: null } ] );
	} );

	test( 'shows Failed with the message when the hook throws', async ( { admin, page } ) => {
		await runRow( admin, page, 'perfcron_e2e_fatal' );

		const result = page.locator( '#perfcron-run-result' );
		await expect( result ).toContainText( /^Failed: perfcron_e2e_fatal: Error: perfcron e2e failure \(perfcron-e2e-run-now\.php:\d+\)/ );
		await expect( result ).toHaveClass( /notice-error/ );
		await expect( page.getByRole( 'button', { name: 'Run now: perfcron_e2e_fatal' } ) ).toBeEnabled();
		expect( state().log ).toMatchObject( [ { hook: 'perfcron_e2e_fatal', status: 'failed' } ] );
	} );

	test( "asks before running core's events, and runs nothing when dismissed", async ( { admin, page } ) => {
		const dialogs: string[] = [];
		page.once( 'dialog', ( dialog ) => {
			dialogs.push( dialog.message() );
			return dialog.dismiss();
		} );
		await runRow( admin, page, 'delete_expired_transients' );
		await expect( page.locator( '#perfcron-run-result' ) ).toHaveText( 'delete_expired_transients was not run.' );
		expect( dialogs ).toEqual( [ 'This event belongs to WordPress core. Confirm to run it.' ] );
		expect( state().log ).toEqual( [] );

		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page.getByRole( 'button', { name: 'Run now: delete_expired_transients' } ).click();
		await expect( page.locator( '#perfcron-run-result' ) ).toHaveText( 'delete_expired_transients: Ran in a background request.' );
		expect( state().log ).toMatchObject( [ { hook: 'delete_expired_transients', status: 'ok' } ] );
	} );
} );
