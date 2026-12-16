<?php
/**
 * Test-only: set up tests/e2e/cli-cron.spec.ts on the tests site.
 * Run with `wp eval-file <this file> add|state|remove`. `add` schedules two due events, two that
 * throw for later, and sets the last tick a day back; `state` prints the last tick and the spec hooks' log rows as JSON.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test-only reads and cleanup of our own table.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file copy on the tests site.

global $wpdb;

$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_mu     = WPMU_PLUGIN_DIR . '/perfcron-e2e-cli-cron.php';
$perfcron_e2e_hooks  = array( 'perfcron_e2e_cli_one', 'perfcron_e2e_cli_two', 'perfcron_e2e_cli_throws', 'perfcron_e2e_cli_fatal' );
$perfcron_e2e_table  = $wpdb->prefix . 'perfcron_log';

if ( 'state' === $perfcron_e2e_action ) {
	$perfcron_e2e_rows = $wpdb->get_results(
		$wpdb->prepare( "SELECT hook, context, status, error FROM {$perfcron_e2e_table} WHERE hook IN (%s, %s, %s, %s) ORDER BY id", $perfcron_e2e_hooks ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		ARRAY_A
	);
	echo wp_json_encode(
		array(
			'last_tick' => (int) get_option( 'perfcron_last_tick' ),
			'rows'      => $perfcron_e2e_rows,
		)
	);
	return;
}

foreach ( $perfcron_e2e_hooks as $perfcron_e2e_hook ) {
	wp_unschedule_hook( $perfcron_e2e_hook );
}
$wpdb->query( $wpdb->prepare( "DELETE FROM {$perfcron_e2e_table} WHERE hook IN (%s, %s, %s, %s)", $perfcron_e2e_hooks ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
if ( 'remove' === $perfcron_e2e_action ) {
	wp_delete_file( $perfcron_e2e_mu );
	return;
}
if ( 'add' === $perfcron_e2e_action ) {
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	copy( __DIR__ . '/cli-cron-loader.php', $perfcron_e2e_mu );
	// This process loaded before the loader existed: without DISABLE_WP_CRON it would spawn cron for the due events as it ends.
	require $perfcron_e2e_mu;
	wp_schedule_single_event( time() - 60, 'perfcron_e2e_cli_one' );
	wp_schedule_single_event( time() - 60, 'perfcron_e2e_cli_two' );
	// Not due, so --due-now leaves them alone: the spec runs them by name.
	wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'perfcron_e2e_cli_throws' );
	wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'perfcron_e2e_cli_fatal' );
	// A cron spawn from before the loader existed leaves its lock; --due-now would skip while it lasts.
	delete_transient( 'doing_cron' );
	// A day back: cron looks stopped until a tick is recorded.
	update_option( 'perfcron_last_tick', time() - DAY_IN_SECONDS, true );
}
