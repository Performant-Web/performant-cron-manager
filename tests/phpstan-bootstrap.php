<?php
/**
 * Constants PHPStan can't see (defined by WordPress at runtime).
 *
 * @package Performant\CronManager
 */

// WP-CLI is not a dependency: a minimal stand-in for the calls src/Cli.php makes.
namespace {
	define( 'WP_UNINSTALL_PLUGIN', 'performant-cron-manager/performant-cron-manager.php' );

	// phpcs:disable
	if ( ! class_exists( 'WP_CLI' ) ) {
		class WP_CLI {
			public static function add_command( string $name, $callable ): void {}
			public static function line( string $message = '' ): void {}
			public static function warning( string $message ): void {}
			/** @return never */
			public static function error( string $message ): void { exit( 1 ); }
			/** @return never */
			public static function halt( int $code ): void { exit( $code ); }
			public static function print_value( $value, array $args = array() ): void {}
		}
	}
}

namespace WP_CLI\Utils {
	/**
	 * @param array<int, array<string, mixed>> $items
	 * @param array<int, string>               $fields
	 */
	function format_items( string $format, array $items, array $fields ): void {}
}
