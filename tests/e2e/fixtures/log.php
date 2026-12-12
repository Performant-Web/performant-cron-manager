<?php
/**
 * Test-only: add or remove the Log screen's e2e rows (tests/e2e/log.spec.ts).
 * Run with `wp eval-file <this file> add|remove` on the tests site.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args and $wpdb.

use Performant\CronManager\Core\RunLog\RunLog;

global $wpdb;
$perfcron_e2e_log = new RunLog( $wpdb );
$perfcron_e2e_log->create_table();

// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DELETE FROM {$wpdb->prefix}perfcron_log WHERE hook LIKE 'perfcron\\_e2e\\_%'" );

if ( 'add' === ( $args[0] ?? '' ) ) {
	$perfcron_e2e_now = time();
	$perfcron_e2e_log->record(
		array(
			'run_id'      => 'e2e0000000000001',
			'hook'        => 'perfcron_e2e_fine',
			'owner'       => 'my-plugin',
			'started_at'  => gmdate( 'Y-m-d H:i:s', $perfcron_e2e_now - 60 ),
			'duration_ms' => 250,
			'peak_mem_kb' => 2048,
			'status'      => 'ok',
			'context'     => 'cron',
		)
	);
	$perfcron_e2e_log->record(
		array(
			'run_id'      => 'e2e0000000000001',
			'hook'        => 'perfcron_e2e_broken',
			'owner'       => 'my-plugin',
			'started_at'  => gmdate( 'Y-m-d H:i:s', $perfcron_e2e_now - 30 ),
			'duration_ms' => 1500,
			'peak_mem_kb' => 3072,
			'status'      => 'failed',
			'error'       => 'Uncaught Exception: e2e boom (my-plugin.php:12)',
			'context'     => 'cron',
		)
	);
	// Enough older rows to need a second page (50 per page).
	for ( $perfcron_e2e_i = 0; $perfcron_e2e_i < 52; $perfcron_e2e_i++ ) {
		$perfcron_e2e_log->record(
			array(
				'run_id'      => 'e2e0000000000002',
				'hook'        => sprintf( 'perfcron_e2e_bulk_%02d', $perfcron_e2e_i ),
				'owner'       => 'core',
				'started_at'  => gmdate( 'Y-m-d H:i:s', $perfcron_e2e_now - 3600 - $perfcron_e2e_i ),
				'duration_ms' => 5,
				'peak_mem_kb' => 1024,
				'status'      => 'ok',
				'context'     => 'cron',
			)
		);
	}
}
