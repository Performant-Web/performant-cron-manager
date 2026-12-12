<?php
/**
 * PHPUnit bootstrap: loads the WordPress test suite (wp-env tests-cli sets WP_TESTS_DIR) and the plugin.
 *
 * @package Performant\CronManager
 */

$perfcron_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $perfcron_tests_dir ) {
	$perfcron_tests_dir = '/wordpress-phpunit';
}

if ( ! file_exists( $perfcron_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WordPress test suite not found in {$perfcron_tests_dir}. Run the tests inside wp-env (see CLAUDE.md).\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

// The WordPress test suite reads this exact name.
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

require_once $perfcron_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		// Action Scheduler, as wp-env installs it (.wp-env.json); most production sites have it through WooCommerce.
		$perfcron_as = glob( WP_PLUGIN_DIR . '/action-scheduler*/action-scheduler.php' );
		if ( $perfcron_as ) {
			require $perfcron_as[0];
		}
		require dirname( __DIR__, 2 ) . '/performant-cron-manager.php';
	}
);

require $perfcron_tests_dir . '/includes/bootstrap.php';

// WP-CLI isn't loaded under PHPUnit: CliTest uses these stand-ins for the parts the commands call.
if ( ! class_exists( 'WP_CLI' ) ) {
	require_once __DIR__ . '/doubles/ExitException.php';
	require_once __DIR__ . '/doubles/Formatter.php';
	require_once __DIR__ . '/doubles/WP_CLI.php';
}

// get_plugin_data() for the header tests.
require_once ABSPATH . 'wp-admin/includes/plugin.php';
