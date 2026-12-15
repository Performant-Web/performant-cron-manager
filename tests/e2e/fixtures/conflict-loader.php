<?php
/**
 * Must-use handler for tests/e2e/conflict.spec.ts (test-only), copied into the tests site's
 * wp-content/mu-plugins by tests/e2e/fixtures/conflict.php. Counts each run of the spec's hooks.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Test-only names, prefixed perfcron_e2e.

foreach ( array( 'perfcron_e2e_conflict', 'perfcron_e2e_conflict_one', 'perfcron_e2e_conflict_two', 'perfcron_e2e_conflict_three' ) as $perfcron_e2e_hook ) {
	add_action(
		$perfcron_e2e_hook,
		static function (): void {
			$hook          = (string) current_filter();
			$runs          = (array) get_option( 'perfcron_e2e_conflict_runs', array() );
			$runs[ $hook ] = (int) ( $runs[ $hook ] ?? 0 ) + 1;
			update_option( 'perfcron_e2e_conflict_runs', $runs, false );
		}
	);
}
