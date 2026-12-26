import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eCrontrol, ourLogLines, readDebugLog, wpCli } from './utils/debug-log';

// #172, SPEC §11 and §12: WP Crontrol active beside Cron Manager. Neither breaks the other, and
// our log records each run once.
//
// How WP Crontrol 2.0.1 does it (src/event.php, src/bootstrap.php):
// - Run now schedules a single event for the same hook and args a second in the past (skipping
//   the duplicate check), deletes the doing_cron lock and calls spawn_cron(): a real wp-cron.php
//   request runs it. The original event is left alone.
// - Pause is per hook: the hook goes in the wp_crontrol_paused option, and on init each paused
//   hook gets a callback at priority -99999 that calls remove_all_actions() on it while it runs.
//   The events stay scheduled.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=events`;
const CRONTROL = 'wp-crontrol';
const CRONTROL_SCREEN = `tools.php?page=${ CRONTROL }`;
// The version this spec was written against: a newer one only warns.
const CRONTROL_VERSION = '2.0.1';
// When the site can't reach WordPress.org (a sandboxed session), the same release from artifacts/.
const CRONTROL_ZIP = `wp-content/plugins/${ SLUG }/artifacts/${ CRONTROL }.${ CRONTROL_VERSION }.zip`;
const HOOK = 'perfcron_e2e_crontrol';
const DUE = [ 'perfcron_e2e_crontrol_one', 'perfcron_e2e_crontrol_two', 'perfcron_e2e_crontrol_three' ];

type Row = { hook: string; context: string; status: string; error: string | null };
type Lock = { value: string | null; age_s: number | null };
type State = {
	lock: Lock;
	due: ( number | null )[];
	rows: Row[];
	next: number[];
	runs: Record< string, number >;
	paused: string[];
	crontrol: string[];
};
const state = (): State => JSON.parse( e2eCrontrol( 'state' ) ) as State;
const rowsOf = ( hook: string ) => state().rows.filter( ( row ) => row.hook === hook );

/** Lines from either plugin, and any fatal error. */
const pluginLogLines = ( log: string ) => [
	...ourLogLines( log ),
	...log.split( '\n' ).filter( ( line ) => line.includes( `plugins/${ CRONTROL }/` ) && ! /PHP Fatal error/.test( line ) ),
];

/** Install and activate WP Crontrol; its version, or '' when it couldn't be installed. */
function installCrontrol(): string {
	for ( const source of [ CRONTROL, CRONTROL_ZIP ] ) {
		wpCli( `plugin install ${ source } --activate --force` );
		if ( wpCli( `plugin get ${ CRONTROL } --field=status` ).trim() === 'active' ) {
			return wpCli( `plugin get ${ CRONTROL } --field=version` ).trim();
		}
	}
	return '';
}

/** Our Events tab's row for a hook, found through the search so paging can't hide it. */
async function ourRow( page: Page, hook: string ) {
	await page.getByLabel( 'Search hooks' ).fill( hook );
	await page.getByRole( 'button', { name: 'Filter' } ).click();
	const rows = page.locator( '#perfcron-events tbody tr' );
	await expect( rows ).toHaveCount( 1 );
	await expect( rows.first() ).toContainText( hook );
	return rows.first();
}

/** WP Crontrol's row for a hook, with its row actions shown. */
async function theirRow( page: Page, hook: string ) {
	await page.goto( `/wp-admin/${ CRONTROL_SCREEN }&s=${ encodeURIComponent( hook ) }` );
	const row = page.locator( '#the-list tr', { hasText: hook } );
	await expect( row ).toHaveCount( 1 );
	await row.hover();
	return row;
}

