<?php
/**
 * Must-use plugin for tests/e2e/org/frontend-zero.spec.ts (test-only; factory QUALITY §5.1), copied
 * into the site's wp-content/mu-plugins by tests/e2e/fixtures/perf.php.
 *
 * Turns on SAVEQUERIES and, at the very end of each request the spec makes (it sends an
 * X-Perfcron-Perf header naming the run), appends one JSON line to
 * wp-content/uploads/perfcron-perf/log.jsonl: the URL, query count, query time, peak memory, total
 * time, and the names of our options (`perfcron_`) the request wrote. A request without the header
 * is logged only when it wrote one of our options, so the outage case sees every write. Requests to
 * other hosts are refused at once (see below).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only log file on the tests site.
// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- Test-only: the spec's own header and request URI, logged as data.

if ( ! defined( 'SAVEQUERIES' ) ) {
	define( 'SAVEQUERIES', true );
}

$GLOBALS['perfcron_perf_writes'] = array();

// The tests site has no way out: core's update and browser checks would wait for their timeout
// (2 s) on some admin pages, both ways, and drown the time budget in noise. Refuse them at once.
// No-outbound.spec, not this one, checks what we send off the site.
add_filter(
	'pre_http_request',
	static function ( $response, $args, $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( in_array( $host, array( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ) ), true ) ) {
			return $response;
		}
		return new WP_Error( 'perfcron_perf_offline', 'Refused by the perf harness: the tests site has no way out.' );
	},
	10,
	3
);

$perfcron_perf_record = static function ( $option ) {
	if ( is_string( $option ) && str_starts_with( $option, 'perfcron_' ) ) {
		$GLOBALS['perfcron_perf_writes'][] = $option;
	}
};
add_action( 'added_option', $perfcron_perf_record );
add_action( 'updated_option', $perfcron_perf_record );

add_action(
	'shutdown',
	static function () {
		global $wpdb;
		// Measured first, so writing the log below is not counted.
		$time    = ( microtime( true ) - (float) $_SERVER['REQUEST_TIME_FLOAT'] ) * 1000;
		$queries = (int) $wpdb->num_queries;
		$label   = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_PERFCRON_PERF'] ?? '' ) );
		$url     = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
		$memory  = memory_get_peak_usage();
		$sql     = array();
		$qtime   = 0.0;
		foreach ( (array) $wpdb->queries as $query ) {
			$qtime += (float) ( $query[1] ?? 0 );
			// The start of each query, so the spec can show which ones differ when the counts do.
			$sql[] = substr( (string) preg_replace( '/\s+/', ' ', (string) ( $query[0] ?? '' ) ), 0, 120 );
		}
		// Written last, after every `shutdown` callback (F8 sends there, after the response, and
		// records the result), so the writes those make are logged too. PHP runs a shutdown function
		// registered during shutdown after the ones already registered, WordPress's included.
		register_shutdown_function(
			static function () use ( $label, $url, $queries, $qtime, $memory, $time, $sql ) {
				$writes = $GLOBALS['perfcron_perf_writes'];
				if ( '' === $label && array() === $writes ) {
					return;
				}
				$entry   = array(
					'label'      => $label,
					'url'        => $url,
					'queries'    => $queries,
					'query_time' => round( $qtime * 1000, 3 ),
					'memory'     => $memory,
					'time'       => round( $time, 3 ),
					'writes'     => $writes,
					'sql'        => $sql,
				);
				$uploads = wp_upload_dir( null, false );
				$folder  = trailingslashit( $uploads['basedir'] ) . 'perfcron-perf';
				wp_mkdir_p( $folder );
				file_put_contents( $folder . '/log.jsonl', wp_json_encode( $entry ) . "\n", FILE_APPEND | LOCK_EX );
			}
		);
	},
	PHP_INT_MAX
);
