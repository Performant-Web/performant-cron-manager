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
$wpdb->query( "DELETE FROM {$wpdb->prefix}perfcron_log WHERE hook LIKE 'perfcron\\_e2e\\_%'" ); // phpcs:ignore WordPress.DB

if ( 'add' === ( $args[0] ?? '' ) ) {
	$perfcron_e2e_now = time();
	$perfcron_e2e_log->record(
		array(
			'hook'        => 'perfcron_e2e_log_ok',
			'owner'       => 'my-plugin',
			'started_at'  => gmdate( 'Y-m-d H:i:s', $perfcron_e2e_now - 60 ),
			'duration_ms' => 42,
			'peak_mem_kb' => 2048,
			'status'      => 'ok',
			'context'     => 'cron',
		)
	);
	$perfcron_e2e_log->record(
		array(
			'hook'        => 'perfcron_e2e_log_fail',
			'owner'       => 'other-plugin',
			'started_at'  => gmdate( 'Y-m-d H:i:s', $perfcron_e2e_now - 120 ),
			'duration_ms' => 2500,
			'peak_mem_kb' => 20480,
			'status'      => 'failed',
			'error'       => 'Uncaught Exception: Boom in /var/www/x.php:3',
			'context'     => 'cron',
		)
	);
	// 60 rows of one hook: two pages at 50 per page.
	for ( $perfcron_e2e_i = 0; $perfcron_e2e_i < 60; $perfcron_e2e_i++ ) {
		$perfcron_e2e_log->record(
			array(
				'hook'        => 'perfcron_e2e_page_hook',
				'owner'       => 'my-plugin',
				'started_at'  => gmdate( 'Y-m-d H:i:s', $perfcron_e2e_now - 600 - $perfcron_e2e_i ),
				'duration_ms' => 5,
				'peak_mem_kb' => 1024,
				'status'      => 'ok',
				'context'     => 'cron',
			)
		);
	}
}
