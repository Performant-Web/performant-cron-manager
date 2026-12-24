import { execFileSync, spawnSync } from 'node:child_process';

// wp-content/debug.log of the site under test, read and cleared through wp-env's tests-cli
// container, or directly when the tests run inside the site's own container (bin/check sets
// PERFCRON_WP_ROOT to the WordPress folder).
const PLUGIN_PATH = 'plugins/performant-cron-manager/';

function testsCli( script: string ): string {
	const options = { encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } as const;
	const root = process.env.PERFCRON_WP_ROOT;
	if ( root ) {
		return execFileSync( 'sh', [ '-c', script ], { ...options, cwd: root } );
	}
	return execFileSync( 'npx', [ 'wp-env', 'run', 'tests-cli', 'sh', '-c', script ], options );
}

export function clearDebugLog(): void {
	testsCli( ': > wp-content/debug.log' );
}

/** Test-only switch: a deliberate PHP notice from our plugin's folder (tests/e2e/fixtures/deliberate-notice.php). */
export function deliberateNotice( on: boolean ): void {
	testsCli(
		on
			? 'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/deliberate-notice-loader.php wp-content/mu-plugins/perfcron-deliberate-notice.php'
			: 'rm -f wp-content/mu-plugins/perfcron-deliberate-notice.php'
	);
}

/** Test-only switch: every admin request right-to-left (tests/e2e/fixtures/rtl.php, #202). */
export function e2eRtl( on: boolean ): void {
	testsCli(
		on
			? 'mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/rtl.php wp-content/mu-plugins/perfcron-e2e-rtl.php'
			: 'rm -f wp-content/mu-plugins/perfcron-e2e-rtl.php'
	);
}

export function readDebugLog(): string {
	return testsCli( 'cat wp-content/debug.log 2>/dev/null || true' );
}

/**
 * Lines that are ours: anything mentioning our plugin's files, and any fatal error.
 * Core and other plugins may log deprecations on trunk or new PHP versions; those aren't ours to fix.
 */
export function ourLogLines( log: string ): string[] {
	return log
		.split( '\n' )
		.filter( ( line ) => line.includes( PLUGIN_PATH ) || /PHP Fatal error/.test( line ) );
}

/** Test-only events for the Events screen (tests/e2e/fixtures/events.php). */
export function e2eEvents( action: 'add' | 'remove' ): void {
	testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/events.php ${ action }` );
}

/** Test-only run-log rows for the Log screen (tests/e2e/fixtures/log.php). */
export function e2eLog( action: 'add' | 'empty' | 'drop' | 'remove' ): void {
	testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/log.php ${ action }` );
}

/** Test-only hooks, events and loopback switch for the Run now spec (tests/e2e/fixtures/run-now.php). Returns what it prints. */
export function e2eRunNow( action: 'add' | 'many' | 'block' | 'unblock' | 'unpause' | 'remove' | 'list' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/run-now.php ${ action }` );
}

/** Test-only overdue event whose last logged run failed (#234, tests/e2e/fixtures/last-run.php). */
export function e2eLastRun( action: 'add' | 'remove' ): void {
	testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/last-run.php ${ action }` );
}

/** Test-only orphaned events for the Remove spec (tests/e2e/fixtures/remove.php). Returns what it prints. */
export function e2eRemove( action: 'add' | 'remove' | 'list' | 'drop-once' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/remove.php ${ action }` );
}

/** Test-only due events and a server-cron-only site for the WP-CLI spec (tests/e2e/fixtures/cli-cron.php). Returns what it prints. */
export function e2eCliCron( action: 'add' | 'state' | 'remove' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/cli-cron.php ${ action }` );
}

/** Run WP-CLI on the tests site and return its output; a non-zero exit is not an error (status exits 1 when cron has stopped). */
export function wpCli( command: string ): string {
	return testsCli( `wp ${ command } || true` );
}

/**
 * Run WP-CLI on the tests site with PHP's CLI memory limit at `memoryLimit` (as on most hosts),
 * and return its exit code, STDOUT and STDERR apart (#228: monitors read the exit code).
 */
export function wpCliExit( command: string, memoryLimit = '128M' ): { code: number | null; stdout: string; stderr: string } {
	const script = `php -d memory_limit=${ memoryLimit } "$(command -v wp)" ${ command }`;
	const root = process.env.PERFCRON_WP_ROOT;
	const result = root
		? spawnSync( 'sh', [ '-c', script ], { cwd: root, encoding: 'utf8' } )
		: spawnSync( 'npx', [ 'wp-env', 'run', 'tests-cli', 'sh', '-c', script ], { encoding: 'utf8' } );
	// `wp-env run` exits 1 for any failure and prints the command's own code ("Command failed with exit code 2").
	const reported = root ? null : /Command failed with exit code (\d+)/.exec( result.stderr );
	return { code: reported ? Number( reported[ 1 ] ) : result.status, stdout: result.stdout, stderr: result.stderr };
}

/**
 * Test-only cron states and memory use for the WP-CLI status spec (tests/e2e/fixtures/cli-status.php).
 * wpArgs go before the command, such as conflict.spec.ts's --exec that gives the set-up call room.
 */
