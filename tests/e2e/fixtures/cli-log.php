<?php
/**
 * Test-only: set up tests/e2e/cli-log.spec.ts on the tests site.
 * Run with `wp eval-file <this file> add|drop|remove`. `add` stores three runs of the spec's hooks,
 * one failed with a two-line error; `drop` drops the run log table; `remove` creates the table
 * again if it is gone (forgetting the write failure that left behind) and deletes the spec's rows.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test-only cleanup of our own table.

use Performant\CronManager\Core\RunLog\RunLog;

global $wpdb;

$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_log    = new RunLog( $wpdb );

if ( 'drop' === $perfcron_e2e_action ) {
	$perfcron_e2e_log->drop_table();
	return;
}
if ( ! $perfcron_e2e_log->table_exists() ) {
	$perfcron_e2e_log->create_table();
	// A cron request spawned while the table was gone stored a write failure, and with no newer row
	// the Overview stays amber for every spec after this one: put the site back as it was.
	delete_transient( RunLog::FAILURE_TRANSIENT );
}
$wpdb->query( "DELETE FROM {$perfcron_e2e_log->table()} WHERE hook LIKE 'perfcron\\_e2e\\_log\\_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
if ( 'add' === $perfcron_e2e_action ) {
	foreach ( array( array( 'perfcron_e2e_log_a', 'ok', 30, null ), array( 'perfcron_e2e_log_b', 'failed', 20, "Boom\n#0 trace" ), array( 'perfcron_e2e_log_a', 'ok', 10, null ) ) as $perfcron_e2e_run ) {
		$perfcron_e2e_log->record(
			array(
				'run_id'     => 'e2e0000000000000',
				'hook'       => $perfcron_e2e_run[0],
				'owner'      => 'core',
				'started_at' => gmdate( 'Y-m-d H:i:s', time() - $perfcron_e2e_run[2] ),
				'status'     => $perfcron_e2e_run[1],
				'error'      => $perfcron_e2e_run[3],
				'context'    => 'cron',
			)
		);
	}
}
