<?php
/**
 * Must-use plugin for tests/e2e/cli-status.spec.ts (test-only). Copied into the tests site's
 * wp-content/mu-plugins by tests/e2e/fixtures/cli-status.php, which sets the mode:
 *
 * - heavy: inside our command, hold 140 MB, as a large plugin stack does: more than PHP's usual
 *   128 MB CLI limit, well under the 256 MB that wp_raise_memory_limit( 'admin' ) gives.
 * - exhaust: inside our command, use memory until PHP stops, whatever the limit.
 *
 * Both start in `perfcron_overdue_grace`, which `status` and `events` call once they run.
 * While it is installed, wp-cron.php requests stop, so no spawn records a tick under the spec.
 *
 * @package Performant\CronManager
 */

if ( wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
	exit;
}

add_filter(
	'perfcron_overdue_grace',
	static function ( $grace ) {
		static $ballast = null;
		$mode = defined( 'WP_CLI' ) && WP_CLI ? get_option( 'perfcron_e2e_cli_status_mode' ) : '';
		if ( 'heavy' === $mode && null === $ballast ) {
			$ballast = str_repeat( 'x', 140 * MB_IN_BYTES );
		}
		if ( 'exhaust' === $mode ) {
			// The crash is the point: keep it out of debug.log, which CI fails on any fatal error.
			ini_set( 'log_errors', '0' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Test-only.
			$ballast = array();
			while ( true ) {
				$ballast[] = str_repeat( 'x', MB_IN_BYTES );
			}
		}
		return $grace;
	}
);
