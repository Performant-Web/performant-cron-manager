<?php
/**
 * Test-only: the leftover scan after uninstall (factory QUALITY §3.1) for tests/e2e/org/lifecycle.spec.ts.
 * Run with `wp eval-file <this file> scan|add-leftover|remove-leftover|state`.
 *
 * - scan: prints, as JSON, everything matching `perfcron` that is still on the site: option names
 *   (transients included), user and post meta keys, network meta keys on multisite, scheduled cron
 *   hooks, our log table, and the uploads folder.
 * - add-leftover / remove-leftover: the scan's self-check, a deliberate `perfcron_e2e_leftover` option.
 * - state: prints our scheduled cron hooks, whether the log table exists and our option names, to check
 *   deactivation and the keep-data uninstall.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test-only scan of the raw tables.

global $wpdb;
$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_like   = '%' . $wpdb->esc_like( 'perfcron' ) . '%';

if ( 'add-leftover' === $perfcron_e2e_action ) {
	update_option( 'perfcron_e2e_leftover', 1, false );
	return;
}
if ( 'remove-leftover' === $perfcron_e2e_action ) {
	delete_option( 'perfcron_e2e_leftover' );
	return;
}

$perfcron_e2e_hooks = array();
foreach ( (array) _get_cron_array() as $perfcron_e2e_events ) {
	foreach ( array_keys( (array) $perfcron_e2e_events ) as $perfcron_e2e_hook ) {
		if ( str_contains( (string) $perfcron_e2e_hook, 'perfcron' ) ) {
			$perfcron_e2e_hooks[ $perfcron_e2e_hook ] = true;
		}
	}
}
$perfcron_e2e_hooks = array_keys( $perfcron_e2e_hooks );
sort( $perfcron_e2e_hooks );

$perfcron_e2e_options = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s ORDER BY option_name', $wpdb->options, $perfcron_e2e_like ) );
$perfcron_e2e_tables  = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfcron_log' ) ) );

if ( 'state' === $perfcron_e2e_action ) {
	echo wp_json_encode(
		array(
			'hooks'   => $perfcron_e2e_hooks,
			'table'   => array() !== $perfcron_e2e_tables,
			'options' => $perfcron_e2e_options,
		)
	);
	return;
}

$perfcron_e2e_uploads = wp_upload_dir( null, false );
$perfcron_e2e_folder  = trailingslashit( $perfcron_e2e_uploads['basedir'] ) . 'performant-cron-manager';

echo wp_json_encode(
	array(
		'options'  => $perfcron_e2e_options,
		'usermeta' => $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s', $wpdb->usermeta, $perfcron_e2e_like ) ),
		'postmeta' => $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s', $wpdb->postmeta, $perfcron_e2e_like ) ),
		'sitemeta' => is_multisite() ? $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s', $wpdb->sitemeta, $perfcron_e2e_like ) ) : array(),
		'cron'     => $perfcron_e2e_hooks,
		'tables'   => $perfcron_e2e_tables,
		'uploads'  => file_exists( $perfcron_e2e_folder ),
	)
);
