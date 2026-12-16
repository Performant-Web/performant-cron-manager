<?php
/**
 * Test-only: set up tests/e2e/edit-event.spec.ts on the tests site.
 * Run with `wp eval-file <this file> add|remove|state|tz <zone>`. add schedules one daily event with
 * a must-use handler (so it isn't orphaned) and empties its log rows; state prints its scheduled
 * copies as JSON; tz sets the site timezone ('' for UTC); remove undoes all of it.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file copy on the tests site.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test-only cleanup of the fixture's log rows.

$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_hook   = 'perfcron_e2e_edit';
$perfcron_e2e_mu     = WPMU_PLUGIN_DIR . '/perfcron-e2e-edit.php';

if ( 'state' === $perfcron_e2e_action ) {
	$perfcron_e2e_found = array();
	foreach ( _get_cron_array() as $perfcron_e2e_time => $perfcron_e2e_hooks ) {
		foreach ( $perfcron_e2e_hooks[ $perfcron_e2e_hook ] ?? array() as $perfcron_e2e_event ) {
			$perfcron_e2e_found[] = array(
				'timestamp' => $perfcron_e2e_time,
				'schedule'  => $perfcron_e2e_event['schedule'],
				'args'      => $perfcron_e2e_event['args'],
			);
		}
	}
	echo wp_json_encode( $perfcron_e2e_found );
	return;
}

if ( 'tz' === $perfcron_e2e_action ) {
	update_option( 'timezone_string', $args[1] ?? '' );
	update_option( 'gmt_offset', 0 );
	return;
}

global $wpdb;
wp_unschedule_hook( $perfcron_e2e_hook );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}perfcron_log WHERE hook = %s", $perfcron_e2e_hook ) );
wp_delete_file( $perfcron_e2e_mu );
update_option( 'timezone_string', '' );
update_option( 'gmt_offset', 0 );

if ( 'add' === $perfcron_e2e_action ) {
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	copy( __DIR__ . '/edit-loader.php', $perfcron_e2e_mu );
	wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', $perfcron_e2e_hook, array( 'x' ) );
}
