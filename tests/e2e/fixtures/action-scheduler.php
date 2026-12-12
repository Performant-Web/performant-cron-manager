<?php
/**
 * Test-only: set up the Action Scheduler tab's actions (tests/e2e/action-scheduler.spec.ts) on the
 * tests site. Run with `wp eval-file <this file> add|remove`. add empties Action Scheduler's tables,
 * adds actions of known statuses, and installs a must-use plugin that stops Action Scheduler's
 * queue runner (zero concurrent batches), so no action changes status while the spec runs.
 * It also marks Action Scheduler's (empty) post-store migration complete, as that migration does on a
 * fresh site, so Action Scheduler stops scheduling its own migration action into the counts.
 * remove deletes the fixture's actions and the must-use plugin.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test-only fixture on a throwaway site.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only fixture.

global $wpdb;
$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_mu     = WPMU_PLUGIN_DIR . '/perfcron-e2e-hold-action-scheduler.php';
$perfcron_e2e_group  = 'perfcron-e2e';
$perfcron_e2e_hook   = 'perfcron_e2e_as';

if ( 'remove' === $perfcron_e2e_action ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE hook IN ( %s, %s )", $perfcron_e2e_hook, $perfcron_e2e_hook . '_other' ) );
	wp_delete_file( $perfcron_e2e_mu );
	return;
}
if ( 'add' !== $perfcron_e2e_action ) {
	return;
}

wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents( $perfcron_e2e_mu, "<?php\nadd_filter( 'action_scheduler_queue_runner_concurrent_batches', '__return_zero' );\n" );

ActionScheduler_DataController::mark_migration_complete();
$wpdb->query( "DELETE FROM {$wpdb->prefix}actionscheduler_logs" );
$wpdb->query( "DELETE FROM {$wpdb->prefix}actionscheduler_actions" );

$perfcron_e2e_store = ActionScheduler::store();
$perfcron_e2e_add   = static function ( int $offset, bool $other = false ) use ( $perfcron_e2e_hook, $perfcron_e2e_group ): int {
	$suffix = $other ? '_other' : '';
	return (int) as_schedule_single_action( time() + $offset, $perfcron_e2e_hook . $suffix, array( wp_rand() ), $perfcron_e2e_group . str_replace( '_', '-', $suffix ) );
};

// Pending 6, of which past due (more than 10 minutes late) 3: one in the perfcron-e2e-other
// group with the perfcron_e2e_as_other hook, for the filters.
$perfcron_e2e_add( HOUR_IN_SECONDS );
$perfcron_e2e_add( DAY_IN_SECONDS );
$perfcron_e2e_add( -5 * MINUTE_IN_SECONDS );
$perfcron_e2e_add( -HOUR_IN_SECONDS );
$perfcron_e2e_add( -DAY_IN_SECONDS );
$perfcron_e2e_add( -3 * HOUR_IN_SECONDS, true );
// Complete 3, failed 2 (one of them in the other group, whose last log message is Action Scheduler's "action created"), canceled 2, in progress 0.
for ( $perfcron_e2e_i = 0; $perfcron_e2e_i < 3; $perfcron_e2e_i++ ) {
	$perfcron_e2e_store->mark_complete( $perfcron_e2e_add( -2 * HOUR_IN_SECONDS ) );
}
$perfcron_e2e_failed = $perfcron_e2e_add( -2 * HOUR_IN_SECONDS );
$perfcron_e2e_store->mark_failure( $perfcron_e2e_failed );
// A second later than Action Scheduler's own "action created" entry, so it is the last one.
ActionScheduler::logger()->log( $perfcron_e2e_failed, 'action failed via WP Cron: e2e failure', as_get_datetime_object( time() + 1 ) );
$perfcron_e2e_store->mark_failure( $perfcron_e2e_add( -4 * HOUR_IN_SECONDS, true ) );
$perfcron_e2e_store->cancel_action( $perfcron_e2e_add( 2 * DAY_IN_SECONDS ) );
$perfcron_e2e_store->cancel_action( $perfcron_e2e_add( 2 * DAY_IN_SECONDS ) );
