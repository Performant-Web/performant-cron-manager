<?php
/**
 * Must-use handler for tests/e2e/crontrol.spec.ts (test-only), copied into the tests site's
 * wp-content/mu-plugins by tests/e2e/fixtures/crontrol.php. Counts each run of the spec's hooks.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Test-only names, prefixed perfcron_e2e.

foreach ( array( 'perfcron_e2e_crontrol', 'perfcron_e2e_crontrol_one', 'perfcron_e2e_crontrol_two', 'perfcron_e2e_crontrol_three' ) as $perfcron_e2e_hook ) {
	add_action(
		$perfcron_e2e_hook,
		static function (): void {
			$hook          = (string) current_filter();
			$runs          = (array) get_option( 'perfcron_e2e_crontrol_runs', array() );
			$runs[ $hook ] = (int) ( $runs[ $hook ] ?? 0 ) + 1;
			update_option( 'perfcron_e2e_crontrol_runs', $runs, false );
		}
	);
}
