import { execFileSync } from 'node:child_process';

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

/** Run `wp <args>` on the site under test; never throws. `args` are plain words (no user input). */
export function wpCli( args: string ): { stdout: string; stderr: string; status: number } {
	const out = `/tmp/perfcron-wp-${ process.pid }`;
	const text = testsCli( `wp ${ args } >${ out }.out 2>${ out }.err; echo $? >${ out }.code; cat ${ out }.code ${ out }.out; echo '--stderr--'; cat ${ out }.err; rm -f ${ out }.*` );
	const [ status, ...rest ] = text.split( '\n' );
	const [ stdout, stderr ] = rest.join( '\n' ).split( '--stderr--\n' );
	return { stdout, stderr: stderr ?? '', status: Number( status ) };
}

/** Test-only: set the last cron tick (seconds ago), or remove it with null. */
export function setLastTick( secondsAgo: number | null ): void {
	testsCli(
		secondsAgo === null
			? 'wp option delete perfcron_last_tick'
			: `wp option update perfcron_last_tick $(( $(date +%s) - ${ secondsAgo } ))`
	);
}
