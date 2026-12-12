<?php
/**
 * Test-only: add or remove the Log screen's e2e runs (tests/e2e/log.spec.ts).
 * Run with `wp eval-file <this file> add|remove` on the tests site.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.

global $wpdb;
$perfcron_e2e_log = new \Performant\CronManager\Core\RunLog\RunLog( $wpdb );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}perfcron_log WHERE hook LIKE %s", 'perfcron\\_e2e\\_log\\_%' ) );

if ( 'add' === ( $args[0] ?? '' ) ) {
	$perfcron_e2e_log->record(
		array(
			'run_id'      => 'e2elogok00000001',
			'hook'        => 'perfcron_e2e_log_ok',
			'owner'       => 'e2e-plugin',
			'started_at'  => gmdate( 'Y-m-d H:i:s', time() - 120 ),
			'duration_ms' => 250,
			'peak_mem_kb' => 1024,
			'status'      => 'ok',
			'error'       => null,
			'context'     => 'cron',
		)
	);
	$perfcron_e2e_log->record(
		array(
			'run_id'      => 'e2elogbroken0002',
			'hook'        => 'perfcron_e2e_log_broken',
			'owner'       => 'e2e-plugin',
			'started_at'  => gmdate( 'Y-m-d H:i:s', time() - 60 ),
			'duration_ms' => 1800,
			'peak_mem_kb' => 4096,
			'status'      => 'failed',
			'error'       => 'Boom (broken.php:3)',
			'context'     => 'cron',
		)
	);
}
