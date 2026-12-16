<?php
/**
 * Test-only: set up tests/e2e/cli-status.spec.ts on the tests site.
 * Run with `wp eval-file <this file> healthy|stale|heavy|exhaust|remove`.
 *
 * - healthy: install the must-use plugin and record a tick now (cron is running).
 * - stale: the same, with the last tick a day back (cron has stopped: status fails).
 * - heavy / exhaust: a healthy site whose next WP-CLI command uses that much memory (see the loader).
 * - remove: delete the must-use plugin and put the last tick and alert state back.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file copy on the tests site.

$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_mu     = WPMU_PLUGIN_DIR . '/perfcron-e2e-cli-status.php';
$perfcron_e2e_saved  = 'perfcron_e2e_cli_status_saved';
$perfcron_e2e_mode   = 'perfcron_e2e_cli_status_mode';

if ( 'remove' === $perfcron_e2e_action ) {
	wp_delete_file( $perfcron_e2e_mu );
	delete_option( $perfcron_e2e_mode );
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
	return;
}

if ( ! in_array( $perfcron_e2e_action, array( 'healthy', 'stale', 'heavy', 'exhaust' ), true ) ) {
	WP_CLI::error( 'Unknown action.' );
}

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
wp_mkdir_p( WPMU_PLUGIN_DIR );
copy( __DIR__ . '/cli-status-loader.php', $perfcron_e2e_mu );
// A cron spawn from before the must-use plugin existed would record a tick as it ends.
delete_transient( 'doing_cron' );
update_option( $perfcron_e2e_mode, in_array( $perfcron_e2e_action, array( 'heavy', 'exhaust' ), true ) ? $perfcron_e2e_action : '', false );
update_option( 'perfcron_last_tick', 'stale' === $perfcron_e2e_action ? time() - DAY_IN_SECONDS : time(), true );
