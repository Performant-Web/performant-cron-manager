<?php
/**
 * Test-only: set up tests/e2e/org/no-outbound.spec.ts on the tests site.
 * Run with `wp eval-file <this file> install|read|probe|leftovers|remove`.
 *
 * - install: copy the request recorder (outbound-log.php) into mu-plugins, with an empty log.
 * - read: print the recorded requests as JSON, each marked `local` when its host is the site's own.
 * - probe: the self-check, a request to https://example.org/ from this file (answered here, so
 *   nothing really leaves the tests site), which the spec must catch.
 * - leftovers: print the files of ours in mu-plugins as JSON.
 * - remove: delete the recorder and its log.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file copy on the tests site.

$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_mu     = WPMU_PLUGIN_DIR . '/perfcron-e2e-outbound.php';
$perfcron_e2e_log    = WP_CONTENT_DIR . '/perfcron-e2e-outbound.jsonl';

if ( 'install' === $perfcron_e2e_action ) {
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	copy( __DIR__ . '/outbound-log.php', $perfcron_e2e_mu );
	file_put_contents( $perfcron_e2e_log, '' );
	return;
}

if ( 'read' === $perfcron_e2e_action ) {
	$perfcron_e2e_site = array( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ) );
	$perfcron_e2e_seen = array();
	$perfcron_e2e_rows = file_exists( $perfcron_e2e_log ) ? file( $perfcron_e2e_log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : array();
	foreach ( $perfcron_e2e_rows as $perfcron_e2e_row ) {
		$perfcron_e2e_entry          = json_decode( $perfcron_e2e_row, true );
		$perfcron_e2e_entry['local'] = in_array( $perfcron_e2e_entry['host'], $perfcron_e2e_site, true );
		$perfcron_e2e_seen[]         = $perfcron_e2e_entry;
	}
	echo wp_json_encode( $perfcron_e2e_seen );
	return;
}

if ( 'probe' === $perfcron_e2e_action ) {
	add_filter(
		'pre_http_request',
		static function () {
			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}
	);
	// WP-CLI evaluates this file, and eval()'d code has no file in a backtrace: require it, so the
	// request comes from a file under our plugin folder, as one from our code would.
	$args = array( 'probe-request' );
	require __FILE__;
	return;
}

if ( 'probe-request' === $perfcron_e2e_action ) {
	wp_remote_get( 'https://example.org/' );
	return;
}

if ( 'leftovers' === $perfcron_e2e_action ) {
	$perfcron_e2e_files = glob( WPMU_PLUGIN_DIR . '/perfcron-*' );
	echo wp_json_encode( array_map( 'basename', false === $perfcron_e2e_files ? array() : $perfcron_e2e_files ) );
	return;
}

if ( 'remove' === $perfcron_e2e_action ) {
	wp_delete_file( $perfcron_e2e_mu );
	wp_delete_file( $perfcron_e2e_log );
}
