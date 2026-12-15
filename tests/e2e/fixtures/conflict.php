<?php
/**
 * Test-only: set up tests/e2e/conflict.spec.ts on the tests site (the seven SPEC §11 plugins are
 * installed by the spec). Run with `wp eval-file <this file> add|due|state|remove`.
 *
 * - `add`: the must-use handler and an hourly test event an hour ahead (so a real cron run can't move it).
 * - `due`: three single test events that are due now.
 * - `state`: our log rows for the test hooks, the hourly event's next run and the run counts, as JSON.
 * - `remove`: undo all of it.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test-only reads and cleanup of our own table.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file copy on the tests site.

global $wpdb;

$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_mu     = WPMU_PLUGIN_DIR . '/perfcron-e2e-conflict.php';
$perfcron_e2e_table  = $wpdb->prefix . 'perfcron_log';
$perfcron_e2e_hooks  = array( 'perfcron_e2e_conflict', 'perfcron_e2e_conflict_one', 'perfcron_e2e_conflict_two', 'perfcron_e2e_conflict_three' );
$perfcron_e2e_like   = $wpdb->esc_like( 'perfcron_e2e_conflict' ) . '%';

if ( 'state' === $perfcron_e2e_action ) {
	$perfcron_e2e_next = array();
	foreach ( _get_cron_array() as $perfcron_e2e_time => $perfcron_e2e_events ) {
		if ( isset( $perfcron_e2e_events['perfcron_e2e_conflict'] ) ) {
			$perfcron_e2e_next[] = $perfcron_e2e_time;
		}
	}
	echo wp_json_encode(
		array(
			'rows' => $wpdb->get_results(
				$wpdb->prepare( "SELECT hook, context, status, error FROM {$perfcron_e2e_table} WHERE hook LIKE %s ORDER BY id", $perfcron_e2e_like ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			),
			'next' => $perfcron_e2e_next,
			'runs' => (object) get_option( 'perfcron_e2e_conflict_runs', array() ),
		)
	);
	return;
}

if ( 'due' === $perfcron_e2e_action ) {
	foreach ( array_slice( $perfcron_e2e_hooks, 1 ) as $perfcron_e2e_hook ) {
		wp_schedule_single_event( time() - 60, $perfcron_e2e_hook );
	}
	return;
}

foreach ( $perfcron_e2e_hooks as $perfcron_e2e_hook ) {
	wp_unschedule_hook( $perfcron_e2e_hook );
}
$wpdb->query( $wpdb->prepare( "DELETE FROM {$perfcron_e2e_table} WHERE hook LIKE %s", $perfcron_e2e_like ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
delete_option( 'perfcron_e2e_conflict_runs' );
if ( 'remove' === $perfcron_e2e_action ) {
	wp_delete_file( $perfcron_e2e_mu );
	return;
}
if ( 'add' === $perfcron_e2e_action ) {
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	copy( __DIR__ . '/conflict-loader.php', $perfcron_e2e_mu );
	wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'perfcron_e2e_conflict' );
}
