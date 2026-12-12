<?php
/**
 * Test-only must-use plugin for tests/e2e/run-now.spec.ts: callbacks for the Run now events, and a
 * switch that blocks the site's own loopback requests (SPEC §12, F3 fallback). Copied into the
 * tests site's mu-plugins by tests/e2e/fixtures/run-now.php.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Test-only hooks, named perfcron_e2e_*.

add_action(
	'perfcron_e2e_run',
	static function ( ...$args ): void {
		update_option( 'perfcron_e2e_ran', array( 'args' => $args ), false );
	},
	10,
	2
);

add_action(
	'perfcron_e2e_fatal',
	static function (): void {
		// An Error, as a call to a missing function or method would throw.
		throw new Error( 'perfcron e2e failure' );
	}
);

add_filter(
	'pre_http_request',
	static function ( $response, array $request, string $url ) {
		if ( get_option( 'perfcron_e2e_block_loopback' ) && str_contains( $url, 'admin-ajax.php' ) ) {
			return new WP_Error( 'perfcron_e2e_blocked', 'Loopback blocked by the e2e fixture.' );
		}
		return $response;
	},
	10,
	3
);