test.describe( 'WP Crontrol active alongside', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
		const version = installCrontrol();
		test.skip( ! version, 'WP Crontrol could not be installed: the site cannot reach downloads.wordpress.org and there is no zip in artifacts/.' );
		// eslint-disable-next-line no-console -- Recorded in the test output (#172).
		console.log( `WP Crontrol ${ version } active.` );
		if ( version !== CRONTROL_VERSION ) {
			// eslint-disable-next-line no-console -- A warning, not a failure (#172).
			console.warn( `Warning: this spec was written against WP Crontrol ${ CRONTROL_VERSION }; ${ version } is installed.` );
		}
	} );

	test.afterAll( () => {
		wpCli( `plugin deactivate ${ CRONTROL }` );
		wpCli( `plugin delete ${ CRONTROL }` );
	} );

	test.beforeEach( () => {
		e2eCrontrol( 'add' );
		clearDebugLog();
	} );

	test.afterEach( () => {
		e2eCrontrol( 'remove' );
		expect( pluginLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'both screens load, each listing the event', async ( { admin, page } ) => {
		await admin.visitAdminPage( CRONTROL_SCREEN );
		await expect( page.getByRole( 'heading', { name: 'Cron Events' } ) ).toBeVisible();
		await theirRow( page, HOOK );

		await admin.visitAdminPage( SCREEN );
		const row = await ourRow( page, HOOK );
		await expect( row.locator( '.perfcron-status' ) ).toHaveText( 'Scheduled' );
	} );

	test( 'one cron run with three due events logs each once', async ( { request } ) => {
		// The fixture reports, from the same process that scheduled them, that it released the lock and scheduled the three
		// events. Read from a later state() call, a cron run on the stack could already have run them (#414).
		// A null here is an event the cron array does not hold: wp_schedule_single_event() refused it (#435).
		const armed = JSON.parse( e2eCrontrol( 'due' ) ) as { lock: string | null; due: ( number | null )[] };
		expect( armed.lock ).toBeNull();
		expect( armed.due ).toEqual( DUE.map( () => expect.any( Number ) ) );

		// A cron run already working through a big site's overdue events holds the lock, and its list of due events was
		// read before ours were added: a request then leaves at once. Ask again until a run takes ours.
		try {
			await expect
				.poll(
					async () => {
						await request.get( '/wp-cron.php' );
						return DUE.map( ( hook ) => rowsOf( hook ).length );
					},
					{ timeout: 30_000 }
				)
				.toEqual( [ 1, 1, 1 ] );
		} catch ( error ) {
			// How to read the failure (#414): a young lock with due still scheduled = a held doing_cron lock (#413's cause);
			// due all null and no rows = the events ran but were not logged, a plugin defect (#385's rule);
			// due still scheduled and no lock = cron was never spawned (the stack's loopback, as accuracy.spec.ts:140).
			// The poll's message comes first and is kept whatever state() does: if reading state fails, say so instead.
			let after: string;
			try {
				const { lock, due, rows } = state();
				after = `state after the poll: ${ JSON.stringify( { lock, due, rows } ) }`;
			} catch ( stateError ) {
				after = `state after the poll unavailable: ${ ( stateError as Error ).message }`;
			}
			throw new Error( `${ ( error as Error ).message }; ${ after }` );
		}

		// Another cron request finds nothing due and records nothing more.
		await request.get( '/wp-cron.php' );
		const { rows, runs } = state();
		expect( rows.filter( ( row ) => DUE.includes( row.hook ) ) ).toEqual(
			DUE.map( ( hook ) => expect.objectContaining( { hook, context: 'cron', status: 'ok' } ) )
		);
		expect( runs ).toEqual( Object.fromEntries( DUE.map( ( hook ) => [ hook, 1 ] ) ) );
	} );

	test( "Crontrol's Run now logs one cron run and leaves the event's next run alone", async ( { admin, page } ) => {
		const next = state().next;
		await admin.visitAdminPage( SCREEN );
		const nextRun = await ( await ourRow( page, HOOK ) ).locator( 'td' ).nth( 3 ).textContent();

		const row = await theirRow( page, HOOK );
		await row.getByRole( 'link', { name: 'Run now' } ).click();
		await expect( page.locator( '.notice' ).filter( { hasText: HOOK } ).first() ).toBeVisible();

		await expect.poll( () => rowsOf( HOOK ), { timeout: 30_000 } ).toEqual( [
			expect.objectContaining( { context: 'cron', status: 'ok' } ),
		] );
		expect( state().runs ).toEqual( { [ HOOK ]: 1 } );
		expect( state().next ).toEqual( next );

		await admin.visitAdminPage( SCREEN );
		await expect( ( await ourRow( page, HOOK ) ).locator( 'td' ).nth( 3 ) ).toHaveText( nextRun ?? '' );
	} );

	test( 'an event paused in Crontrol is listed by us, not marked paused, and its run is not a failure', async ( { admin, page } ) => {
		const row = await theirRow( page, HOOK );
		await row.getByRole( 'link', { name: 'Pause this hook' } ).click();
		await expect( page.locator( '.notice' ).filter( { hasText: `Paused the ${ HOOK } hook.` } ) ).toBeVisible();
		expect( state().crontrol ).toEqual( [ HOOK ] );

		await admin.visitAdminPage( SCREEN );
		const ours = await ourRow( page, HOOK );
		await expect( ours.locator( '.perfcron-status' ) ).toHaveText( 'Scheduled' );
		await expect( ours.getByRole( 'button', { name: 'Pause' } ) ).toBeVisible();
		await test.info().attach( 'paused-in-crontrol', { body: await page.screenshot(), contentType: 'image/png' } );

		// Crontrol empties the hook while it runs, our closing bookend with it: the run was skipped, not cut short.
		wpCli( `cron event run ${ HOOK }` );
		expect( state().runs ).toEqual( {} );
		expect( rowsOf( HOOK ) ).toEqual( [
			expect.objectContaining( { context: 'cli', status: 'skipped', error: expect.stringContaining( 'WP Crontrol' ) } ),
		] );
	} );

	test( 'an event paused by us is listed by Crontrol and skipped once per cron run', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const ours = await ourRow( page, HOOK );
		await ours.getByRole( 'button', { name: 'Pause' } ).click();
		await expect( ours.locator( '.perfcron-status' ) ).toHaveText( 'Paused' );
		expect( state().paused ).toHaveLength( 1 );

		await admin.visitAdminPage( CRONTROL_SCREEN );
		await theirRow( page, HOOK );

		// Our Pause itself is logged too (context admin): count the cron runs' rows.
		const runRows = () => rowsOf( HOOK ).filter( ( row ) => row.context === 'cli' ).map( ( row ) => row.status );
		wpCli( `cron event run ${ HOOK }` );
		expect( runRows() ).toEqual( [ 'skipped' ] );
		wpCli( `cron event run ${ HOOK }` );
		expect( runRows() ).toEqual( [ 'skipped', 'skipped' ] );
		expect( state().runs ).toEqual( {} );
	} );

	test( "Crontrol's own hooks are owned by WP Crontrol", async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		for ( const hook of [ 'crontrol_url_cron_job', 'crontrol/alerts_digest' ] ) {
			await expect( ( await ourRow( page, hook ) ).locator( 'td' ).nth( 1 ) ).toHaveText( 'Plugin: WP Crontrol' );
		}
	} );
} );
