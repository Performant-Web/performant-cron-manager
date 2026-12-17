import { request, type APIRequestContext } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eNoNags, e2ePerf, ourLogLines, readDebugLog, wpCli } from '../utils/debug-log';

// Org pain suite (factory QUALITY §3 frontend-zero.spec, §5 performance harness). SPEC §6.4, §10
// rows 1–2, §12 P11: our plugin adds no queries to front-end pages (their time is recorded for the
// table, not asserted), no queries to admin pages other than ours, and during a cron outage one
// flag of its alert state and one send, recorded, on a single load (F8). Each URL is requested with the plugin inactive, then active, after a warm-up,
// and the medians the harness logged (tests/e2e/fixtures/perf-harness.php) are compared. The two
// sides alternate in blocks of 10 requests (see compare()).
const SLUG = 'performant-cron-manager';
const FRONT_RUNS = 50;
const ADMIN_RUNS = 10;
const ADMIN_PAGES = [ 'index.php', 'edit.php', 'plugins.php', 'options-general.php', 'tools.php' ];

type Sample = { label: string; url: string; queries: number; query_time: number; memory: number; time: number; writes: string[] };
type Side = { queries: number; queryTime: number; time: number; memory: number };
type Row = { url: string; inactive: Side; active: Side };

function median( values: number[] ): number {
	const sorted = [ ...values ].sort( ( a, b ) => a - b );
	const mid = Math.floor( sorted.length / 2 );
	return sorted.length % 2 ? sorted[ mid ] : ( sorted[ mid - 1 ] + sorted[ mid ] ) / 2;
}

function side( samples: Sample[] ): Side {
	return {
		queries: median( samples.map( ( s ) => s.queries ) ),
		queryTime: median( samples.map( ( s ) => s.query_time ) ),
		time: median( samples.map( ( s ) => s.time ) ),
		memory: median( samples.map( ( s ) => s.memory ) ),
	};
}

/** The URL's path and query: the URL WordPress prints may name a host the test runner reaches differently. */
function local( url: string ): string {
	const { pathname, search } = new URL( url, 'http://site.invalid' );
	return pathname + search;
}

function samples(): Sample[] {
	return JSON.parse( e2ePerf( 'read' ) ) as Sample[];
}

/** Medians per URL, inactive against active, from the harness log. */
function rows( paths: string[], logged: Sample[] ): Row[] {
	return paths.map( ( path ) => {
		const of = ( label: string ) => logged.filter( ( s ) => s.label === label && s.url === path );
		const inactive = of( 'inactive' );
		const active = of( 'active' );
		expect( inactive.length, `logged inactive requests for ${ path }` ).toBeGreaterThan( 0 );
		expect( active.length, `logged active requests for ${ path }` ).toBeGreaterThan( 0 );
		return { url: path, inactive: side( inactive ), active: side( active ) };
	} );
}

/**
 * How far an admin page's active median may fall below its inactive one. SPEC §10 budgets added
 * queries, so fewer is within budget, but a plugin that adds nothing shouldn't remove any either:
 * CI has shown `/wp-admin/tools.php` at 34 inactive and 26 active, for a reason not yet known
 * (#283). The bound keeps that drop from hiding an added query behind a larger one.
 */
const ADMIN_FEWER_LIMIT = 10;

/**
 * What breaks the query budget. `exact`: any difference (the front end, SPEC §10's strictest row).
 * Otherwise added queries, or more than ADMIN_FEWER_LIMIT fewer. Wall-clock time is recorded in the
 * table but not asserted: it is not a PR gate (#194's Decisions; the nightly run trends it).
 */
function overBudget( table: Row[], exact: boolean ): string[] {
	const failures: string[] = [];
	for ( const row of table ) {
		const inactive = row.inactive.queries;
		const active = row.active.queries;
		if ( exact ? active !== inactive : active > inactive || inactive - active > ADMIN_FEWER_LIMIT ) {
			failures.push( `${ row.url }: ${ inactive } → ${ active } queries` );
		}
	}
	return failures;
}

