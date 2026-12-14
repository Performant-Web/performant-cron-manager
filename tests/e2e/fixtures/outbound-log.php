<?php
/**
 * Must-use plugin for tests/e2e/org/no-outbound.spec.ts (test-only), copied into the tests site's
 * wp-content/mu-plugins by tests/e2e/fixtures/outbound.php. Records every outgoing HTTP request
 * (pre_http_request) with the file that made it, and lets it through.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only log file on the tests site.

add_filter(
	'pre_http_request',
	static function ( $response, $args, $url ) {
		$plugin = WP_PLUGIN_DIR . '/performant-cron-manager/';
		$skip   = array( __FILE__, ABSPATH . WPINC . '/http.php', ABSPATH . WPINC . '/class-wp-http.php', ABSPATH . WPINC . '/class-wp-hook.php', ABSPATH . WPINC . '/plugin.php' );
		$origin = '';
		$ours   = '';
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Finding who made the request is the point.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			$file = $frame['file'] ?? '';
			if ( '' === $file || in_array( $file, $skip, true ) ) {
				continue;
			}
			$where  = str_replace( ABSPATH, '', $file ) . ':' . ( $frame['line'] ?? 0 );
			$origin = '' === $origin ? $where : $origin;
			if ( str_starts_with( $file, $plugin ) ) {
				$ours = $where;
				break;
			}
		}
		$entry = array(
			'host'    => (string) wp_parse_url( $url, PHP_URL_HOST ),
			'path'    => (string) wp_parse_url( $url, PHP_URL_PATH ),
			'origin'  => '' !== $ours ? $ours : $origin,
			'ours'    => '' !== $ours,
			'request' => defined( 'WP_CLI' ) && WP_CLI ? 'wp-cli' : sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ),
		);
		file_put_contents( WP_CONTENT_DIR . '/perfcron-e2e-outbound.jsonl', wp_json_encode( $entry ) . "\n", FILE_APPEND | LOCK_EX );
		return $response;
	},
	PHP_INT_MAX,
	3
);
