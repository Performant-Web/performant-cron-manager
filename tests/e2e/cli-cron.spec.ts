import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eCliCron, ourLogLines, readDebugLog, wpCli, wpCliExit } from './utils/debug-log';

// SPEC §8 F6, §12: a server cron that runs `wp cron event run --due-now` (with DISABLE_WP_CRON) is
// recorded like a cron request, with context `cli`, and counts as a tick, so the site shows green.
// Running one hook by hand is logged but is not a tick. WP-CLI catches a hook's \Exception and keeps
// no file or line, so it is logged as WP-CLI prints it, `<Class>: <message>`; an \Error is PHP's fatal
// and is logged with class, message and file:line, as cron and Run now log it (#231).
const SLUG = 'performant-cron-manager';

type State = { last_tick: number; rows: { hook: string; context: string; status: string; error: string | null }[] };

const state = (): State => JSON.parse( e2eCliCron( 'state' ) ) as State;

const status = (): { status: string; last_tick_age: number | null; problems: string[] } =>
	JSON.parse( wpCli( 'performant-cron status --format=json' ) );

test.describe( 'wp cron event run', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => {
		clearDebugLog();
		e2eCliCron( 'add' );
	} );

	test.afterEach( () => {
		e2eCliCron( 'remove' );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( '--due-now logs each hook as cli and is a tick, so status no longer reports cron stopped', () => {
		const before = state();
		expect( before.last_tick ).toBeLessThan( Date.now() / 1000 - 3600 );
		expect( status().problems ).toContain( 'last_tick' );

		expect( wpCli( 'cron event run --due-now' ) ).toContain( "Executed the cron event 'perfcron_e2e_cli_two'" );

		const after = state();
		expect( after.rows ).toEqual( [
			expect.objectContaining( { context: 'cli', status: 'ok' } ),
			expect.objectContaining( { context: 'cli', status: 'ok' } ),
		] );
		expect( after.rows.map( ( row ) => row.hook ).sort() ).toEqual( [ 'perfcron_e2e_cli_one', 'perfcron_e2e_cli_two' ] );
		expect( after.last_tick ).toBeGreaterThan( Date.now() / 1000 - 120 );

		const report = status();
		expect( report.problems ).not.toContain( 'last_tick' );
		expect( report.last_tick_age ).toBeLessThan( 120 );
	} );

	test( 'one named hook is logged as cli but is not a tick', () => {
		const before = state();

		expect( wpCli( 'cron event run perfcron_e2e_cli_one' ) ).toContain( 'Executed a total of 1 cron event.' );

		const after = state();
		expect( after.rows ).toEqual( [ { hook: 'perfcron_e2e_cli_one', context: 'cli', status: 'ok', error: null } ] );
		expect( after.last_tick ).toBe( before.last_tick );
		expect( status().problems ).toContain( 'last_tick' );
	} );

	test( 'an exception WP-CLI catches is logged with its class and message, and WP-CLI still prints it', () => {
		const run = wpCliExit( 'cron event run perfcron_e2e_cli_throws' );
		clearDebugLog();

		expect( run.code ).toBe( 1 );
		expect( run.stderr ).toContain( 'Error: RuntimeException: perfcron e2e sync failed' );
		expect( state().rows ).toEqual( [
			{ hook: 'perfcron_e2e_cli_throws', context: 'cli', status: 'failed', error: 'RuntimeException: perfcron e2e sync failed' },
		] );
	} );

	test( 'an \\Error thrown by the hook is logged with its class, message and file:line', () => {
		wpCliExit( 'cron event run perfcron_e2e_cli_fatal' );
		// PHP reports the uncaught \Error too; that line is the test's, not a plugin notice.
		clearDebugLog();

		const rows = state().rows;
		expect( rows ).toEqual( [ expect.objectContaining( { hook: 'perfcron_e2e_cli_fatal', context: 'cli', status: 'failed' } ) ] );
		const [ first ] = ( rows[ 0 ].error ?? '' ).split( '\n' );
		expect( first ).toMatch( /^Error: perfcron e2e fatal \(perfcron-e2e-cli-cron\.php:\d+\)$/ );
		expect( rows[ 0 ].error ).not.toContain( 'The request ended' );
	} );
} );
