<?php
/**
 * Test-only: set up tests/e2e/pause.spec.ts on the tests site.
 * Run with `wp eval-file <this file> add|remove|state`. Two hourly events share a hook with different
 * args (only one is paused in the spec) and a single event can't be paused. A must-use handler counts
 * the runs per first arg; `state` prints those counts, the next runs and the paused keys as JSON.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file copy on the tests site.

$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_mu     = WPMU_PLUGIN_DIR . '/perfcron-e2e-pause.php';

if ( 'state' === $perfcron_e2e_action ) {
	$perfcron_e2e_next = array();
	foreach ( _get_cron_array() as $perfcron_e2e_time => $perfcron_e2e_hooks ) {
		foreach ( $perfcron_e2e_hooks['perfcron_e2e_pause'] ?? array() as $perfcron_e2e_event ) {
			$perfcron_e2e_next[ $perfcron_e2e_event['args'][0] ] = $perfcron_e2e_time;
		}
	}
	echo wp_json_encode(
		array(
			'runs'   => (object) get_option( 'perfcron_e2e_pause_runs', array() ),
			'next'   => (object) $perfcron_e2e_next,
			'paused' => array_values( (array) get_option( 'perfcron_paused_hooks', array() ) ),
		)
	);
	return;
}

wp_unschedule_hook( 'perfcron_e2e_pause' );
wp_unschedule_hook( 'perfcron_e2e_once_pause' );
delete_option( 'perfcron_e2e_pause_runs' );
delete_option( 'perfcron_paused_hooks' );
if ( 'remove' === $perfcron_e2e_action ) {
	wp_delete_file( $perfcron_e2e_mu );
	return;
}
if ( 'add' === $perfcron_e2e_action ) {
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	copy( __DIR__ . '/pause-loader.php', $perfcron_e2e_mu );
	// An hour ahead, so a real cron run during the spec can't move them.
	wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'perfcron_e2e_pause', array( 'a' ) );
	wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'perfcron_e2e_pause', array( 'b' ) );
	wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'perfcron_e2e_once_pause' );
}
