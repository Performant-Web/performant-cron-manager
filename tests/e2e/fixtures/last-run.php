<?php
/**
 * Test-only: an overdue event whose last logged run failed (#234: tests/e2e/overview.spec.ts and
 * events.spec.ts). Run with `wp eval-file <this file> add|remove` on the tests site. add holds the
 * cron lock, so a real cron run can't run the event (or log another run) while the specs run.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file copy on the tests site.

use Performant\CronManager\Core\RunLog\RunLog;

global $wpdb;
$perfcron_e2e_log  = new RunLog( $wpdb );
$perfcron_e2e_hook = 'perfcron_e2e_last_failed';

$perfcron_e2e_mu   = WPMU_PLUGIN_DIR . '/perfcron-e2e-last-run.php';

wp_delete_file( $perfcron_e2e_mu );
wp_unschedule_hook( $perfcron_e2e_hook );
$wpdb->delete( $perfcron_e2e_log->table(), array( 'hook' => $perfcron_e2e_hook ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
delete_transient( 'doing_cron' );
if ( 'add' !== ( $args[0] ?? '' ) ) {
	return;
}

// spawn_cron() and wp-cron.php both skip while this lock is fresh.
set_transient( 'doing_cron', sprintf( '%.22F', microtime( true ) + 5 * MINUTE_IN_SECONDS ) );
$perfcron_e2e_log->create_table();
wp_mkdir_p( WPMU_PLUGIN_DIR );
copy( __DIR__ . '/last-run-loader.php', $perfcron_e2e_mu ); // Handled, so overdue rather than orphaned.
wp_schedule_single_event( time() - HOUR_IN_SECONDS, $perfcron_e2e_hook );
$perfcron_e2e_log->record(
	array(
		'run_id'     => 'e2e0000000000234',
		'hook'       => $perfcron_e2e_hook,
		'owner'      => 'e2e-plugin',
		'started_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
		'status'     => 'failed',
		'error'      => "Uncaught Exception: e2e boom (thing.php:12)\nStack trace:\n#0 {main}",
		'context'    => 'cron',
	)
);
