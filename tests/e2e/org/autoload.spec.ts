import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eNoNags, e2eRunNow, ourLogLines, readDebugLog, wpCli } from '../utils/debug-log';

// Org pain suite (factory QUALITY §3 autoload.spec). SPEC §9 Data, §6.4, §10: activation and the
// main flows grow the autoloaded options by at most 2 KB, and only the tiny status options SPEC §9
// marks as autoloaded are. Core's own options (the `cron` option grows with events) aren't ours,
// so only `perfcron_` options and our transients count.
const SLUG = 'performant-cron-manager';
const FIXTURE = `wp-content/plugins/${ SLUG }/tests/e2e/fixtures/autoload.php`;
const BUDGET = 2048;
// perfcron_schedules: SPEC §9 row 17 (#347). perfcron_dashboard_widget: DashboardWidget's copy of its setting (SPEC §9 Data).
const AUTOLOADED = [ 'perfcron_alert_state', 'perfcron_dashboard_widget', 'perfcron_last_tick', 'perfcron_schedules' ];
const NOT_AUTOLOADED = [ 'perfcron_db_version', 'perfcron_paused_hooks', 'perfcron_settings' ];

type Measure = { autoloaded: Record< string, number >; stored: string[] };
type Admin = { visitAdminPage: ( path: string ) => Promise< unknown > };

function autoload( action: 'measure' | 'add-big' | 'remove-big' ): string {
	return wpCli( `eval-file ${ FIXTURE } ${ action }` );
}

const measure = (): Measure => JSON.parse( autoload( 'measure' ) ) as Measure;

/** Our autoloaded options and their sizes: `perfcron_` options and `perfcron_` transients. */
function ours( m: Measure ): Record< string, number > {
	return Object.fromEntries(
		Object.entries( m.autoloaded ).filter( ( [ name ] ) => name.startsWith( 'perfcron_' ) || name.startsWith( '_transient_perfcron_' ) )
	);
}

const total = ( sizes: Record< string, number > ): number => Object.values( sizes ).reduce( ( sum, size ) => sum + size, 0 );

/** What breaks the budget or SPEC §9 between two measures; empty when all is well. */
function problems( before: Measure, after: Measure ): string[] {
	const found: string[] = [];
	const growth = total( ours( after ) ) - total( ours( before ) );
	if ( growth > BUDGET ) {
		found.push( `autoloaded options of ours grew by ${ growth } bytes (budget ${ BUDGET })` );
	}
	const unexpected = Object.keys( ours( after ) ).filter( ( name ) => ! AUTOLOADED.includes( name ) );
	if ( unexpected.length ) {
		found.push( `autoloaded but SPEC §9 says not: ${ unexpected.join( ', ' ) }` );
	}
	return found;
}

function listing( sizes: Record< string, number > ): string {
	return Object.entries( sizes ).map( ( [ name, size ] ) => `${ name }\t${ size } bytes` ).join( '\n' ) || '(none)';
}

/** Find the Run now spec's hourly test event on the Events screen. */
async function testEventRow( page: Page, admin: Admin ) {
	await admin.visitAdminPage( `tools.php?page=${ SLUG }&tab=events` );
	await page.getByLabel( 'Search hooks' ).fill( 'perfcron_e2e_run_ok' );
	await page.getByRole( 'button', { name: 'Filter' } ).click();
	const row = page.locator( '#perfcron-events tbody tr' );
	await expect( row ).toHaveCount( 1 );
	return row;
}

test.describe( 'Autoloaded options', () => {
	test.beforeEach( () => {
		clearDebugLog();
	} );

	test.afterEach( async ( { requestUtils } ) => {
		e2eNoNags( 'healthy' );
		e2eRunNow( 'remove' );
		autoload( 'remove-big' );
		await requestUtils.activatePlugin( SLUG );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'activation and the main flows grow them by at most 2 KB, and only SPEC §9\'s are ours', async ( { admin, page, requestUtils } ) => {
		test.setTimeout( 200_000 );

		// Before activation: no data of ours left from earlier specs either.
		expect( wpCli( `plugin uninstall ${ SLUG } --deactivate --skip-delete 2>&1` ) ).toContain( 'Success' );
		const before = measure();
		expect( ours( before ) ).toEqual( {} );

		await test.step( 'activate', async () => {
			await requestUtils.activatePlugin( SLUG );
			expect( problems( before, measure() ) ).toEqual( [] );
		} );

		await test.step( 'visit every tab', async () => {
			await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
			const tabs = page.getByRole( 'navigation', { name: 'Cron Manager screens' } ).getByRole( 'link' );
			const urls = await tabs.evaluateAll( ( links ) => links.map( ( link ) => ( link as HTMLAnchorElement ).href ) );
			expect( urls.length ).toBeGreaterThan( 1 );
			for ( const url of urls ) {
				await page.goto( url );
				await page.waitForLoadState( 'networkidle' );
			}
		} );

		await test.step( 'Run now, then pause and resume a test event', async () => {
			e2eRunNow( 'add' );
			const row = await testEventRow( page, admin );
			await row.getByRole( 'button', { name: 'Run now' } ).click();
			await expect( row.getByRole( 'status' ) ).toHaveText( /^Ran in / );
			await row.getByRole( 'button', { name: 'Pause' } ).click();
			await expect( row.locator( '.perfcron-status' ) ).toHaveText( 'Paused' );
			await row.getByRole( 'button', { name: 'Resume' } ).click();
			await expect( row.locator( '.perfcron-status' ) ).toHaveText( 'Scheduled' );
		} );

		await test.step( 'a cron run, and the settings saved', async () => {
			wpCli( 'cron event run --due-now' );
			// The default value: the option is written, and later specs see the usual threshold.
			await requestUtils.rest( { method: 'POST', path: '/performant-cron/v1/settings', data: { stopped_after_hours: 2 } } );
		} );

		await test.step( 'an F8 outage flagged: a stale tick, then an admin load', async () => {
			e2eNoNags( 'outage' );
			await admin.visitAdminPage( 'index.php' );
			await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
			await expect( page.locator( '.perfcron-overview' ) ).toContainText( 'Cron has not run for' );
		} );

		// Measured before the fixtures are removed, so the outage state is counted too.
		const after = measure();
		const sizes = ours( after );
		const report = `Our autoloaded options after the flows (growth ${ total( sizes ) - total( ours( before ) ) } of ${ BUDGET } bytes):\n${ listing( sizes ) }`;
		await test.info().attach( 'autoloaded-options.txt', { body: report, contentType: 'text/plain' } );
		console.log( report );

		expect( problems( before, after ) ).toEqual( [] );
		expect( Object.keys( sizes ).sort() ).toEqual( AUTOLOADED );
		for ( const name of NOT_AUTOLOADED ) {
			expect( after.stored, `${ name } is stored` ).toContain( name );
			expect( Object.keys( after.autoloaded ), `${ name } is not autoloaded` ).not.toContain( name );
		}
	} );

	test( 'self-check: a 3,000-byte autoloaded option of ours is caught', () => {
		const before = measure();
		autoload( 'add-big' );
		const found = problems( before, measure() );
		console.log( `Self-check, caught:\n${ found.join( '\n' ) }` );
		expect( found ).toEqual( [
			expect.stringMatching( /^autoloaded options of ours grew by 30\d\d bytes \(budget 2048\)$/ ),
			'autoloaded but SPEC §9 says not: perfcron_e2e_big',
		] );
	} );
} );
