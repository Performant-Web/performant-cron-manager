<?php
/**
 * Must-use plugin for tests/e2e/screenshots.spec.ts (test-only, #160). Copied into the tests site's
 * wp-content/mu-plugins by tests/e2e/fixtures/screenshots.php. It loads the stand-in plugins, keeps
 * cron and Action Scheduler's queue still while the screenshots are taken, answers the site's call to
 * its own wp-cron.php without a request (SPEC §6.6), and keeps other plugins' notices off screen.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Test-only names, prefixed perfcron_e2e.

$perfcron_e2e_mode = (string) get_option( 'perfcron_e2e_screenshots', '' );
if ( '' === $perfcron_e2e_mode ) {
	return;
}

foreach ( array( 'shop-inventory-sync', 'nightly-backups', 'sitemap-builder', 'newsletter-digest' ) as $perfcron_e2e_slug ) {
	$perfcron_e2e_file = WP_PLUGIN_DIR . "/{$perfcron_e2e_slug}/{$perfcron_e2e_slug}.php";
	if ( is_readable( $perfcron_e2e_file ) ) {
		include_once $perfcron_e2e_file;
	}
}

remove_action( 'wp_loaded', '_wp_cron' );
if ( wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
	exit;
}
add_filter( 'action_scheduler_queue_runner_concurrent_batches', '__return_zero' );

add_filter(
	'pre_http_request',
	static function ( $response, array $args, string $url ) use ( $perfcron_e2e_mode ) {
		if ( ! str_contains( $url, 'wp-cron.php' ) ) {
			return $response;
		}
		if ( 'loopback-blocked' === $perfcron_e2e_mode ) {
			return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to example.com port 443: Connection refused' );
		}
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
	},
	10,
	3
);

// The Diagnosis fix names example.com's wp-cron.php, not the dev site's address. Every call to it is
// answered above, so nothing is sent there.
add_filter(
	'site_url',
	static function ( string $url, string $path ): string {
		$path = ltrim( $path, '/' );
		return str_starts_with( $path, 'wp-cron.php' ) ? 'https://example.com/' . $path : $url;
	},
	10,
	2
);

// The admin bar shows a neutral user name, whatever the test account is called, and no developer
// tool's item (the dev stack runs Query Monitor).
add_action(
	'admin_bar_menu',
	static function (): void {
		wp_get_current_user()->display_name = 'admin';
	},
	0
);
add_action(
	'admin_bar_menu',
	static function ( WP_Admin_Bar $bar ): void {
		$bar->remove_node( 'query-monitor' );
	},
	PHP_INT_MAX
);

// Other plugins' notices stay off the screenshots; Cron Manager's own output is not a notice.
add_action(
	'in_admin_header',
	static function (): void {
		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );
	},
	PHP_INT_MAX
);
