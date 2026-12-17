<?php
/**
 * Test-only handlers for tests/e2e/run-now.spec.ts, loaded on every request (also the loopback)
 * through run-now-loader.php in mu-plugins.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Test-only names, prefixed perfcron_e2e.

// A closure, not __return_null: the owner is whoever defines the callback, and that would be core.
add_action( 'perfcron_e2e_run_ok', static function (): void {} );
add_action(
	'perfcron_e2e_run_throws',
	static function (): void {
		throw new RuntimeException( 'perfcron e2e boom' );
	}
);
// #315: one of 101 events on this hook, more than one REST page of them.
add_action( 'perfcron_e2e_run_many', static function (): void {} );
// #235: an overdue single event whose run takes it off the schedule, as a real cron run of a single
// event does. Real cron leaves it alone (below), so it is still listed when the spec clicks Run now.
add_action(
	'perfcron_e2e_run_once',
	static function (): void {
		wp_clear_scheduled_hook( 'perfcron_e2e_run_once' );
	}
);
add_filter(
	'pre_get_ready_cron_jobs',
	static function ( $ready ) {
		if ( null !== $ready ) {
			return $ready;
		}
		$ready = array();
		foreach ( _get_cron_array() as $time => $hooks ) {
			if ( $time > microtime( true ) ) {
				break;
			}
			unset( $hooks['perfcron_e2e_run_once'] );
			if ( $hooks ) {
				$ready[ $time ] = $hooks;
			}
		}
		return $ready;
	}
);
// Handled only outside admin-ajax, as core's update hooks are (#270): the loopback finds no callback.
if ( ! wp_doing_ajax() ) {
	add_action( 'perfcron_e2e_run_not_in_ajax', static function (): void {} );
}

add_filter(
	'pre_http_request',
	static function ( $response, array $args, string $url ) {
		// The F3 fallback test: the site can't call itself.
		if ( get_option( 'perfcron_e2e_block_loopback' ) && str_contains( $url, 'admin-ajax.php' ) ) {
			return new WP_Error( 'http_request_failed', 'Blocked by the run-now e2e fixture.' );
		}
		// Running wp_version_check must not call WordPress.org from the tests site.
		if ( str_contains( $url, 'api.wordpress.org' ) ) {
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
		return $response;
	},
	10,
	3
);
