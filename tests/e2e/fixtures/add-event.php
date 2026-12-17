<?php
/**
 * Test-only: set up tests/e2e/add-event.spec.ts on the tests site.
 * Run with `wp eval-file <this file> add|remove|state`. add installs a must-use handler for
 * perfcron_e2e_added (perfcron_e2e_added_orphan stays without one); state prints the scheduled
 * events of both hooks as JSON; add and remove both unschedule them and empty their log rows.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file copy on the tests site.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test-only cleanup of the fixture's log rows.

$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_hooks  = array( 'perfcron_e2e_added', 'perfcron_e2e_added_orphan' );
$perfcron_e2e_mu     = WPMU_PLUGIN_DIR . '/perfcron-e2e-add-event.php';

if ( 'state' === $perfcron_e2e_action ) {
	$perfcron_e2e_found = array();
	foreach ( _get_cron_array() as $perfcron_e2e_time => $perfcron_e2e_by_hook ) {
		foreach ( $perfcron_e2e_hooks as $perfcron_e2e_hook ) {
			foreach ( $perfcron_e2e_by_hook[ $perfcron_e2e_hook ] ?? array() as $perfcron_e2e_event ) {
				$perfcron_e2e_found[] = array(
					'hook'      => $perfcron_e2e_hook,
					'timestamp' => $perfcron_e2e_time,
					'schedule'  => $perfcron_e2e_event['schedule'],
					'args'      => $perfcron_e2e_event['args'],
				);
			}
		}
	}
	echo wp_json_encode( $perfcron_e2e_found );
	return;
}

global $wpdb;
foreach ( $perfcron_e2e_hooks as $perfcron_e2e_hook ) {
	wp_unschedule_hook( $perfcron_e2e_hook );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}perfcron_log WHERE hook = %s", $perfcron_e2e_hook ) );
}
wp_delete_file( $perfcron_e2e_mu );

if ( 'add' === $perfcron_e2e_action ) {
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	copy( __DIR__ . '/add-event-loader.php', $perfcron_e2e_mu );
}
