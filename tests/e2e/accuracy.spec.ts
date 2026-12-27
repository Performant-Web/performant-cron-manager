import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eAccuracy, ourLogLines, readDebugLog, wpCli, wpCliExit } from './utils/debug-log';

// #391, part of #386: the screens say what WordPress itself says. The truth is read from WP-CLI
// (`wp cron event list`, `wp cron schedule list`, `wp cron test`, `wp action-scheduler action list`),
// never from this plugin's classes, then compared with the Events, Action Scheduler and Overview
// screens. A difference is a defect (priority:1, both values): change the screen, not this spec.
const SLUG = 'performant-cron-manager';
const EVENTS = `tools.php?page=${ SLUG }&tab=events`;
const AS_TAB = `tools.php?page=${ SLUG }&tab=as`;
const OVERVIEW = `tools.php?page=${ SLUG }`;
const ACTION_SCHEDULER = 'action-scheduler';
// Under wp-env the site's URL is http://localhost:8889, which the tests-cli container (where WP-CLI runs) can't reach: its
// own port 80 is not 8889. `wp cron test` then fails its loopback with cURL error 7 whatever the site's cron state. Send
// that one request to the web container instead. Elsewhere (PERFCRON_WP_ROOT, the dev image) the URL works as it is.
const LOOPBACK = process.env.PERFCRON_WP_ROOT
	? ''
	: `--exec='WP_CLI::add_wp_hook( "cron_request", static function ( $request ) { $request["url"] = str_replace( "localhost:8889", "tests-wordpress", $request["url"] ); return $request; } );'`;
const PAST_DUE_AFTER = 600; // Seconds late before Action Scheduler's past-due count (SPEC §8 F5).
const OVERDUE_AFTER = 600; // Seconds late before an event is overdue (SPEC §8 F2).

type CliEvent = { hook: string; args: unknown[]; next_run_gmt: string; recurrence: string; interval: number | null };
type CliSchedule = { name: string; display: string; interval: number };
type CliAction = { id: number; hook: string; status: string; scheduled_date: string };

const cliJson = < T >( command: string ): T => JSON.parse( wpCli( command ) ) as T;
// WP-CLI prints UTC as "Y-m-d H:i:s" (cron) or ISO 8601 with an offset (Action Scheduler).
const epoch = ( gmt: string ): number => Date.parse( /[T+]/.test( gmt ) ? gmt : gmt.replace( ' ', 'T' ) + 'Z' ) / 1000;

/** A Unix time as "YYYY-MM-DD HH:MM:SS" in the time zone `zone`. */
function siteTime( seconds: number, zone: string ): string {
	const parts = new Intl.DateTimeFormat( 'en-CA', {
		timeZone: zone,
		year: 'numeric',
		month: '2-digit',
		day: '2-digit',
		hour: '2-digit',
		minute: '2-digit',
		second: '2-digit',
		hourCycle: 'h23',
	} ).formatToParts( new Date( seconds * 1000 ) );
	const get = ( type: string ) => parts.find( ( part ) => part.type === type )?.value;
	return `${ get( 'year' ) }-${ get( 'month' ) }-${ get( 'day' ) } ${ get( 'hour' ) }:${ get( 'minute' ) }:${ get( 'second' ) }`;
}

