<?php
/**
 * Test-only: set up one pain P5 scenario for tests/e2e/diagnosis-causes.spec.ts on the tests site.
 * Run with `wp eval-file <this file> <scenario>|reset|leftovers`.
 *
 * - <scenario>: loopback-blocked, http-auth, firewall, cloudflare, disabled-stopped,
 *   disabled-server-cron or alternate. Copies diagnosis-loader.php into mu-plugins and stores the
 *   scenario in an option the loader reads. The two DISABLE_WP_CRON scenarios set the last tick
 *   3 hours or 3 minutes back; the original tick is kept aside until `reset`. The server cron
 *   scenario also moves failed runs other specs logged in the last 24 hours two days back, so the
 *   Overview's green state depends only on cron (SPEC §8 F1).
 * - reset: remove the loader and the option, and put the last tick and the moved runs back.
 * - leftovers: print this spec's files in mu-plugins as JSON (other specs check their own).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file copy on the tests site.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test-only moves of our own table's rows.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is ours.

global $wpdb;

$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_mu     = WPMU_PLUGIN_DIR . '/perfcron-e2e-diagnosis.php';
$perfcron_e2e_saved  = 'perfcron_e2e_diagnosis_saved_tick';
$perfcron_e2e_moved  = 'perfcron_e2e_diagnosis_moved_runs';
$perfcron_e2e_table  = $wpdb->prefix . 'perfcron_log';
$perfcron_e2e_ticks  = array(
	'disabled-stopped'     => 3 * HOUR_IN_SECONDS,
	'disabled-server-cron' => 3 * MINUTE_IN_SECONDS,
);
$perfcron_e2e_all    = array( 'loopback-blocked', 'http-auth', 'firewall', 'cloudflare', 'disabled-stopped', 'disabled-server-cron', 'alternate' );

if ( 'leftovers' === $perfcron_e2e_action ) {
	$perfcron_e2e_files = glob( WPMU_PLUGIN_DIR . '/perfcron-e2e-diagnosis*' );
	echo wp_json_encode( array_map( 'basename', false === $perfcron_e2e_files ? array() : $perfcron_e2e_files ) );
	return;
}

if ( 'reset' === $perfcron_e2e_action ) {
	wp_delete_file( $perfcron_e2e_mu );
	delete_option( 'perfcron_e2e_diagnosis' );
	$perfcron_e2e_old = get_option( $perfcron_e2e_saved );
	if ( is_array( $perfcron_e2e_old ) ) {
		if ( null === $perfcron_e2e_old['tick'] ) {
			delete_option( 'perfcron_last_tick' );
		} else {
			update_option( 'perfcron_last_tick', $perfcron_e2e_old['tick'], true );
		}
	}
	delete_option( $perfcron_e2e_saved );
	foreach ( array_map( 'intval', (array) get_option( $perfcron_e2e_moved, array() ) ) as $perfcron_e2e_id ) {
		$wpdb->query( $wpdb->prepare( "UPDATE {$perfcron_e2e_table} SET started_at = started_at + INTERVAL 2 DAY WHERE id = %d", $perfcron_e2e_id ) );
	}
	delete_option( $perfcron_e2e_moved );
	return;
}

if ( ! in_array( $perfcron_e2e_action, $perfcron_e2e_all, true ) ) {
	WP_CLI::error( 'Unknown scenario: ' . $perfcron_e2e_action );
}

if ( false === get_option( $perfcron_e2e_saved ) ) {
	update_option( $perfcron_e2e_saved, array( 'tick' => get_option( 'perfcron_last_tick', null ) ), false );
}
update_option( 'perfcron_e2e_diagnosis', $perfcron_e2e_action, false );
wp_mkdir_p( WPMU_PLUGIN_DIR );
copy( __DIR__ . '/diagnosis-loader.php', $perfcron_e2e_mu );
// A cron spawn from before the loader existed would record a tick as it ends.
delete_transient( 'doing_cron' );
if ( isset( $perfcron_e2e_ticks[ $perfcron_e2e_action ] ) ) {
	update_option( 'perfcron_last_tick', time() - $perfcron_e2e_ticks[ $perfcron_e2e_action ], true );
}
if ( 'disabled-server-cron' === $perfcron_e2e_action && false === get_option( $perfcron_e2e_moved ) ) {
	$perfcron_e2e_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$perfcron_e2e_table} WHERE status = 'failed' AND started_at >= %s", gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
	update_option( $perfcron_e2e_moved, array_map( 'intval', $perfcron_e2e_ids ), false );
	foreach ( $perfcron_e2e_ids as $perfcron_e2e_id ) {
		$wpdb->query( $wpdb->prepare( "UPDATE {$perfcron_e2e_table} SET started_at = started_at - INTERVAL 2 DAY WHERE id = %d", $perfcron_e2e_id ) );
	}
}
