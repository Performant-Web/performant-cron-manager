import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eCliLog, ourLogLines, readDebugLog, wpCliExit } from './utils/debug-log';

// #158, SPEC §9 WP-CLI: `wp performant-cron log` prints the run log through WP-CLI's formats, and a
// missing table is an error (exit 1) with the fix, never an empty list a script would trust.
const SLUG = 'performant-cron-manager';

type Row = { hook: string; status: string; error: string; owner: string; started_at: string };

test.describe( 'wp performant-cron log', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => {
		clearDebugLog();
		e2eCliLog( 'add' );
	} );

	test.afterEach( () => {
		e2eCliLog( 'remove' );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'filters, formats and counts the run log', () => {
		const json = wpCliExit( 'performant-cron log --hook=perfcron_e2e_log_a --format=json' );
		expect( json.code, json.stderr ).toBe( 0 );
		const rows = JSON.parse( json.stdout ) as Row[];
		expect( rows.map( ( row ) => [ row.hook, row.status ] ) ).toEqual( [
			[ 'perfcron_e2e_log_a', 'ok' ],
			[ 'perfcron_e2e_log_a', 'ok' ],
		] );
		expect( rows[ 0 ].owner ).toBe( 'WordPress core' );

		const failed = JSON.parse( wpCliExit( 'performant-cron log --hook=perfcron_e2e_log_b --status=failed --format=json' ).stdout ) as Row[];
		expect( failed.map( ( row ) => row.error ) ).toEqual( [ 'Boom\n#0 trace' ] );

		const csv = wpCliExit( 'performant-cron log --hook=perfcron_e2e_log_b --fields=hook,error --format=csv' );
		expect( csv.stdout.trim().split( '\n' ) ).toEqual( [ 'hook,error', 'perfcron_e2e_log_b,Boom' ] );

		expect( wpCliExit( 'performant-cron log --hook=perfcron_e2e_log_a --limit=1 --format=count' ).stdout.trim() ).toBe( '2' );
		expect( wpCliExit( 'performant-cron log --hook=perfcron_e2e_log_a --limit=1 --field=hook' ).stdout.trim() ).toBe( 'perfcron_e2e_log_a' );
		expect( wpCliExit( 'performant-cron log --hook=perfcron_e2e_log_none --format=json' ) ).toMatchObject( { code: 0, stdout: '[]' } );
	} );

	test( 'the CSV header ends with the five activity columns (SPEC F14)', () => {
		const header = wpCliExit( 'performant-cron log --hook=perfcron_e2e_log_a --format=csv' ).stdout.split( '\n' )[ 0 ];
		expect( header ).toMatch( /,http_requests,http_failed,emails,emails_failed,queries$/ );
	} );

	test( 'a missing table exits 1 with the fix', () => {
		e2eCliLog( 'drop' );
		for ( const format of [ 'table', 'count' ] ) {
			const result = wpCliExit( `performant-cron log --format=${ format }` );
			expect( result.code ).toBe( 1 );
			expect( result.stdout ).toBe( '' );
			expect( result.stderr ).toContain( 'Error: Run log unavailable: table missing. Fix:' );
		}
	} );
} );
