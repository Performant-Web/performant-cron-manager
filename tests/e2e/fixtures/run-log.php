<?php
/**
 * Test-only: add or remove the Log screen's e2e runs (tests/e2e/log.spec.ts).
 * Run with `wp eval-file <this file> add|remove` on the tests site.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.

global $wpdb;
$perfcron_e2e_table = $wpdb->prefix . 'perfcron_log';
$wpdb->query( $wpdb->prepare( "DELETE FROM {$perfcron_e2e_table} WHERE hook LIKE %s", $wpdb->esc_like( 'perfcron_e2e_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

if ( 'add' === ( $args[0] ?? '' ) ) {
	$perfcron_e2e_log  = new Performant\CronManager\Core\RunLog\RunLog( $wpdb );
	$perfcron_e2e_runs = array(
		// Oldest first here; the screen shows newest first, so the failure is the newest run.
		array(
			'hook'        => 'perfcron_e2e_nightly',
			'owner'       => 'plugin-x',
			'status'      => 'ok',
			'error'       => null,
			'duration_ms' => 12,
			'peak_mem_kb' => 0,
		),
		array(
			'hook'        => 'perfcron_e2e_nightly',
			'owner'       => 'plugin-x',
			'status'      => 'ok',
			'error'       => null,
			'duration_ms' => 60,
			'peak_mem_kb' => 0,
		),
		array(
			'hook'        => 'perfcron_e2e_sync',
			'owner'       => 'plugin-y',
			'status'      => 'failed',
			'error'       => 'Call to undefined function sync() in plugin-y/sync.php:14',
			'duration_ms' => 340,
			'peak_mem_kb' => 2048,
		),
	);
	foreach ( $perfcron_e2e_runs as $i => $perfcron_e2e_run ) {
		$perfcron_e2e_log->record(
			array_merge(
				$perfcron_e2e_run,
				array(
					'run_id'     => sprintf( 'e2e%013d', $i ),
					'started_at' => gmdate( 'Y-m-d H:i:s', time() - ( 3 - $i ) * 60 ),
					'context'    => 'cron',
				)
			)
		);
	}
}
