<?php
/**
 * Test-only: add, remove or empty the run log for the Log screen's e2e tests (tests/e2e/log.spec.ts).
 * Run with `wp eval-file <this file> add|remove|empty` on the tests site.
 *
 * Rows are dated relative to now: older than the 7-day retention, a cron request would prune them (SPEC §8 F6).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.

use Performant\CronManager\Core\RunLog\RunLog;

global $wpdb;
$perfcron_e2e_log    = new RunLog( $wpdb );
$perfcron_e2e_action = $args[0] ?? '';

if ( 'empty' === $perfcron_e2e_action ) {
	$wpdb->query( "DELETE FROM {$wpdb->prefix}perfcron_log" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
if ( 'remove' === $perfcron_e2e_action || 'add' === $perfcron_e2e_action ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}perfcron_log WHERE hook LIKE %s", 'perfcron\_e2e\_%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
}
if ( 'add' === $perfcron_e2e_action ) {
	$perfcron_e2e_base = array(
		'run_id'      => 'e2elogrun0000001',
		'owner'       => 'performant-cron-manager',
		'duration_ms' => 12,
		'peak_mem_kb' => 2048,
		'error'       => null,
		'context'     => 'cron',
	);
	$perfcron_e2e_log->record(
		array_merge(
			$perfcron_e2e_base,
			array(
				'hook'       => 'perfcron_e2e_fine',
				'started_at' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
				'status'     => 'ok',
			)
		)
	);
	$perfcron_e2e_log->record(
		array_merge(
			$perfcron_e2e_base,
			array(
				'hook'        => 'perfcron_e2e_broken',
				'owner'       => 'e2e-plugin',
				'started_at'  => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
				'duration_ms' => 1500,
				'peak_mem_kb' => 4096,
				'status'      => 'failed',
				'error'       => 'Call to undefined function broken() (broken.php:7)',
			)
		)
	);
}