function table( title: string, data: Row[] ): string {
	const lines = [
		`### ${ title }`,
		'',
		'| URL | Queries inactive | Queries active | Time inactive (ms) | Time active (ms) | Δ time (ms) | Query time inactive / active (ms) | Peak memory inactive / active (MB) |',
		'| --- | --: | --: | --: | --: | --: | --: | --: |',
	];
	const mb = ( bytes: number ) => ( bytes / 1048576 ).toFixed( 1 );
	for ( const r of data ) {
		lines.push(
			`| \`${ r.url }\` | ${ r.inactive.queries } | ${ r.active.queries } | ${ r.inactive.time.toFixed( 2 ) } | ${ r.active.time.toFixed( 2 ) } | ${ ( r.active.time - r.inactive.time ).toFixed( 2 ) } | ${ r.inactive.queryTime.toFixed( 2 ) } / ${ r.active.queryTime.toFixed( 2 ) } | ${ mb( r.inactive.memory ) } / ${ mb( r.active.memory ) } |`
		);
	}
	return lines.join( '\n' );
}

/** The queries one side ran and the other didn't, from a request near each side's median: `+` active only, `-` inactive only. */
function queryDiff( row: Row ): string[] {
	const of = ( label: string, side: Side ) =>
		JSON.parse( e2ePerf( 'sql', label, row.url, String( Math.round( side.queries ) ) ) ) as string[];
	// Queries in `from` not matched one for one in `other` (a query can run more than once).
	const minus = ( from: string[], other: string[] ) => {
		const left = [ ...other ];
		return from.filter( ( query ) => {
			const at = left.indexOf( query );
			if ( at === -1 ) {
				return true;
			}
			left.splice( at, 1 );
			return false;
		} );
	};
	const inactive = of( 'inactive', row.inactive );
	const active = of( 'active', row.active );
	return [ ...minus( active, inactive ).map( ( q ) => `+ ${ q }` ), ...minus( inactive, active ).map( ( q ) => `- ${ q }` ) ];
}

async function report( title: string, data: Row[] ): Promise< void > {
	const differ = data.filter( ( row ) => row.active.queries !== row.inactive.queries );
	const diffs = differ.map( ( row ) => [ '', `#### ${ row.url }: queries that differ`, '', '```', ...queryDiff( row ), '```' ].join( '\n' ) );
	const body = table( title, data ) + diffs.join( '\n' );
	console.log( body );
	await test.info().attach( `${ title }.md`, { body, contentType: 'text/markdown' } );
}

/** One warm-up per path (not logged as a run), then `runs` requests each, labelled for the harness. */
async function load( context: APIRequestContext, paths: string[], label: string, runs: number ): Promise< void > {
	for ( const path of paths ) {
		await context.get( path, { headers: { 'X-Perfcron-Perf': 'warm-up' } } );
		for ( let i = 0; i < runs; i++ ) {
			const response = await context.get( path, { headers: { 'X-Perfcron-Perf': label } } );
			expect( response.status(), `${ label } ${ path }` ).toBe( 200 );
			expect( response.url(), `${ path } did not redirect (to the login screen)` ).not.toContain( 'wp-login.php' );
		}
	}
}

/**
 * The same paths inactive, then active, in blocks of up to 10 requests per side, so a machine that
 * slows down during the run (the full suite runs before and after) weighs on both sides alike,
 * not only on the second. Returns the medians. The plugin is active afterwards.
 */
async function compare( context: APIRequestContext, paths: string[], runs: number ): Promise< Row[] > {
	e2ePerf( 'reset' );
	const block = Math.min( runs, 10 );
	for ( let done = 0; done < runs; done += block ) {
		wpCli( `plugin deactivate ${ SLUG }` );
		await load( context, paths, 'inactive', block );
		wpCli( `plugin activate ${ SLUG }` );
		await load( context, paths, 'active', block );
	}
	return rows( paths, samples() );
}

