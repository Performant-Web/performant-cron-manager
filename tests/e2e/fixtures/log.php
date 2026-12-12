<?php
/**
 * Test-only: set up the Log screen's e2e rows (tests/e2e/log.spec.ts) on the tests site.
 * Run with `wp eval-file <this file> add|empty|remove`. Every action starts from an empty log;
 * add and empty also hold the cron lock, so a real cron run can't add rows while the spec runs.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.

use Performant\CronManager\Core\RunLog\RunLog;

global $wpdb;
$perfcron_e2e_log    = new RunLog( $wpdb );
$perfcron_e2e_action = $args[0] ?? '';

$perfcron_e2e_log->drop_table();
$perfcron_e2e_log->create_table();
delete_transient( 'doing_cron' );
if ( 'remove' === $perfcron_e2e_action ) {
	return;
}

// spawn_cron() and wp-cron.php both skip while this lock is fresh (WP_CRON_LOCK_TIMEOUT after it).
set_transient( 'doing_cron', sprintf( '%.22F', microtime( true ) + 5 * MINUTE_IN_SECONDS ) );
if ( 'add' !== $perfcron_e2e_action ) {
	return;
}

$perfcron_e2e_row = static function ( string $hook, int $ago, string $status, int $ms, ?string $error = null ) use ( $perfcron_e2e_log ): void {
	$perfcron_e2e_log->record(
		array(
			'run_id'      => 'e2e0000000000000',
			'hook'        => $hook,
			'owner'       => 'e2e-plugin',
			'started_at'  => gmdate( 'Y-m-d H:i:s', time() - $ago ),
			'duration_ms' => $ms,
			'peak_mem_kb' => 20480,
			'status'      => $status,
			'error'       => $error,
			'context'     => 'cron',
		)
	);
};
// 62 rows: two pages of 50. The failed run is the newest.
for ( $perfcron_e2e_i = 0; $perfcron_e2e_i < 60; $perfcron_e2e_i++ ) {
	$perfcron_e2e_row( 'perfcron_e2e_log_bulk', 3600 + $perfcron_e2e_i, 'ok', 5 );
}
$perfcron_e2e_row( 'perfcron_e2e_log_ok', 120, 'ok', 250 );
$perfcron_e2e_row( 'perfcron_e2e_log_failed', 60, 'failed', 1500, 'Something broke (thing.php:12)' );
