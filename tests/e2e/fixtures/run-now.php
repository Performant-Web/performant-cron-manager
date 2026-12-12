<?php
/**
 * Test-only: set up tests/e2e/run-now.spec.ts on the tests site.
 * Run with `wp eval-file <this file> add|remove|block|unblock|state`.
 * add installs the must-use callbacks and schedules the events; state prints JSON the spec checks.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.

global $wpdb;
$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_mu     = WPMU_PLUGIN_DIR . '/perfcron-e2e-run-now.php';
$perfcron_e2e_args   = array( 'alpha', 2 );

switch ( $perfcron_e2e_action ) {
	case 'add':
	case 'remove':
		wp_unschedule_hook( 'perfcron_e2e_run' );
		wp_unschedule_hook( 'perfcron_e2e_fatal' );
		delete_option( 'perfcron_e2e_ran' );
		delete_option( 'perfcron_e2e_block_loopback' );
		wp_delete_file( $perfcron_e2e_mu );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test-only: start from no Run now rows for our hooks.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}perfcron_log WHERE hook IN (%s, %s, %s)", 'perfcron_e2e_run', 'perfcron_e2e_fatal', 'delete_expired_transients' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( 'add' === $perfcron_e2e_action ) {
			wp_mkdir_p( WPMU_PLUGIN_DIR );
			copy( __DIR__ . '/run-now-hooks.php', $perfcron_e2e_mu );
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'perfcron_e2e_run', $perfcron_e2e_args );
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'perfcron_e2e_fatal' );
			if ( ! wp_next_scheduled( 'delete_expired_transients' ) ) {
				wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'delete_expired_transients' );
			}
		}
		break;
	case 'block':
		update_option( 'perfcron_e2e_block_loopback', 1, false );
		break;
	case 'unblock':
		delete_option( 'perfcron_e2e_block_loopback' );
		break;
	case 'state':
		$perfcron_e2e_count = 0;
		foreach ( _get_cron_array() as $perfcron_e2e_events ) {
			$perfcron_e2e_count += count( $perfcron_e2e_events['perfcron_e2e_run'] ?? array() );
		}
		$perfcron_e2e_table = $wpdb->prefix . 'perfcron_log';
		echo wp_json_encode(
			array(
				'next'  => wp_next_scheduled( 'perfcron_e2e_run', $perfcron_e2e_args ),
				'count' => $perfcron_e2e_count,
				'ran'   => get_option( 'perfcron_e2e_ran', null ),
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-only read of our own table.
				'log'   => $wpdb->get_results( "SELECT hook, status, context, error FROM {$perfcron_e2e_table} WHERE hook IN ('perfcron_e2e_run', 'perfcron_e2e_fatal', 'delete_expired_transients') ORDER BY id", ARRAY_A ),
			)
		);
		break;
}
