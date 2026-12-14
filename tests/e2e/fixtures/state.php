<?php
/**
 * Test-only: the site state tests/e2e/org/security.spec.ts compares before and after refused calls.
 * Run with `wp eval-file <this file> hash|hold|release|token|ajax-actions|cleanup`.
 *
 * - hash: prints, as JSON, a hash of the cron array and every `perfcron_` option (name and value,
 *   transients not included), and the log table's row count.
 * - hold / release: take or drop the cron lock, so a real cron run can't change the state mid-spec.
 * - token: prints a signed one-time Run now token for perfcron_e2e_security_probe (no handler).
 * - ajax-actions: prints, as JSON, every wp_ajax_ hook with `perfcron` in its name.
 * - cleanup: removes the probe's log rows and releases the cron lock.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test-only reads of the raw tables.

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\SafeRunner;

global $wpdb, $wp_filter;
$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_probe  = 'perfcron_e2e_security_probe';
$perfcron_e2e_table  = $wpdb->prefix . 'perfcron_log';

if ( 'hold' === $perfcron_e2e_action ) {
	// spawn_cron() and wp-cron.php both skip while this lock is fresh.
	set_transient( 'doing_cron', sprintf( '%.22F', microtime( true ) + 5 * MINUTE_IN_SECONDS ) );
	return;
}
if ( 'release' === $perfcron_e2e_action ) {
	delete_transient( 'doing_cron' );
	return;
}
if ( 'token' === $perfcron_e2e_action ) {
	echo ( new SafeRunner( new RunLog( $wpdb ), new OwnerResolver() ) )->issue_token( $perfcron_e2e_probe, array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WP-CLI output.
	return;
}
if ( 'cleanup' === $perfcron_e2e_action ) {
	$wpdb->delete( $perfcron_e2e_table, array( 'hook' => $perfcron_e2e_probe ) );
	delete_transient( 'doing_cron' );
	return;
}
if ( 'ajax-actions' === $perfcron_e2e_action ) {
	$perfcron_e2e_ajax = array_values(
		array_filter(
			array_keys( (array) $wp_filter ),
			static fn( $hook ): bool => str_starts_with( (string) $hook, 'wp_ajax_' ) && str_contains( (string) $hook, 'perfcron' )
		)
	);
	sort( $perfcron_e2e_ajax );
	echo wp_json_encode( $perfcron_e2e_ajax );
	return;
}

// hash: names and values, read raw so no cache or filter hides a change.
$perfcron_e2e_options = $wpdb->get_results(
	$wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s ORDER BY option_name', $wpdb->options, $wpdb->esc_like( 'perfcron_' ) . '%' ),
	ARRAY_N
);
$perfcron_e2e_cron    = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'cron' ) );
$perfcron_e2e_rows    = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfcron_e2e_table ) ) )
	? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $perfcron_e2e_table ) )
	: -1;

echo wp_json_encode(
	array(
		'hash'     => md5( (string) wp_json_encode( array( $perfcron_e2e_cron, $perfcron_e2e_options, $perfcron_e2e_rows ) ) ),
		'log_rows' => $perfcron_e2e_rows,
	)
);
