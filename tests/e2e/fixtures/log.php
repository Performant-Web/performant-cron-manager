<?php
/**
 * Test-only: add or remove the Log screen's e2e runs (tests/e2e/log.spec.ts).
 * Run with `wp eval-file <this file> add|remove` on the tests site.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test fixture: removes only its own rows.

use Performant\CronManager\Core\RunLog\RunLog;

global $wpdb;
$perfcron_e2e_log = new RunLog( $wpdb );
$perfcron_e2e_log->create_table();
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}perfcron_log WHERE hook LIKE %s", 'perfcron\_e2e\_log\_%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

if ( 'add' === ( $args[0] ?? '' ) ) {
	$perfcron_e2e_log->record(
		array(
			'run_id'      => 'e2e0000000000001',
			'hook'        => 'perfcron_e2e_log_ok',
			'owner'       => 'core',
			'started_at'  => gmdate( 'Y-m-d H:i:s', time() - 120 ),
			'duration_ms' => 42,
			'peak_mem_kb' => 20480,
			'status'      => 'ok',
			'context'     => 'cron',
		)
	);
	$perfcron_e2e_log->record(
		array(
			'run_id'      => 'e2e0000000000001',
			'hook'        => 'perfcron_e2e_log_failed',
			'owner'       => 'my-plugin',
			'started_at'  => gmdate( 'Y-m-d H:i:s', time() - 60 ),
			'duration_ms' => 2500,
			'peak_mem_kb' => 30720,
			'status'      => 'failed',
			'error'       => 'Boom (my-plugin.php:12)',
			'context'     => 'cron',
		)
	);
}
