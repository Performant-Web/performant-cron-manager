<?php
/**
 * Test-only: cron outage and fresh-tick states for tests/e2e/org/no-nags.spec.ts and a11y.spec.ts.
 * Run with `wp eval-file <this file> outage|fresh|healthy|nag-on|nag-off`.
 *
 * - outage: keep the last tick and alert state aside, set the tick a day back (SPEC §8 F8), and
 *   install a must-use plugin that stops wp-cron.php requests, so no spawn records a tick meanwhile.
 * - fresh: keep the last tick and alert state aside and record a tick now (the Overview's green
 *   state, for tests/e2e/org/a11y.spec.ts). Failed runs other specs logged in the last 24 hours
 *   move two days back, as in tests/e2e/fixtures/diagnosis.php, and so do failed Action Scheduler
 *   actions whose last attempt was in the last 24 hours (#381), so green depends only on cron.
 * - healthy: remove the must-use plugin and put the tick, alert state, moved runs and moved
 *   actions back.
 * - nag-on / nag-off: the self-check's must-use plugin, which prints a notice of ours on every admin screen.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file writes on the tests site.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test-only moves of our own table's rows.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names: ours and Action Scheduler's.

global $wpdb;

$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_hold   = WPMU_PLUGIN_DIR . '/perfcron-e2e-hold-cron.php';
$perfcron_e2e_nag    = WPMU_PLUGIN_DIR . '/perfcron-e2e-nag.php';
$perfcron_e2e_saved  = 'perfcron_e2e_no_nags_saved';
$perfcron_e2e_moved  = 'perfcron_e2e_no_nags_moved_runs';
$perfcron_e2e_table  = $wpdb->prefix . 'perfcron_log';
$perfcron_e2e_as     = $wpdb->prefix . 'actionscheduler_actions';
$perfcron_e2e_as_set = 'perfcron_e2e_no_nags_moved_actions';
// No table until Action Scheduler first runs on the site: then no action can have failed.
$perfcron_e2e_has_as = $perfcron_e2e_as === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfcron_e2e_as ) ) );

if ( 'outage' === $perfcron_e2e_action || 'fresh' === $perfcron_e2e_action ) {
	if ( false === get_option( $perfcron_e2e_saved ) ) {
		update_option(
			$perfcron_e2e_saved,
			array(
				'tick'  => get_option( 'perfcron_last_tick', null ),
				'state' => get_option( 'perfcron_alert_state', null ),
			),
			false
		);
	}
}

if ( 'fresh' === $perfcron_e2e_action ) {
	update_option( 'perfcron_last_tick', time(), true );
	if ( false === get_option( $perfcron_e2e_moved ) ) {
		$perfcron_e2e_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$perfcron_e2e_table} WHERE status = 'failed' AND started_at >= %s", gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		update_option( $perfcron_e2e_moved, array_map( 'intval', $perfcron_e2e_ids ), false );
		foreach ( $perfcron_e2e_ids as $perfcron_e2e_id ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$perfcron_e2e_table} SET started_at = started_at - INTERVAL 2 DAY WHERE id = %d", $perfcron_e2e_id ) );
		}
	}
	// The Overview's "Action Scheduler actions failed in the last 24 hours" counts by last attempt (GMT).
	if ( $perfcron_e2e_has_as && false === get_option( $perfcron_e2e_as_set ) ) {
		$perfcron_e2e_ids = $wpdb->get_col( $wpdb->prepare( "SELECT action_id FROM {$perfcron_e2e_as} WHERE status = 'failed' AND last_attempt_gmt >= %s", gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		update_option( $perfcron_e2e_as_set, array_map( 'intval', $perfcron_e2e_ids ), false );
		foreach ( $perfcron_e2e_ids as $perfcron_e2e_id ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$perfcron_e2e_as} SET last_attempt_gmt = last_attempt_gmt - INTERVAL 2 DAY, last_attempt_local = last_attempt_local - INTERVAL 2 DAY WHERE action_id = %d", $perfcron_e2e_id ) );
		}
	}
	return;
}

if ( 'outage' === $perfcron_e2e_action ) {
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	file_put_contents( $perfcron_e2e_hold, "<?php\nif ( wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {\n\texit;\n}\n" );
	// A cron spawn from before the must-use plugin existed would record a tick as it ends.
	delete_transient( 'doing_cron' );
	update_option( 'perfcron_last_tick', time() - DAY_IN_SECONDS, true );
	return;
}

if ( 'healthy' === $perfcron_e2e_action ) {
	wp_delete_file( $perfcron_e2e_hold );
	$perfcron_e2e_old = get_option( $perfcron_e2e_saved );
	if ( is_array( $perfcron_e2e_old ) ) {
		foreach ( array( 'tick' => 'perfcron_last_tick', 'state' => 'perfcron_alert_state' ) as $perfcron_e2e_key => $perfcron_e2e_option ) {
			if ( null === $perfcron_e2e_old[ $perfcron_e2e_key ] ) {
				delete_option( $perfcron_e2e_option );
			} else {
				update_option( $perfcron_e2e_option, $perfcron_e2e_old[ $perfcron_e2e_key ], true );
			}
		}
	}
	delete_option( $perfcron_e2e_saved );
	foreach ( array_map( 'intval', (array) get_option( $perfcron_e2e_moved, array() ) ) as $perfcron_e2e_id ) {
		$wpdb->query( $wpdb->prepare( "UPDATE {$perfcron_e2e_table} SET started_at = started_at + INTERVAL 2 DAY WHERE id = %d", $perfcron_e2e_id ) );
	}
	delete_option( $perfcron_e2e_moved );
	foreach ( array_map( 'intval', (array) get_option( $perfcron_e2e_as_set, array() ) ) as $perfcron_e2e_id ) {
		$wpdb->query( $wpdb->prepare( "UPDATE {$perfcron_e2e_as} SET last_attempt_gmt = last_attempt_gmt + INTERVAL 2 DAY, last_attempt_local = last_attempt_local + INTERVAL 2 DAY WHERE action_id = %d", $perfcron_e2e_id ) );
	}
	delete_option( $perfcron_e2e_as_set );
	return;
}

if ( 'nag-on' === $perfcron_e2e_action ) {
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	copy( __DIR__ . '/no-nags-loader.php', $perfcron_e2e_nag );
	return;
}

if ( 'nag-off' === $perfcron_e2e_action ) {
	wp_delete_file( $perfcron_e2e_nag );
}