export function e2eCliStatus( action: 'healthy' | 'stale' | 'heavy' | 'exhaust' | 'remove', wpArgs = '' ): void {
	testsCli( `wp ${ wpArgs } eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/cli-status.php ${ action }` );
}

/**
 * Test-only: mark the newest Action Scheduler action before a spec installs a plugin that uses it,
 * and clean the actions added since once the plugin is gone (tests/e2e/fixtures/as-leftovers.php, #369).
 */
export function e2eAsLeftovers( action: 'mark' | 'clean', wpArgs = '' ): void {
	testsCli( `wp ${ wpArgs } eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/as-leftovers.php ${ action }` );
}

/** Test-only run-log rows, and a dropped table, for the WP-CLI log spec (tests/e2e/fixtures/cli-log.php). */
export function e2eCliLog( action: 'add' | 'drop' | 'remove' ): void {
	testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/cli-log.php ${ action }` );
}

/** Test-only Action Scheduler actions for the Action Scheduler tab (tests/e2e/fixtures/action-scheduler.php). */
export function e2eActionScheduler( action: 'add' | 'remove' ): void {
	testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/action-scheduler.php ${ action }` );
}

/** Test-only leftover scan for the lifecycle spec (tests/e2e/fixtures/leftovers.php). Returns what it prints. */
export function e2eLeftovers( action: 'scan' | 'state' | 'add-leftover' | 'remove-leftover' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/leftovers.php ${ action }` );
}

/** Test-only cron outage and deliberate notice for the no-nags spec (tests/e2e/fixtures/no-nags.php). */
export function e2eNoNags( action: 'outage' | 'fresh' | 'healthy' | 'nag-on' | 'nag-off' ): void {
	testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/no-nags.php ${ action }` );
}

/** Test-only events and run counter for the Pause spec (tests/e2e/fixtures/pause.php). Returns what it prints. */
export function e2ePause( action: 'add' | 'remove' | 'state' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/pause.php ${ action }` );
}

/** Test-only outgoing-request recorder for the no-outbound spec (tests/e2e/fixtures/outbound.php). Returns what it prints. */
export function e2eOutbound( action: 'install' | 'read' | 'probe' | 'leftovers' | 'remove' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/outbound.php ${ action }` );
}

/** Test-only German locale, test translation and early-load switch for the textdomain spec (tests/e2e/fixtures/textdomain.php). Returns what it prints. */
export function e2eTextdomain( action: 'locale-on' | 'locale-off' | 'early-on' | 'early-off' | 'state' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/textdomain.php ${ action }` );
}

/** Test-only pain P5 scenarios for the diagnosis causes spec (tests/e2e/fixtures/diagnosis.php). Returns what it prints. */
export function e2eDiagnosis( action: DiagnosisScenario | 'reset' | 'leftovers' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/diagnosis.php ${ action }` );
}

export type DiagnosisScenario = 'loopback-blocked' | 'http-auth' | 'firewall' | 'cloudflare' | 'disabled-stopped' | 'disabled-server-cron' | 'alternate';

/** Test-only events, run counter and pause state for the WP Crontrol spec (tests/e2e/fixtures/crontrol.php). Returns what it prints. */
export function e2eCrontrol( action: 'add' | 'due' | 'state' | 'remove' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/crontrol.php ${ action }` );
}

/** Test-only owned events for the Delete spec (tests/e2e/fixtures/delete.php). Returns what it prints. */
export function e2eDelete( action: 'add' | 'remove' | 'list' | 'drop' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/delete.php ${ action }` );
}

/** Test-only event for the Edit spec (tests/e2e/fixtures/edit.php). Returns what it prints. */
export function e2eEdit( action: 'add' | 'remove' | 'state' | 'tz', zone = '' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/edit.php ${ action } '${ zone }'` );
}

/** Test-only performance harness for the frontend-zero spec (tests/e2e/fixtures/perf.php). Returns what it prints. */
export function e2ePerf( action: 'install' | 'urls' | 'read' | 'sql' | 'reset' | 'probe-on' | 'probe-off' | 'alert-status' | 'remove', ...args: string[] ): string {
	const quoted = args.map( ( arg ) => ` '${ arg.replace( /'/g, `'\\''` ) }'` ).join( '' );
	return testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/perf.php ${ action }${ quoted }` );
}

/** Test-only missed scheduled posts for the Events screen (tests/e2e/fixtures/missed.php). */
export function e2eMissed( action: 'add' | 'remove' ): void {
	testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/missed.php ${ action }` );
}

/** Test-only handler and cleanup for the Add event spec (tests/e2e/fixtures/add-event.php). Returns what it prints. */
export function e2eAddEvent( action: 'add' | 'remove' | 'state' ): string {
	return testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/add-event.php ${ action }` );
}

/** Test-only events, Action Scheduler actions and cron switch for the accuracy spec (tests/e2e/fixtures/accuracy.php). */
export function e2eAccuracy( action: 'add' | 'stop' | 'remove' ): void {
	testsCli( `wp eval-file wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/accuracy.php ${ action }` );
}
