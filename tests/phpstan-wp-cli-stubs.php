<?php
/**
 * WP-CLI signatures for PHPStan (WP-CLI isn't a Composer dependency, AGENTS.md). Only what src/Cli.php and Plugin.php call.
 *
 * @package Performant\CronManager
 */

namespace {
	class WP_CLI {
		/**
		 * Register a command. Its public, non-static methods are its subcommands.
		 *
		 * @param string $name     Command name.
		 * @param object $callable Command object.
		 */
		public static function add_command( string $name, object $callable ): void {}

		/**
		 * Print a value as JSON or YAML.
		 *
		 * @param mixed                $value      Value.
		 * @param array<string, mixed> $assoc_args Flags, such as format.
		 */
		public static function print_value( $value, array $assoc_args = array() ): void {}

		/**
		 * Exit with a code.
		 *
		 * @param int $return_code Exit code.
		 */
		public static function halt( int $return_code ): void {}

		/**
		 * Print an error and exit 1.
		 *
		 * @param string $message Message.
		 */
		public static function error( string $message ): void {}

		/**
		 * Print a warning to stderr.
		 *
		 * @param string $message Message.
		 */
		public static function warning( string $message ): void {}
	}
}

namespace WP_CLI\Utils {
	/**
	 * Print rows in a WP-CLI format.
	 *
	 * @param string                           $format Format.
	 * @param array<int, array<string, mixed>> $items  Rows.
	 * @param array<int, string>               $fields Columns.
	 */
	function format_items( string $format, array $items, array $fields ): void {}
}
