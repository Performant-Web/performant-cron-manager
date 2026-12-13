<?php
/**
 * Must-use handler for tests/e2e/pause.spec.ts (test-only), copied into the tests site's
 * wp-content/mu-plugins by tests/e2e/fixtures/pause.php. Counts each run by its first arg.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Test-only names, prefixed perfcron_e2e.

add_action(
	'perfcron_e2e_pause',
	static function ( string $which ): void {
		$runs           = (array) get_option( 'perfcron_e2e_pause_runs', array() );
		$runs[ $which ] = (int) ( $runs[ $which ] ?? 0 ) + 1;
		update_option( 'perfcron_e2e_pause_runs', $runs, false );
	}
);
add_action( 'perfcron_e2e_once_pause', static function (): void {} );
