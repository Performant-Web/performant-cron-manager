import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { e2eEvents, setLastTick, wpCli } from './utils/debug-log';

// SPEC §9 component 14 (WP-CLI): `wp performant-cron status` and `events`, run for real,
// so the output formats, stderr/stdout split and exit codes are what a script on SSH sees.
test.describe( 'WP-CLI performant-cron', () => {
	test.beforeAll( () => e2eEvents( 'add' ) );
	test.afterAll( () => {
		e2eEvents( 'remove' );
		setLastTick( null );
	} );

	test( 'events lists our events as JSON with owner and status', () => {
		const result = wpCli( 'performant-cron events --hook=perfcron_e2e --format=json' );
		expect( result.status ).toBe( 0 );
		const rows = JSON.parse( result.stdout );
		expect( rows.map( ( r: { hook: string } ) => r.hook ).sort() ).toEqual( [ 'perfcron_e2e_orphan', 'perfcron_e2e_plain' ] );
		expect( rows[ 0 ] ).toMatchObject( { status: 'orphaned', owner: 'orphaned' } );
	} );

	test( 'events count, ids, field and limit', () => {
		expect( wpCli( 'performant-cron events --hook=perfcron_e2e --format=count' ).stdout.trim() ).toBe( '2' );
		expect( wpCli( 'performant-cron events --hook=perfcron_e2e --format=ids' ).stdout.trim().split( ' ' ) ).toHaveLength( 2 );
		expect( wpCli( 'performant-cron events --hook=perfcron_e2e --limit=1 --field=hook' ).stdout.trim() ).toBe( 'perfcron_e2e_orphan' );
	} );

	test( 'events with no match exits 0 with nothing to show', () => {
		const result = wpCli( 'performant-cron events --hook=perfcron_no_such_hook --format=count' );
		expect( result.status ).toBe( 0 );
		expect( result.stdout.trim() ).toBe( '0' );
	} );

	test( 'events rejects a bad status or field with exit 1 on stderr', () => {
		const status = wpCli( 'performant-cron events --status=late' );
		expect( status.status ).toBe( 1 );
		expect( status.stdout ).toBe( '' );
		expect( status.stderr ).toContain( 'Invalid --status' );
		expect( wpCli( 'performant-cron events --fields=nope' ).status ).toBe( 1 );
	} );

	test( 'status exits 0 when cron ran recently', () => {
		setLastTick( 30 );
		const result = wpCli( 'performant-cron status --format=json' );
		expect( result.status ).toBe( 0 );
		expect( JSON.parse( result.stdout ) ).toMatchObject( { diagnosis: 'pass', problems: [] } );
		expect( wpCli( 'performant-cron status --field=orphaned' ).stdout.trim() ).toMatch( /^[1-9]\d*$/ );
	} );

	test( 'status exits 1 and explains when cron has stopped, keeping stdout clean', () => {
		setLastTick( 6 * 3600 );
		const result = wpCli( 'performant-cron status --format=json' );
		expect( result.status ).toBe( 1 );
		const data = JSON.parse( result.stdout );
		expect( data.diagnosis ).toBe( 'fail' );
		expect( data.problems[ 0 ].fix ).not.toBe( '' );
		expect( result.stderr ).toContain( 'Warning:' );
	} );
} );
