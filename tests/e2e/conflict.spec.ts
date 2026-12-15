import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog, wpCli } from './utils/debug-log';

// #195, SPEC §11: the popular plugins sites run beside us (QUALITY §2, conflict tests). With all
// seven active, our screens, Run now, a cron run and the diagnosis still work, nothing new lands in
// debug.log, and our log records each run once. WooCommerce's Action Scheduler and WP Crontrol
// have their own specs (action-scheduler.spec.ts, crontrol.spec.ts).
const SLUG = 'performant-cron-manager';
const PLUGIN_PATH = `plugins/${ SLUG }/`;
const EVENTS = `tools.php?page=${ SLUG }&tab=events`;
const FIXTURE = `wp-content/plugins/${ SLUG }/tests/e2e/fixtures/conflict.php`;
// With all seven active WordPress alone takes about 125 MB in WP-CLI, next to PHP's usual 128 MB
// limit: give the spec's own WP-CLI calls room. Web requests keep the site's limits.
const CLI = `--exec='ini_set( "memory_limit", "512M" );'`;

// Slug, the name our owner label shows, and a cron hook the plugin schedules for itself (in the
// versions this spec was written against). Query Monitor schedules none; WP Mail SMTP schedules
// its tasks through its own copy of Action Scheduler, whose queue runner is Action Scheduler's.
const PLUGINS: { slug: string; name: string; hook?: string; version: string }[] = [
	{ slug: 'query-monitor', name: 'Query Monitor', version: '4.2.0' },
	{ slug: 'litespeed-cache', name: 'LiteSpeed Cache', hook: 'litespeed_task_lqip', version: '7.9.5' },
	{ slug: 'wp-mail-smtp', name: 'WP Mail SMTP', version: '4.11.0' },
	{ slug: 'wordfence', name: 'Wordfence Security', hook: 'wordfence_daily_cron', version: '9.2.1' },
	{ slug: 'jetpack', name: 'Jetpack', hook: 'jetpack_v2_heartbeat', version: '16.5' },
	{ slug: 'elementor', name: 'Elementor', hook: 'elementor/tracker/send_event', version: '4.4.3' },
	{ slug: 'wordpress-seo', name: 'Yoast SEO', hook: 'wpseo_permalink_structure_check', version: '29.1' },
];

const HOOK = 'perfcron_e2e_conflict';
const DUE = [ 'perfcron_e2e_conflict_one', 'perfcron_e2e_conflict_two', 'perfcron_e2e_conflict_three' ];
const CHECKS = [ 'disable_wp_cron', 'alternate_wp_cron', 'lock_timeout', 'event_count', 'stuck_lock', 'last_tick', 'traffic', 'spawn' ];
const DIAGNOSE = /performant-cron(\/|%2F)v1(\/|%2F)diagnose/;

type Row = { hook: string; context: string; status: string; error: string | null };
type State = { rows: Row[]; next: number[]; runs: Record< string, number > };
const fixture = ( action: 'add' | 'due' | 'state' | 'remove' ) => wpCli( `${ CLI } eval-file ${ FIXTURE } ${ action }` );
const state = (): State => {
	const out = fixture( 'state' );
	return JSON.parse( out.slice( out.indexOf( '{"rows"' ) ) ) as State;
};
const rowsOf = ( hook: string ) => state().rows.filter( ( row ) => row.hook === hook );
// With the seven active, WP-CLI may print their PHP deprecations before the value: take the last line.
const field = ( slug: string, name: string ) => wpCli( `${ CLI } plugin get ${ slug } --field=${ name }` ).trim().split( '\n' ).pop()?.trim() ?? '';
const status = ( slug: string ) => field( slug, 'status' );

// What the spec changed, so afterAll undoes only that: the dev image already has Query Monitor.
const installed: string[] = [];
const activated: string[] = [];

/**
 * PHP notices, warnings and errors from any plugin's files, and any fatal error, without their
 * timestamps so two runs compare.
 */
const phpLines = ( log: string ) => [
	...new Set(
		log
			.split( '\n' )
			.filter( ( line ) => /PHP (Fatal error|Parse error|Warning|Notice|Deprecated)/.test( line ) )
			.filter( ( line ) => line.includes( '/plugins/' ) || /PHP Fatal error/.test( line ) )
			.map( ( line ) => line.replace( /^\[[^\]]*\]\s*/, '' ) )
	),
];

