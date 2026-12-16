<?php
/**
 * Must-use plugin for tests/e2e/cli-cron.spec.ts (test-only). Copied into the tests site's
 * wp-content/mu-plugins by tests/e2e/fixtures/cli-cron.php: the site runs cron only from
 * `wp cron event run`, as on a host with a server cron, and the spec's two hooks do a little work;
 * a third throws an exception and a fourth an \Error, as a plugin's sync might.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
if ( ! defined( 'DISABLE_WP_CRON' ) ) {
	define( 'DISABLE_WP_CRON', true );
}

// Something else calling wp-cron.php (a real server cron, another spec) would run the spec's events
// and record a tick of its own: while the spec runs, only WP-CLI runs cron.
if ( wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
	exit;
}

add_action( 'perfcron_e2e_cli_one', static fn() => usleep( 1000 ) );
add_action( 'perfcron_e2e_cli_two', static fn() => usleep( 1000 ) );
add_action(
	'perfcron_e2e_cli_throws',
	static function () {
		throw new RuntimeException( 'perfcron e2e sync failed' );
	}
);
add_action(
	'perfcron_e2e_cli_fatal',
	static function () {
		throw new Error( 'perfcron e2e fatal' );
	}
);