test.describe( 'Accuracy: the screens match WP-CLI', () => {
	let activated = false;
	let zone = ''; // The site's, from `wp option get timezone_string` (the fixture sets Pacific/Auckland, so it differs from UTC).

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
		const plugins = ( await requestUtils.rest( { path: '/wp/v2/plugins' } ) ) as { plugin: string; status: string }[];
		const plugin = plugins.find( ( item ) => item.plugin.split( '/' )[ 0 ] === ACTION_SCHEDULER );
		expect( plugin, 'Action Scheduler is installed (CI companion, dev image)' ).toBeDefined();
		if ( plugin?.status !== 'active' ) {
			await requestUtils.activatePlugin( ACTION_SCHEDULER );
			activated = true;
		}
		e2eAccuracy( 'add' );
		zone = wpCli( 'option get timezone_string' ).trim();
		expect( zone, 'the site has a named time zone' ).not.toBe( '' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		e2eAccuracy( 'remove' );
		if ( activated ) {
			await requestUtils.deactivatePlugin( ACTION_SCHEDULER );
		}
	} );

	test.beforeEach( () => clearDebugLog() );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'Events: count, hook, recurrence, next run and lateness of every event', async ( { admin, page } ) => {
		const events = cliJson< CliEvent[] >( 'cron event list --fields=hook,args,next_run_gmt,recurrence,interval --format=json' );
		const schedules = cliJson< CliSchedule[] >( 'cron schedule list --format=json' );
		const now = Math.floor( Date.now() / 1000 );
		expect( events.length ).toBeGreaterThan( 4 );

		await admin.visitAdminPage( EVENTS );
		const rows = page.locator( '#perfcron-events tbody tr' );
		await expect( page.locator( '#perfcron-events-state' ) ).toHaveText( `${ events.length } events` );
		await expect( rows ).toHaveCount( events.length ); // One page: 50 rows at most.

		const seen: string[] = [];
		for ( const event of events ) {
			const at = epoch( event.next_run_gmt );
			const hookRow = rows.locator( 'td.perfcron-hook code', { hasText: new RegExp( `^${ event.hook }$` ) } ).locator( 'xpath=ancestor::tr' );
			// Hook (a), next run to the second (b), and in site time (c).
			await expect( hookRow.first(), `${ event.hook } is listed with next run ${ event.next_run_gmt } UTC` ).toBeVisible();
			await expect( hookRow.first().locator( 'td:has(time) span.perfcron-muted' ) ).toContainText( siteTime( at, zone ) );

			// Recurrence (d): "Once", or the display name WordPress gives that interval.
			const display = event.interval ? schedules.find( ( schedule ) => schedule.interval === event.interval )?.display : 'Once';
			expect( display, `${ event.hook } has a known schedule` ).toBeDefined();
			await expect( hookRow.first().locator( 'td' ).nth( 2 ) ).toHaveText( display as string );

			// Arguments: the stored ones, exactly as WP-CLI lists them; "None" (no <details>) when there are none.
			const argsCell = hookRow.first().locator( 'td' ).nth( 4 );
			if ( event.args.length ) {
				const shown = await argsCell.locator( 'details pre' ).textContent();
				expect( JSON.parse( shown ?? 'null' ), `${ event.hook } shows its arguments` ).toEqual( event.args );
			} else {
				await expect( argsCell.locator( 'details' ), `${ event.hook } has no arguments` ).toHaveCount( 0 );
			}

			// Late (e): the same ten minutes SPEC §8 F2 names; paused events show as Paused instead.
			const late = at < now - OVERDUE_AFTER && event.hook !== 'perfcron_e2e_acc_paused';
			if ( late ) {
				await expect( hookRow.first().locator( '.perfcron-status' ), `${ event.hook } is late` ).toHaveText( 'Overdue' );
			} else if ( event.hook.startsWith( 'perfcron_e2e_acc_' ) && event.hook !== 'perfcron_e2e_acc_paused' ) {
				await expect( hookRow.first().locator( '.perfcron-status' ), `${ event.hook } is not late` ).toHaveText( 'Scheduled' );
			}
			seen.push( event.hook );
		}
		expect( seen ).toHaveLength( events.length );
	} );

	test( 'Events: the five known events (and a paused one) show what the fixture scheduled', async ( { admin, page } ) => {
		const events = cliJson< CliEvent[] >( 'cron event list --fields=hook,args,next_run_gmt,recurrence,interval --format=json' );
		const mine = events.filter( ( event ) => event.hook.startsWith( 'perfcron_e2e_acc_' ) );
		expect( mine.map( ( event ) => event.hook ).sort() ).toEqual( [
			'perfcron_e2e_acc_args',
			'perfcron_e2e_acc_daily',
			'perfcron_e2e_acc_due',
			'perfcron_e2e_acc_future',
			'perfcron_e2e_acc_paused',
			'perfcron_e2e_acc_twicedaily',
		] );
		const byHook = ( hook: string ) => mine.find( ( event ) => event.hook === hook );
		expect( byHook( 'perfcron_e2e_acc_args' )?.args ).toEqual( [ 'x', 2, { key: 'value' } ] );

		await admin.visitAdminPage( EVENTS );
		const status = ( hook: string ) => page.locator( '#perfcron-events tbody tr', { hasText: hook } ).locator( '.perfcron-status' );
		await expect( status( 'perfcron_e2e_acc_due' ) ).toHaveText( 'Overdue' );
		await expect( status( 'perfcron_e2e_acc_future' ) ).toHaveText( 'Scheduled' );
		await expect( status( 'perfcron_e2e_acc_daily' ) ).toHaveText( 'Scheduled' );
		await expect( status( 'perfcron_e2e_acc_twicedaily' ) ).toHaveText( 'Scheduled' );
		await expect( status( 'perfcron_e2e_acc_args' ) ).toHaveText( 'Scheduled' );
		// WP-CLI lists a paused event like any other (it stays in the cron array); only this plugin knows it is held back.
		await expect( status( 'perfcron_e2e_acc_paused' ) ).toHaveText( 'Paused' );
		expect( mine.some( ( event ) => event.hook === 'perfcron_e2e_acc_paused' ), 'WP-CLI lists the paused event' ).toBe( true );
	} );

	test( 'Action Scheduler: the count in each status and the past-due count', async ( { admin, page } ) => {
		const actions = cliJson< CliAction[] >( 'action-scheduler action list --per_page=-1 --fields=id,hook,status,scheduled_date --format=json' );
		const count = ( status: string ) => actions.filter( ( action ) => action.status === status ).length;
		const now = Math.floor( Date.now() / 1000 );
		const pastDue = actions.filter( ( action ) => action.status === 'pending' && epoch( action.scheduled_date ) < now - PAST_DUE_AFTER ).length;
		expect( actions.length, 'Action Scheduler holds the fixture actions' ).toBeGreaterThan( 0 );

		await admin.visitAdminPage( AS_TAB );
		const rows = page.locator( '#perfcron-as tbody tr' );
		await expect( rows ).toHaveCount( 6 );
		await expect( rows.locator( 'td' ) ).toHaveText( [
			String( count( 'pending' ) ),
			String( count( 'in-progress' ) ),
			String( count( 'complete' ) ),
			String( count( 'failed' ) ),
			String( count( 'canceled' ) ),
			String( pastDue ),
		] );
	} );

	test( 'Overview: with WP-Cron working it is not red, as `wp cron test` passes', async ( { admin, page } ) => {
		const result = wpCliExit( `${ LOOPBACK } cron test` );
		expect( result.code, `wp cron test: ${ result.stdout }${ result.stderr }` ).toBe( 0 );

		await admin.visitAdminPage( OVERVIEW );
		await expect( page.getByRole( 'heading', { level: 2, name: /^Cron status: (Healthy|Needs attention)$/ } ) ).toBeVisible();
		await expect( page.locator( '.perfcron-overview' ) ).not.toHaveClass( /perfcron-overview-red/ );
	} );

	test( 'Overview: with DISABLE_WP_CRON and nothing running it is red, as `wp cron test` fails', async ( { admin, page } ) => {
		e2eAccuracy( 'stop' );
		try {
			const result = wpCliExit( 'cron test' );
			expect( result.code, `wp cron test: ${ result.stdout }${ result.stderr }` ).not.toBe( 0 );

			await admin.visitAdminPage( OVERVIEW );
			await expect( page.getByRole( 'heading', { level: 2, name: 'Cron status: Not working' } ) ).toBeVisible();
			await expect( page.locator( '.perfcron-overview' ) ).toHaveClass( /perfcron-overview-red/ );
		} finally {
			e2eAccuracy( 'add' );
		}
	} );
} );