/** Install (from WordPress.org, else the zip in artifacts/) and activate each plugin not active yet. */
function installAll(): string[] {
	const missing: string[] = [];
	for ( const { slug } of PLUGINS ) {
		const before = status( slug );
		if ( before === 'active' || before === 'active-network' ) {
			continue;
		}
		if ( ! before ) {
			// A sandboxed session can't reach WordPress.org: the same release from artifacts/, if there.
			for ( const source of [ slug, `wp-content/plugins/${ SLUG }/artifacts/${ slug }.*.zip` ] ) {
				wpCli( `${ CLI } plugin install ${ source }` );
				if ( status( slug ) ) {
					installed.push( slug );
					break;
				}
			}
		}
		if ( ! status( slug ) ) {
			missing.push( slug );
			continue;
		}
		activated.push( slug );
	}
	// One request activates them all, as a site that already runs them would load them.
	if ( activated.length ) {
		wpCli( `${ CLI } plugin activate ${ activated.join( ' ' ) }` );
	}
	return [ ...missing, ...PLUGINS.filter( ( { slug } ) => ! missing.includes( slug ) && status( slug ) !== 'active' ).map( ( { slug } ) => slug ) ];
}

/** An admin page, without waiting for every outside resource the seven ask for. */
async function open( page: Page, path: string ) {
	await page.goto( `/wp-admin/${ path }`, { waitUntil: 'domcontentloaded' } );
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

/**
 * Wait until a tab's lists have loaded. Our footer scripts run before domcontentloaded, and each
 * list marks its table aria-busy before its REST call and clears it once the call has answered.
 * Not networkidle: some of the seven keep calling out, which never settles without internet access.
 */
async function settle( page: Page ) {
	await expect( page.locator( '.wrap.perfcron [aria-busy="true"]' ) ).toHaveCount( 0, { timeout: 30_000 } );
}

// It takes longer than the 3 minutes #195 allows in every bin/check --full (6 min in a sandboxed
// session): it runs only when PERFCRON_CONFLICT=1. CI does not set it yet, so CI does not run this
// spec: #261 passes the variable through bin/check and sets it in the nightly run.
test.describe( 'The SPEC §11 plugins active alongside', { tag: '@conflict' }, () => {
	test.skip( process.env.PERFCRON_CONFLICT !== '1', 'The conflict spec runs only with PERFCRON_CONFLICT=1 (#195).' );
	// Seven more plugins make every admin page slower.
	test.describe.configure( { mode: 'serial', timeout: 200_000 } );
	let started = 0;
	let warm = false;

	test.beforeAll( async ( { requestUtils } ) => {
		started = Date.now();
		await requestUtils.activatePlugin( SLUG );
		const missing = installAll();
		test.skip( missing.length > 0, `Could not install or activate ${ missing.join( ', ' ) }: the site cannot reach downloads.wordpress.org and there is no zip in artifacts/.` );
		for ( const { slug, version } of PLUGINS ) {
			const found = field( slug, 'version' );
			// eslint-disable-next-line no-console -- Recorded in the test output (#195).
			console.log( `${ slug } ${ found } active.` );
			if ( found !== version ) {
				// eslint-disable-next-line no-console -- A warning, not a failure, as #172.
				console.warn( `Warning: this spec was written against ${ slug } ${ version }; ${ found } is installed.` );
			}
		}
	} );

	test.afterAll( () => {
		fixture( 'remove' );
		wpCli( `${ CLI } plugin activate ${ SLUG }` );
		if ( activated.length ) {
			wpCli( `${ CLI } plugin deactivate ${ activated.join( ' ' ) }` );
		}
		if ( installed.length ) {
			wpCli( `${ CLI } plugin delete ${ installed.join( ' ' ) }` );
		}
		// eslint-disable-next-line no-console -- The run time goes in the PR (#195).
		console.log( `Conflict spec: ${ Math.round( ( Date.now() - started ) / 1000 ) } s, setup and cleanup included.` );
	} );

	test.beforeEach( async ( { page } ) => {
		fixture( 'add' );
		// Elementor, Jetpack and Yoast send the first admin request after activation to their own
		// welcome screens: get those out of the way before any check.
		if ( ! warm ) {
			await open( page, 'tools.php' );
			await open( page, 'tools.php' );
			warm = true;
		}
		clearDebugLog();
	} );

	test.afterEach( () => {
		fixture( 'remove' );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'every tab loads with nothing new in debug.log and no console error from our scripts', async ( { page } ) => {
		await open( page, `tools.php?page=${ SLUG }` );
		const tabs = await page
			.getByRole( 'navigation', { name: 'Cron Manager screens' } )
			.getByRole( 'link' )
			.evaluateAll( ( links ) => links.map( ( link ) => ( link as HTMLAnchorElement ).href ) );
		expect( tabs.length ).toBeGreaterThanOrEqual( 5 );

		// The same requests with ours inactive: what the other plugins log by themselves.
		wpCli( `${ CLI } plugin deactivate ${ SLUG }` );
		clearDebugLog();
		for ( const url of tabs ) {
			// PHP has logged everything by the time the response ends; without ours there is no list to wait for.
			await page.goto( url, { waitUntil: 'domcontentloaded' } );
		}
		const without = phpLines( readDebugLog() );
		wpCli( `${ CLI } plugin activate ${ SLUG }` );

		const errors: string[] = [];
		page.on( 'console', ( message ) => {
			if ( message.type() === 'error' && message.location().url.includes( PLUGIN_PATH ) ) {
				errors.push( message.text() );
			}
		} );
		page.on( 'pageerror', ( error ) => {
			if ( ( error.stack ?? '' ).includes( PLUGIN_PATH ) ) {
				errors.push( error.message );
			}
		} );
		clearDebugLog();
		for ( const url of tabs ) {
			await page.goto( url, { waitUntil: 'domcontentloaded' } );
			await expect( page.getByRole( 'navigation', { name: 'Cron Manager screens' } ).locator( '[aria-current="page"]' ) ).toHaveCount( 1 );
			await settle( page );
			await test.info().attach( `tab-${ new URL( url ).searchParams.get( 'tab' ) ?? 'overview' }`, {
				body: await page.screenshot(),
				contentType: 'image/png',
			} );
		}
		const added = phpLines( readDebugLog() ).filter( ( line ) => ! without.includes( line ) );
		// eslint-disable-next-line no-console -- What the other plugins log on their own, for the record.
		console.log( `${ tabs.length } tabs; ${ without.length } PHP line(s) from other plugins with ours inactive.` );
		expect( added ).toEqual( [] );
		expect( errors ).toEqual( [] );
	} );

	test( 'Run now runs the event once and leaves its next run alone', async ( { page } ) => {
		const next = state().next;
		await open( page, EVENTS );
		const row = await ourRow( page, HOOK );
		const nextRun = await row.locator( 'td' ).nth( 3 ).textContent();

		await row.getByRole( 'button', { name: 'Run now' } ).click();
		await expect( row.getByRole( 'status' ) ).toHaveText( /^Ran in [\d.,]+ s\./ );
		await expect( row.locator( 'td' ).nth( 3 ) ).toHaveText( nextRun ?? '' );

		const rows = rowsOf( HOOK );
		expect( rows ).toEqual( [ expect.objectContaining( { status: 'ok', context: expect.stringMatching( /^run_now_(loopback|inline)$/ ) } ) ] );
		// eslint-disable-next-line no-console -- Whether the site could call itself with Wordfence active.
		console.log( `Run now: ${ rows[ 0 ].context }.` );
		expect( state().runs ).toEqual( { [ HOOK ]: 1 } );
		expect( state().next ).toEqual( next );
	} );

	test( 'one cron run with three due events logs each once', async ( { request } ) => {
		fixture( 'due' );
		// Another request may already have spawned cron; then this one finds the lock and leaves.
		await request.get( '/wp-cron.php' );
		await expect.poll( () => DUE.map( ( hook ) => rowsOf( hook ).length ), { timeout: 60_000 } ).toEqual( [ 1, 1, 1 ] );

		// Another cron request finds nothing of ours due and records nothing more.
		await request.get( '/wp-cron.php' );
		const { rows, runs } = state();
		expect( rows.filter( ( row ) => DUE.includes( row.hook ) ) ).toEqual(
			DUE.map( ( hook ) => expect.objectContaining( { hook, context: 'cron', status: 'ok' } ) )
		);
		expect( runs ).toEqual( Object.fromEntries( DUE.map( ( hook ) => [ hook, 1 ] ) ) );
	} );

	test( 'the diagnosis runs every check', async ( { page } ) => {
		await open( page, `tools.php?page=${ SLUG }&tab=diagnosis` );
		const answer = page.waitForResponse( ( response ) => DIAGNOSE.test( response.url() ) && response.request().method() === 'POST' );
		await page.getByRole( 'button', { name: 'Run diagnosis' } ).click();
		const body = ( await ( await answer ).json() ) as { checks: { id: string; status: string; cause: string }[] };

		expect( body.checks.map( ( check ) => check.id ) ).toEqual( CHECKS );
		await expect( page.locator( '.perfcron-check' ) ).toHaveCount( CHECKS.length );
		// A check that threw would be 'error' ("Couldn't run").
		expect( body.checks.filter( ( check ) => check.status === 'error' ) ).toEqual( [] );
		const spawn = body.checks.find( ( check ) => check.id === 'spawn' );
		// eslint-disable-next-line no-console -- Wordfence's loopback rules: the spawn check's result, pass or its cause.
		console.log( `Spawn check: ${ spawn?.status }${ spawn?.status === 'pass' ? '' : ` (${ spawn?.cause })` }.` );
		await test.info().attach( 'diagnosis', { body: await page.screenshot( { fullPage: true } ), contentType: 'image/png' } );
	} );

	test( "each plugin's own cron hooks are owned by that plugin", async ( { page } ) => {
		await open( page, EVENTS );
		for ( const { name, hook } of PLUGINS ) {
			if ( hook ) {
				await expect( ( await ourRow( page, hook ) ).locator( 'td' ).nth( 1 ) ).toHaveText( `Plugin: ${ name }` );
			}
		}
	} );
} );
