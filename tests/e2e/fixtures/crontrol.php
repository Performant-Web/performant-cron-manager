<?php
/**
 * Test-only: set up tests/e2e/crontrol.spec.ts on the tests site (WP Crontrol is installed by the spec).
 * Run with `wp eval-file <this file> add|due|state|remove`.
 *
 * - `add`: the must-use handler, an hourly test event an hour ahead (so a real cron run can't move it),
 *   and two events WP Crontrol handles, a week ahead (they are only listed, never run).
 * - `due`: three single test events that are due, older than any fixture event; releases the doing_cron lock and
 *   prints the lock and, for each of the three, the time the cron array holds it at (null if it is not scheduled).
 * - `state`: our log rows for the test hooks, the hourly event's next run, the run counts and both
 *   plugins' paused lists, as JSON. Also `lock` (the doing_cron transient and its age in seconds) and
 *   `due` (when each of the three due events is still scheduled, or null). Read only.
 * - `remove`: undo all of it, including both plugins' pauses.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test-only reads and cleanup of our own table.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file copy on the tests site.

global $wpdb;

$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_mu     = WPMU_PLUGIN_DIR . '/perfcron-e2e-crontrol.php';
$perfcron_e2e_table  = $wpdb->prefix . 'perfcron_log';
$perfcron_e2e_hooks  = array( 'perfcron_e2e_crontrol', 'perfcron_e2e_crontrol_one', 'perfcron_e2e_crontrol_two', 'perfcron_e2e_crontrol_three' );
$perfcron_e2e_theirs = array( 'crontrol_url_cron_job', 'crontrol/alerts_digest' );
$perfcron_e2e_like   = $wpdb->esc_like( 'perfcron_e2e_crontrol' ) . '%';

// For each of the three due hooks, the time the cron array holds it at (the first, as it is sorted), or null.
// Both `state` and `due` read it back from the cron array, so `due` reports what is scheduled, not what was meant (#435).
$perfcron_e2e_due_times = function () use ( $perfcron_e2e_hooks ) {
	$times = array();
	foreach ( array_slice( $perfcron_e2e_hooks, 1 ) as $perfcron_e2e_hook ) {
		$at = null;
		foreach ( _get_cron_array() as $perfcron_e2e_time => $perfcron_e2e_events ) {
			if ( isset( $perfcron_e2e_events[ $perfcron_e2e_hook ] ) ) {
				$at = (int) $perfcron_e2e_time;
				break;
			}
		}
		$times[] = $at;
	}
	return $times;
};

if ( 'state' === $perfcron_e2e_action ) {
	$perfcron_e2e_next = array();
	foreach ( _get_cron_array() as $perfcron_e2e_time => $perfcron_e2e_events ) {
		if ( isset( $perfcron_e2e_events['perfcron_e2e_crontrol'] ) ) {
			$perfcron_e2e_next[] = $perfcron_e2e_time;
		}
	}
	// The lock as stored (false from get_transient() means none). Its age says whether a run holds it or it is stale.
	$perfcron_e2e_lock = get_transient( 'doing_cron' );
	echo wp_json_encode(
		array(
			'lock'     => array(
				'value' => false === $perfcron_e2e_lock ? null : $perfcron_e2e_lock,
				'age_s' => false === $perfcron_e2e_lock ? null : time() - (int) $perfcron_e2e_lock,
			),
			'due'      => $perfcron_e2e_due_times(),
			'rows'     => $wpdb->get_results(
				$wpdb->prepare( "SELECT hook, context, status, error FROM {$perfcron_e2e_table} WHERE hook LIKE %s ORDER BY id", $perfcron_e2e_like ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			),
			'next'     => $perfcron_e2e_next,
			'runs'     => (object) get_option( 'perfcron_e2e_crontrol_runs', array() ),
			'paused'   => array_values( (array) get_option( 'perfcron_paused_hooks', array() ) ),
			'crontrol' => array_keys( (array) get_option( 'wp_crontrol_paused', array() ) ),
		)
	);
	return;
}

if ( 'due' === $perfcron_e2e_action ) {
	// Older than anything the large fixture leaves overdue (up to 2 h): WP-Cron runs due events oldest first,
	// so on a big site these three would otherwise queue behind ~1,000 fixture events and miss the poll window.
	$perfcron_e2e_when = time() - DAY_IN_SECONDS;
	foreach ( array_slice( $perfcron_e2e_hooks, 1 ) as $perfcron_e2e_hook ) {
		wp_schedule_single_event( $perfcron_e2e_when, $perfcron_e2e_hook );
	}
	// A run already working through the backlog holds the lock for up to a minute and never sees these events;
	// release it (as WP Crontrol's Run now does) so the spec's next wp-cron.php request starts a run that does.
	delete_transient( 'doing_cron' );
	// Printed from this same process, so a cron run on the stack can't move the events before the spec reads them.
	$perfcron_e2e_lock = get_transient( 'doing_cron' );
	echo wp_json_encode(
		array(
			'lock' => false === $perfcron_e2e_lock ? null : $perfcron_e2e_lock,
			'due'  => $perfcron_e2e_due_times(),
		)
	);
	return;
}

foreach ( array_merge( $perfcron_e2e_hooks, $perfcron_e2e_theirs ) as $perfcron_e2e_hook ) {
	wp_unschedule_hook( $perfcron_e2e_hook );
}
$wpdb->query( $wpdb->prepare( "DELETE FROM {$perfcron_e2e_table} WHERE hook LIKE %s", $perfcron_e2e_like ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
delete_option( 'perfcron_e2e_crontrol_runs' );
delete_option( 'perfcron_paused_hooks' );
delete_option( 'wp_crontrol_paused' );
if ( 'remove' === $perfcron_e2e_action ) {
	wp_delete_file( $perfcron_e2e_mu );
	return;
}
if ( 'add' === $perfcron_e2e_action ) {
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	copy( __DIR__ . '/crontrol-loader.php', $perfcron_e2e_mu );
	wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'perfcron_e2e_crontrol' );
	$perfcron_e2e_url = array(
		'url'    => 'https://example.invalid/perfcron-e2e',
		'method' => 'GET',
		'name'   => 'perfcron e2e',
	);
	wp_schedule_event( time() + WEEK_IN_SECONDS, 'daily', 'crontrol_url_cron_job', array( $perfcron_e2e_url ) );
	wp_schedule_event( time() + WEEK_IN_SECONDS, 'daily', 'crontrol/alerts_digest' );
}
