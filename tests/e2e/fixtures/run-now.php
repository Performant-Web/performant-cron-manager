<?php
/**
 * Test-only: set up tests/e2e/run-now.spec.ts on the tests site.
 * Run with `wp eval-file <this file> add|many|block|unblock|unpause|remove|list`. `unpause` resumes perfcron_e2e_run_ok (clears its pause key) and changes nothing else. `many` adds 101 events
 * on one hook (#315), more than GET /events returns in one page. `list` prints the
 * perfcron_e2e_run_ok events as JSON (next run, schedule), to check Run now left them alone.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file copy on the tests site.

$perfcron_e2e_action = $args[0] ?? '';

// Pause keys are perfcron_paused_hooks entries: hook . ':' . md5( serialize( $args ) ). run_ok has no args.
function perfcron_e2e_unpause_run_ok() {
	update_option( 'perfcron_paused_hooks', array_values( array_diff( (array) get_option( 'perfcron_paused_hooks', array() ), array( 'perfcron_e2e_run_ok:' . md5( serialize( array() ) ) ) ) ) );
}
$perfcron_e2e_mu     = WPMU_PLUGIN_DIR . '/perfcron-e2e-run-now.php';

if ( 'list' === $perfcron_e2e_action ) {
	$perfcron_e2e_found = array();
	foreach ( _get_cron_array() as $perfcron_e2e_time => $perfcron_e2e_hooks ) {
		foreach ( $perfcron_e2e_hooks['perfcron_e2e_run_ok'] ?? array() as $perfcron_e2e_event ) {
			$perfcron_e2e_found[] = array(
				'next_run' => $perfcron_e2e_time,
				'schedule' => $perfcron_e2e_event['schedule'],
			);
		}
	}
	echo wp_json_encode( $perfcron_e2e_found );
	return;
}
if ( 'many' === $perfcron_e2e_action ) {
	for ( $perfcron_e2e_i = 1; $perfcron_e2e_i <= 101; $perfcron_e2e_i++ ) {
		wp_schedule_single_event( time() + HOUR_IN_SECONDS + $perfcron_e2e_i * MINUTE_IN_SECONDS, 'perfcron_e2e_run_many', array( $perfcron_e2e_i ) );
	}
	return;
}
if ( 'block' === $perfcron_e2e_action || 'unblock' === $perfcron_e2e_action ) {
	update_option( 'perfcron_e2e_block_loopback', 'block' === $perfcron_e2e_action ? 1 : 0 );
	return;
}
if ( 'unpause' === $perfcron_e2e_action ) {
	perfcron_e2e_unpause_run_ok();
	return;
}

foreach ( array( 'perfcron_e2e_run_ok', 'perfcron_e2e_run_throws', 'perfcron_e2e_run_not_in_ajax', 'perfcron_e2e_run_once', 'perfcron_e2e_run_many' ) as $perfcron_e2e_hook ) {
	wp_unschedule_hook( $perfcron_e2e_hook );
}
delete_option( 'perfcron_e2e_block_loopback' );
perfcron_e2e_unpause_run_ok();
if ( 'remove' === $perfcron_e2e_action ) {
	wp_delete_file( $perfcron_e2e_mu );
	return;
}
if ( 'add' === $perfcron_e2e_action ) {
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	copy( __DIR__ . '/run-now-loader.php', $perfcron_e2e_mu );
	// An hour ahead, so a real cron run during the spec can't move it. Prints the next run.
	$perfcron_e2e_next = time() + HOUR_IN_SECONDS;
	wp_schedule_event( $perfcron_e2e_next, 'hourly', 'perfcron_e2e_run_ok' );
	wp_schedule_single_event( $perfcron_e2e_next, 'perfcron_e2e_run_throws' );
	wp_schedule_single_event( $perfcron_e2e_next, 'perfcron_e2e_run_not_in_ajax' );
	// Overdue by an hour (#235); the hooks file keeps real cron from running it.
	wp_schedule_single_event( time() - HOUR_IN_SECONDS, 'perfcron_e2e_run_once' );
	if ( ! wp_next_scheduled( 'wp_scheduled_delete' ) ) {
		wp_schedule_event( $perfcron_e2e_next, 'daily', 'wp_scheduled_delete' );
	}
	echo (int) $perfcron_e2e_next;
}
