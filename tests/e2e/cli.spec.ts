import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eEvents, ourLogLines, readDebugLog } from './utils/debug-log';
import { wpCli } from './utils/wp-cli';

// SPEC §7 and §9 #14: `wp performant-cron status` and `events`, run through the real WP-CLI
// (CliTest covers what they report; this covers registration, formats and exit codes).
const SLUG = 'performant-cron-manager';
const STOPPED = `--require=wp-content/plugins/${ SLUG }/tests/e2e/fixtures/cli-stopped.php`;

test.describe( 'WP-CLI', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
		e2eEvents( 'add' );
	} );

	test.afterAll( () => e2eEvents( 'remove' ) );

	test.beforeEach( () => clearDebugLog() );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'lists both commands in help', () => {
		const help = wpCli( [ 'help', 'performant-cron' ] );
		expect( help.status ).toBe( 0 );
		expect( help.stdout ).toMatch( /events\s+Lists WP-Cron events/ );
		expect( help.stdout ).toMatch( /status\s+Shows whether cron is running/ );
	} );

	test( 'status prints a Field/Value table and the JSON report', () => {
		const table = wpCli( [ 'performant-cron', 'status' ] );
		expect( table.stdout ).toMatch( /^Field\s+Value$/m );
		expect( table.stdout ).toMatch( /^run_log\s+ok$/m );

		const json = JSON.parse( wpCli( [ 'performant-cron', 'status', '--format=json' ] ).stdout );
		expect( Object.keys( json ) ).toEqual( [
			'status', 'last_tick', 'last_tick_local', 'last_tick_ago', 'stopped_after_hours', 'disable_wp_cron',
			'alternate_wp_cron', 'events', 'overdue', 'paused', 'orphaned', 'failed_24h', 'run_log', 'problems',
		] );
		expect( json.events ).toBeGreaterThanOrEqual( 2 );
		expect( json.orphaned ).toBeGreaterThanOrEqual( 2 );
	} );

	test( 'status exits 1 with the cause when cron has stopped', () => {
		const table = wpCli( [ STOPPED, 'performant-cron', 'status' ] );
		expect( table.status ).toBe( 1 );
		expect( table.stdout ).toMatch( /^status\s+fail$/m );
		expect( table.stderr ).toContain( 'Warning: Cron has not run for 4 hours' );

		const field = wpCli( [ STOPPED, 'performant-cron', 'status', '--field=status' ] );
		expect( field.status ).toBe( 1 );
		expect( field.stdout.trim() ).toBe( 'fail' );
	} );

	test( 'events filters and formats like WP-CLI list commands', () => {
		const rows = JSON.parse( wpCli( [ 'performant-cron', 'events', '--search=perfcron_e2e', '--format=json' ] ).stdout );
		expect( rows.map( ( row: { hook: string } ) => row.hook ) ).toEqual( [ 'perfcron_e2e_orphan', 'perfcron_e2e_plain' ] );
		expect( rows[ 0 ] ).toMatchObject( {
			owner: 'Orphaned: nothing handles this event',
			status: 'orphaned',
			recurrence: 'Once',
			next_run_relative: expect.stringMatching( /^in / ),
		} );
		expect( rows[ 1 ].recurrence ).toBe( 'Once Daily' );

		const csv = wpCli( [ 'performant-cron', 'events', '--search=perfcron_e2e_orphan', '--fields=hook,args', '--format=csv' ] );
		expect( csv.stdout.trim() ).toBe( 'hook,args\nperfcron_e2e_orphan,"[""first"",{""nested"":1}]"' );

		const count = wpCli( [ 'performant-cron', 'events', '--search=perfcron_e2e', '--owner=orphaned', '--format=count' ] );
		expect( count.stdout.trim() ).toBe( '2' );

		const bad = wpCli( [ 'performant-cron', 'events', '--status=late' ] );
		expect( bad.status ).toBe( 1 );
		expect( bad.stderr ).toContain( "Invalid value specified for 'status'" );
	} );
} );
