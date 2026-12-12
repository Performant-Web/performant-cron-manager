<?php
/**
 * WP-CLI signatures for PHPStan only (SPEC §9 #14). WP-CLI isn't a dependency: its classes exist
 * only when `wp` runs the plugin. Loaded by PHPStan's bootstrapFiles (phpstan.neon.dist); never at runtime.
 *
 * @package Performant\CronManager
 */

namespace {
	// The guard keeps this from clashing with a real WP-CLI if one is ever loaded into the analyser.
	if ( ! class_exists( 'WP_CLI' ) ) {
		/**
		 * Only the parts of WP-CLI that the plugin calls.
		 */
		class WP_CLI {
			/**
			 * Register a command or subcommand.
			 *
			 * @param array<int|string, mixed> $args
			 */
			public static function add_command( string $name, callable $callable, array $args = array() ): void {}

			/**
			 * Prints to STDERR and exits 1.
			 *
			 * @phpstan-return never
			 */
			public static function error( string $message ): void {
				throw new RuntimeException( $message );
			}

			/**
			 * Prints to STDERR; does not exit.
			 */
			public static function warning( string $message ): void {}

			/**
			 * Exits with the given code.
			 *
			 * @phpstan-return never
			 */
			public static function halt( int $return_code ): void {
				throw new RuntimeException( (string) $return_code );
			}
		}
	}
}

namespace WP_CLI\Utils {
	if ( ! function_exists( 'WP_CLI\Utils\format_items' ) ) {
		/**
		 * Prints items in the requested format.
		 *
		 * @param array<int, array<string, mixed>> $items
		 * @param string[]                         $fields
		 */
		function format_items( string $format, array $items, array $fields ): void {}
	}
}