test.describe( 'Front end and admin pages: nothing added (SPEC §10)', () => {
	let anonymous: APIRequestContext;
	let administrator: APIRequestContext;
	let frontPaths: string[];
	const adminPaths = ADMIN_PAGES.map( ( page ) => `/wp-admin/${ page }` );

	test.beforeAll( async ( { baseURL } ) => {
		wpCli( `plugin activate ${ SLUG }` );
		// Category archives 404 when the stored rewrite rules predate the category taxonomy's.
		wpCli( 'rewrite flush' );
		e2ePerf( 'install' );
		frontPaths = ( JSON.parse( e2ePerf( 'urls' ) ) as string[] ).map( local );
		anonymous = await request.newContext( { baseURL } );
		administrator = await request.newContext( { baseURL, storageState: process.env.STORAGE_STATE_PATH } );
	} );

	test.beforeEach( () => {
		clearDebugLog();
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'POST', path: '/performant-cron/v1/settings', data: { stopped_alert: false } } );
		e2ePerf( 'probe-off' );
		e2eNoNags( 'healthy' );
		wpCli( `plugin activate ${ SLUG }` );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test.afterAll( async () => {
		await anonymous?.dispose();
		await administrator?.dispose();
		e2ePerf( 'remove' );
		// The harness, the probe and the log are gone: no perfcron- file in mu-plugins, no log folder.
		expect( wpCli( 'eval "echo wp_json_encode( glob( WPMU_PLUGIN_DIR . \'/perfcron-e2e-perf*\' ) );"' ).trim() ).toBe( '[]' );
		expect( wpCli( 'eval "echo is_dir( wp_upload_dir( null, false )[\'basedir\'] . \'/perfcron-perf\' ) ? \'left\' : \'gone\';"' ).trim() ).toBe( 'gone' );
	} );

	test( `front end: +0 queries over ${ FRONT_RUNS } requests (time recorded, not asserted)`, async () => {
		test.setTimeout( 600_000 );
		expect( frontPaths ).toHaveLength( 5 );
		const result = await compare( anonymous, frontPaths, FRONT_RUNS );
		await report( 'Front end', result );
		expect( samples().filter( ( s ) => s.label === 'active' && s.writes.length > 0 ) ).toEqual( [] );
		expect( overBudget( result, true ) ).toEqual( [] );
	} );

	test( 'admin pages other than ours, healthy cron: +0 queries', async () => {
		test.setTimeout( 300_000 );
		e2eNoNags( 'fresh' );
		const result = await compare( administrator, adminPaths, ADMIN_RUNS );
		await report( 'Admin pages, healthy cron', result );
		// Nothing of ours is written on these loads either.
		expect( samples().filter( ( s ) => s.label === 'active' && s.writes.length > 0 ) ).toEqual( [] );
		expect( overBudget( result, false ) ).toEqual( [] );
	} );

	test( 'admin pages during a cron outage: one flag and one send, both on one load', async ( { requestUtils } ) => {
		test.setTimeout( 300_000 );
		// The alert is off until the owner switches it on (#334); this measures it on.
		await requestUtils.rest( { method: 'POST', path: '/performant-cron/v1/settings', data: { stopped_alert: true } } );
		await load( administrator, [ '/wp-admin/index.php' ], 'warm-up', 1 );
		e2eNoNags( 'outage' );
		e2ePerf( 'reset' );
		await load( administrator, adminPaths, 'outage', ADMIN_RUNS );
		// SPEC §8 F8: the load that flags the outage (pending) sends at shutdown, after the response,
		// and records the result: sent, or failed on a site without mail. The harness logs after that.
		await expect.poll( () => e2ePerf( 'alert-status' ).trim(), { timeout: 15_000 } ).toMatch( /^(sent|failed)$/ );
		const writing = () => samples().filter( ( s ) => s.writes.length > 0 );
		await expect.poll( () => writing().length, { timeout: 15_000 } ).toBeGreaterThan( 0 );
		const logged = writing();
		console.log( `Writes of ours during the outage:\n${ logged.map( ( s ) => `${ s.label } ${ s.url }: ${ s.writes.join( ', ' ) }` ).join( '\n' ) }` );
		// One load wrote, and only the alert state; the other loads in the hour wrote nothing. That load
		// wrote the flag, then the send's result: two writes, the status and its result in one save.
		expect( logged ).toHaveLength( 1 );
		expect( logged[ 0 ].writes.every( ( option ) => option === 'perfcron_alert_state' ) ).toBe( true );
		expect( logged[ 0 ].writes.length ).toBe( 2 );
	} );

	test( 'self-check: one extra get_posts() on init while active fails the query comparison', async () => {
		test.setTimeout( 120_000 );
		e2ePerf( 'probe-on' );
		const result = await compare( anonymous, [ '/' ], 5 );
		await report( 'Self-check (probe on)', result );
		expect( overBudget( result, true ) ).toEqual( [ expect.stringMatching( /^\/: \d+ → \d+ queries$/ ) ] );
		// The report names the added query.
		expect( queryDiff( result[ 0 ] ) ).toContainEqual( expect.stringMatching( /^\+ SELECT .*wp_posts/ ) );
	} );
} );
