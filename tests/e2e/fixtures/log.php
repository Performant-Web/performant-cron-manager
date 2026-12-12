<?php
/**
 * Test-only: add or remove the Log screen's e2e rows (tests/e2e/log.spec.ts).
 * Run with `wp eval-file <this file> add|remove` on the tests site.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.

use Performant\CronManager\Core\RunLog\RunLog;

global $wpdb;
$perfcron_e2e_log = new RunLog( $wpdb );
if ( ! $perfcron_e2e_log->table_exists() ) {
	$perfcron_e2e_log->create_table();
}
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}perfcron_log WHERE hook LIKE %s", $wpdb->esc_like( 'perfcron_e2e_log_' ) . '%' ) );

if ( 'add' === ( $args[0] ?? '' ) ) {
	$perfcron_e2e_now = time();
	$perfcron_e2e_log->record(
		array(
			'run_id'      => 'e2e0000000000001',
			'hook'        => 'perfcron_e2e_log_ok',
			'owner'       => 'core',
			'started_at'  => gmdate( 'Y-m-d H:i:s', $perfcron_e2e_now - 600 ),
			'duration_ms' => 12,
			'peak_mem_kb' => 40960,
			'status'      => 'ok',
			'context'     => 'cron',
		)
	);
	$perfcron_e2e_log->record(
		array(
			'run_id'      => 'e2e0000000000001',
			'hook'        => 'perfcron_e2e_log_failed',
			'owner'       => 'my-plugin',
			'started_at'  => gmdate( 'Y-m-d H:i:s', $perfcron_e2e_now - 300 ),
			'duration_ms' => 1500,
			'peak_mem_kb' => 2048,
			'status'      => 'failed',
			'error'       => 'Boom (e2e.php:7)',
			'context'     => 'cron',
		)
	);
}
