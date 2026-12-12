<?php
/**
 * Test-only: add or remove the Log screen's e2e rows (tests/e2e/log.spec.ts).
 * Run with `wp eval-file <this file> add|remove` on the tests site.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.

global $wpdb;
$perfcron_e2e_table = $wpdb->prefix . 'perfcron_log';
$wpdb->query( "DELETE FROM {$perfcron_e2e_table} WHERE hook LIKE 'perfcron\\_e2e\\_%'" ); // phpcs:ignore WordPress.DB

if ( 'add' === ( $args[0] ?? '' ) ) {
	$perfcron_e2e_rows = array(
		array( 'perfcron_e2e_fine', 'Plugin: E2E', 'ok', null, 12, 2048 ),
		array( 'perfcron_e2e_broken', 'Plugin: E2E', 'failed', 'RuntimeException: e2e boom (x.php:1)', 1500, 3072 ),
	);
	foreach ( $perfcron_e2e_rows as $perfcron_e2e_i => $perfcron_e2e_row ) {
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$perfcron_e2e_table,
			array(
				'run_id'      => 'e2e000000000000' . $perfcron_e2e_i,
				'hook'        => $perfcron_e2e_row[0],
				'owner'       => $perfcron_e2e_row[1],
				'started_at'  => gmdate( 'Y-m-d H:i:s', time() - 60 * ( $perfcron_e2e_i + 1 ) ),
				'status'      => $perfcron_e2e_row[2],
				'error'       => $perfcron_e2e_row[3],
				'duration_ms' => $perfcron_e2e_row[4],
				'peak_mem_kb' => $perfcron_e2e_row[5],
				'context'     => 'cron',
			)
		);
	}
}
