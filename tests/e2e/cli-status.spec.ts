import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eAsLeftovers, e2eCliStatus, ourLogLines, readDebugLog, wpCli, wpCliExit } from './utils/debug-log';

// #228, SPEC §9 WP-CLI: `status` and `events` finish at PHP's usual 128 MB CLI limit on a site
// with a heavy plugin stack (they raise the limit as wp-admin does), and a monitor can tell their
// exit codes apart: 0 checked, cron running; 1 checked, cron stopped; 2 could not check.
const SLUG = 'performant-cron-manager';
const WOOCOMMERCE = 'woocommerce';
// Room for the spec's own set-up WP-CLI calls while WooCommerce is active, as in conflict.spec.ts.
const SETUP_ROOM = `--exec='ini_set( "memory_limit", "512M" );'`;
const COULD_NOT =/^Error: Could not check cron: Allowed memory size of \d+ bytes exhausted/m;

test.describe( 'wp performant-cron exit codes', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => clearDebugLog() );

	test.afterEach( () => {
		e2eCliStatus( 'remove' );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'a healthy site exits 0, a stopped cron exits 1', () => {
		e2eCliStatus( 'healthy' );
		const healthy = wpCliExit( 'performant-cron status --format=json' );
		expect( healthy.code, healthy.stderr ).toBe( 0 );
		expect( JSON.parse( healthy.stdout ).status ).not.toBe( 'fail' );

		e2eCliStatus( 'stale' );
		const stale = wpCliExit( 'performant-cron status --quiet' );
		expect( stale.code, stale.stderr ).toBe( 1 );
		expect( stale.stderr ).not.toContain( 'Could not check cron' );
	} );

	test( 'a command that needs more than 128 MB still finishes', () => {
		// Without wp_raise_memory_limit( 'admin' ) the fixture's 140 MB would stop PHP at 128 MB.
		e2eCliStatus( 'heavy' );
		const status = wpCliExit( 'performant-cron status --format=json' );
		expect( status.code, status.stderr ).toBe( 0 );
		expect( JSON.parse( status.stdout ).status ).toBe( 'pass' );

		const count = wpCliExit( 'performant-cron events --format=count' );
		expect( count.code, count.stderr ).toBe( 0 );
		expect( Number( count.stdout.trim() ) ).toBeGreaterThan( 0 );
	} );

	test( 'running out of memory inside the command exits 2 and says it could not check', () => {
		e2eCliStatus( 'exhaust' );
		const status = wpCliExit( 'performant-cron status --quiet' );
		expect( status.code, status.stderr ).toBe( 2 );
		expect( status.stderr ).toMatch( COULD_NOT );

		const events = wpCliExit( 'performant-cron events --format=count' );
		expect( events.code, events.stderr ).toBe( 2 );
		expect( events.stderr ).toMatch( COULD_NOT );
	} );

	test( 'with WooCommerce active, status and events exit 0 at 128 MB', () => {
		// With MEMORY_LIMIT set (bin/dev), PHP's own limit is that low for WP-CLI too, and WooCommerce's own load
		// under WP-CLI (its REST index, since 11.4) goes past 128 MB before any of our code runs. Nothing of ours to fix.
		const limit = wpCli( `eval 'echo getenv( "PERFCRON_MEMORY_LIMIT" );'` ).trim();
		test.skip( '' !== limit, `MEMORY_LIMIT=${ limit } is set: WooCommerce's own load under WP-CLI needs more than that, outside our code.` );
		// CI's site has no WooCommerce and may not reach WordPress.org: install it if it can.
		const installed = wpCli( `plugin is-installed ${ WOOCOMMERCE } && echo yes` ).trim() === 'yes';
		if ( ! installed ) {
			for ( const source of [ WOOCOMMERCE, `wp-content/plugins/${ SLUG }/artifacts/${ WOOCOMMERCE }.*.zip` ] ) {
				wpCli( `plugin install ${ source }` );
				if ( wpCli( `plugin is-installed ${ WOOCOMMERCE } && echo yes` ).trim() === 'yes' ) {
					break;
				}
			}
		}
		const available = wpCli( `plugin is-installed ${ WOOCOMMERCE } && echo yes` ).trim() === 'yes';
		test.skip( ! available, 'WooCommerce is not installed and could not be: the site cannot reach downloads.wordpress.org and there is no zip in artifacts/.' );
		const wasActive = wpCli( `plugin is-active ${ WOOCOMMERCE } && echo yes` ).trim() === 'yes';
		e2eAsLeftovers( 'mark' );
		if ( ! wasActive ) {
			// WP-CLI, not requestUtils: its plugin list was read before WooCommerce was installed.
			// The activation runs WooCommerce's installer at the CLI's own limit, as a site that already has it set up.
			wpCli( `plugin activate ${ WOOCOMMERCE }` );
		}
		try {
			expect( wpCli( `${ SETUP_ROOM } plugin is-active ${ WOOCOMMERCE } && echo yes` ).trim() ).toBe( 'yes' );
			// The set-up call only, not the commands under test: since 11.4 WooCommerce builds its whole
			// REST index in every WP-CLI command, past 128 MB on its own. Ours raise the limit first (#228).
			e2eCliStatus( 'healthy', SETUP_ROOM );
			const status = wpCliExit( 'performant-cron status --format=json' );
			expect( status.code, status.stderr ).toBe( 0 );
			const count = wpCliExit( 'performant-cron events --format=count' );
			expect( count.code, count.stderr ).toBe( 0 );
			expect( Number( count.stdout.trim().split( '\n' ).pop() ) ).toBeGreaterThan( 0 );
		} finally {
			if ( ! wasActive ) {
				wpCli( `${ SETUP_ROOM } plugin deactivate ${ WOOCOMMERCE }` );
			}
			if ( ! installed ) {
				wpCli( `plugin delete ${ WOOCOMMERCE }` );
			}
			// WooCommerce's pending actions would fail once due, without its callbacks (#369).
			e2eAsLeftovers( 'clean' );
		}
	} );
} );
