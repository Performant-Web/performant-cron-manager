<?php
/**
 * Test-only: set up the Log screen's rows (tests/e2e/log.spec.ts) on the tests site.
 * Run with `wp eval-file <this file> add|empty|drop|remove`. Every action starts from an empty log;
 * add, empty and drop also hold the cron lock, so a real cron run can't add rows (or the table)
 * while the spec runs. remove leaves an empty table and releases the lock.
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

// spawn_cron() and wp-cron.php both skip while this lock is fresh.
set_transient( 'doing_cron', sprintf( '%.22F', microtime( true ) + 5 * MINUTE_IN_SECONDS ) );
if ( 'drop' === $perfcron_e2e_action ) {
	$perfcron_e2e_log->drop_table();
	// drop_table() forgets the schema version, and then our screen's load would set the table up again (SiteSetup::maybe_run).
	// A table that vanished on a site that was set up keeps its version: that is the case Repair is for.
	update_option( 'perfcron_db_version', PERFCRON_DB_VERSION, false );
	return;
}
if ( 'add' !== $perfcron_e2e_action ) {
	return;
}

$perfcron_e2e_row = static function ( string $hook, int $ago, array $fields = array() ) use ( $perfcron_e2e_log ): void {
	$perfcron_e2e_log->record(
		array_merge(
			array(
				'run_id'      => 'e2e0000000000000',
				'hook'        => $hook,
				'owner'       => 'e2e-plugin',
				'started_at'  => gmdate( 'Y-m-d H:i:s', time() - $ago ),
				'duration_ms' => 5,
				'peak_mem_kb' => 20480,
				'status'      => 'ok',
				'context'     => 'cron',
			),
			$fields
		)
	);
};
// 63 rows: two pages of 50. Newest first: the failed run, the run-now row (no owner), then the ok run.
for ( $perfcron_e2e_i = 0; $perfcron_e2e_i < 60; $perfcron_e2e_i++ ) {
	$perfcron_e2e_row( 'perfcron_e2e_log_bulk_hook_for_wrap_test', 3600 + $perfcron_e2e_i );
}
$perfcron_e2e_row(
	'perfcron_e2e_log_ok',
	120,
	array(
		'duration_ms' => 250,
		'http_count'  => 3,
		'http_failed' => 1,
		'mail_count'  => 2,
		'mail_failed' => 0,
		'query_count' => 41,
	)
);
$perfcron_e2e_row(
	'perfcron_e2e_log_run_now',
	90,
	array(
		'owner'   => '',
		'context' => 'run_now_loopback',
	)
);
$perfcron_e2e_row(
	'perfcron_e2e_log_failed',
	60,
	array(
		'duration_ms' => 1500,
		'status'      => 'failed',
		'error'       => "Something broke (thing.php:12)\n#0 /var/www/html/wp-content/plugins/thing/thing.php(12): run_the_thing_with_a_long_name(array(1, 2, 3))\n#1 {main}",
	)
);
