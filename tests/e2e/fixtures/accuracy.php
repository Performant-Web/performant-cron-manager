<?php
/**
 * Test-only: set up tests/e2e/accuracy.spec.ts on the tests site.
 * Run with `wp eval-file <this file> add|stop|remove`.
 *
 * - add: the five events of #450 with handlers (one single 3 hours ahead, one daily, one twice daily,
 *   one late: 10 minutes and 30 seconds back, just past the 10-minute grace of SPEC §8 F2, and one
 *   with arguments), a sixth hourly and paused, Action Scheduler actions in each status (empty tables first), the site
 *   timezone set to Pacific/Auckland, and a must-use plugin that keeps cron still: page loads and
 *   wp-cron.php start no run, and Action Scheduler's queue runner is off, so nothing moves while
 *   the spec reads WP-CLI and the screens. The last tick is now (cron "working").
 * - stop: the same site with DISABLE_WP_CRON set and the last tick 3 hours back (nothing runs cron).
 * - remove: take it all away and put the timezone and last tick back.
 *
 * The spec reads the truth from WP-CLI, never from the plugin's classes. Only the set-up here writes.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test-only fixture on a throwaway site.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file writes on the tests site.

global $wpdb;

$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_mu     = WPMU_PLUGIN_DIR . '/perfcron-e2e-accuracy.php';
$perfcron_e2e_saved  = 'perfcron_e2e_accuracy_saved';
$perfcron_e2e_hooks  = array( 'perfcron_e2e_acc_due', 'perfcron_e2e_acc_future', 'perfcron_e2e_acc_daily', 'perfcron_e2e_acc_twicedaily', 'perfcron_e2e_acc_args', 'perfcron_e2e_acc_paused' );
$perfcron_e2e_as     = array( 'perfcron_e2e_acc_as' );

foreach ( $perfcron_e2e_hooks as $perfcron_e2e_hook ) {
	wp_unschedule_hook( $perfcron_e2e_hook );
}
delete_option( 'perfcron_e2e_accuracy_disabled' );
if ( class_exists( 'ActionScheduler_DataController' ) ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE hook = %s", $perfcron_e2e_as[0] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
}

if ( 'remove' === $perfcron_e2e_action ) {
	wp_delete_file( $perfcron_e2e_mu );
	$perfcron_e2e_old = get_option( $perfcron_e2e_saved );
	if ( is_array( $perfcron_e2e_old ) ) {
		update_option( 'timezone_string', $perfcron_e2e_old['timezone'], true );
		if ( null === $perfcron_e2e_old['tick'] ) {
			delete_option( 'perfcron_last_tick' );
		} else {
			update_option( 'perfcron_last_tick', $perfcron_e2e_old['tick'], true );
		}
	}
	delete_option( $perfcron_e2e_saved );
	delete_option( 'perfcron_paused_hooks' );
	return;
}

if ( 'stop' === $perfcron_e2e_action ) {
	update_option( 'perfcron_e2e_accuracy_disabled', 1, false );
	update_option( 'perfcron_last_tick', time() - 3 * HOUR_IN_SECONDS, true );
	return;
}

if ( 'add' !== $perfcron_e2e_action ) {
	WP_CLI::error( 'Unknown action.' );
}

if ( false === get_option( $perfcron_e2e_saved ) ) {
	update_option(
		$perfcron_e2e_saved,
		array(
			'timezone' => (string) get_option( 'timezone_string', '' ),
			'tick'     => get_option( 'perfcron_last_tick', null ),
		),
		false
	);
}
update_option( 'timezone_string', 'Pacific/Auckland', true );
update_option( 'perfcron_last_tick', time(), true );

wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents(
	$perfcron_e2e_mu,
	"<?php\n" .
	"// Test-only (tests/e2e/fixtures/accuracy.php): handlers for the spec's hooks, and no cron run.\n" .
	'foreach ( ' . var_export( $perfcron_e2e_hooks, true ) . " as \$hook ) {\n" . // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes the hook list into the must-use plugin.
	"\tadd_action( \$hook, static function (): void {} );\n" .
	"}\n" .
	"remove_action( 'wp_loaded', '_wp_cron' );\n" .
	"if ( wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {\n\texit;\n}\n" .
	"add_filter( 'action_scheduler_queue_runner_concurrent_batches', '__return_zero' );\n" .
	"if ( get_option( 'perfcron_e2e_accuracy_disabled' ) && ! defined( 'DISABLE_WP_CRON' ) ) {\n\tdefine( 'DISABLE_WP_CRON', true );\n}\n"
);

$perfcron_e2e_now = time();
wp_schedule_single_event( $perfcron_e2e_now - 10 * MINUTE_IN_SECONDS - 30, 'perfcron_e2e_acc_due' );
wp_schedule_single_event( $perfcron_e2e_now + 3 * HOUR_IN_SECONDS + 17, 'perfcron_e2e_acc_future' );
wp_schedule_event( $perfcron_e2e_now + DAY_IN_SECONDS + 41, 'daily', 'perfcron_e2e_acc_daily' );
wp_schedule_event( $perfcron_e2e_now + 7 * HOUR_IN_SECONDS + 23, 'twicedaily', 'perfcron_e2e_acc_twicedaily' );
wp_schedule_single_event( $perfcron_e2e_now + 5 * HOUR_IN_SECONDS + 9, 'perfcron_e2e_acc_args', array( 'x', 2, array( 'key' => 'value' ) ) );
wp_schedule_event( $perfcron_e2e_now + 30 * MINUTE_IN_SECONDS + 5, 'hourly', 'perfcron_e2e_acc_paused' );
update_option( 'perfcron_paused_hooks', array( 'perfcron_e2e_acc_paused:' . md5( serialize( array() ) ) ), false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- The key WordPress derives for an event's arguments.

// Action Scheduler: every status the tab counts, in a store that holds only these.
if ( class_exists( 'ActionScheduler_DataController' ) ) {
	ActionScheduler_DataController::mark_migration_complete();
	$wpdb->query( "DELETE FROM {$wpdb->prefix}actionscheduler_logs" );
	$wpdb->query( "DELETE FROM {$wpdb->prefix}actionscheduler_actions" );
	$perfcron_e2e_store = ActionScheduler::store();
	$perfcron_e2e_make  = static fn( int $offset ): int => (int) as_schedule_single_action( $perfcron_e2e_now + $offset, $perfcron_e2e_as[0], array( wp_rand() ), 'perfcron-e2e-acc' );
	$perfcron_e2e_make( HOUR_IN_SECONDS );
	$perfcron_e2e_make( DAY_IN_SECONDS );
	$perfcron_e2e_make( -5 * MINUTE_IN_SECONDS ); // Late, but inside the 10 minutes.
	$perfcron_e2e_make( -HOUR_IN_SECONDS ); // Past due.
	$perfcron_e2e_make( -DAY_IN_SECONDS ); // Past due.
	$perfcron_e2e_store->mark_complete( $perfcron_e2e_make( -2 * HOUR_IN_SECONDS ) );
	$perfcron_e2e_store->mark_complete( $perfcron_e2e_make( -2 * HOUR_IN_SECONDS ) );
	$perfcron_e2e_store->mark_failure( $perfcron_e2e_make( -3 * HOUR_IN_SECONDS ) );
	$perfcron_e2e_store->cancel_action( $perfcron_e2e_make( 2 * DAY_IN_SECONDS ) );
}
