<?php
/**
 * Test-only: add or remove the Events screen's e2e events (tests/e2e/events.spec.ts).
 * Run with `wp eval-file <this file> add|remove` on the tests site.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file copy on the tests site.

$perfcron_e2e_mu = WPMU_PLUGIN_DIR . '/perfcron-e2e-events.php';
wp_delete_file( $perfcron_e2e_mu );

$perfcron_e2e_hooks = array( 'perfcron_e2e_orphan', 'perfcron_e2e_plain' );
foreach ( $perfcron_e2e_hooks as $perfcron_e2e_hook ) {
	wp_unschedule_hook( $perfcron_e2e_hook );
}

if ( 'add' === ( $args[0] ?? '' ) ) {
	// Nothing handles these hooks, so both show as orphaned.
	wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'perfcron_e2e_orphan', array( 'first', array( 'nested' => 1 ) ) );
	wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'perfcron_e2e_plain' );
	// #226: a must-use plugin also hooks core's wp_scheduled_delete, which stays core's.
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	copy( __DIR__ . '/events-loader.php', $perfcron_e2e_mu );
	if ( ! wp_next_scheduled( 'wp_scheduled_delete' ) ) {
		wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'wp_scheduled_delete' );
	}
}
