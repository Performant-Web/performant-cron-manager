<?php
/**
 * Just the parts of WP-CLI that src/Cli.php calls, so PHPStan can check it. WP-CLI is not a dependency.
 *
 * @package Performant\CronManager
 */

// phpcs:ignoreFile

namespace WP_CLI {
	class Formatter {
		/**
		 * @param array<string, mixed>    $assoc_args Flags.
		 * @param array<int, string>|null $fields     Default fields.
		 */
		public function __construct( &$assoc_args, $fields = null ) {}

		/**
		 * @param array<string, mixed> $item Item.
		 */
		public function display_item( $item ): void {}

		/**
		 * @param iterable<mixed> $items Items.
		 */
		public function display_items( $items ): void {}
	}
}

namespace {
	class WP_CLI {
		public static function add_command( string $name, $callable, array $args = array() ): bool {}
		public static function line( string $message = '' ): void {}
		public static function warning( string $message ): void {}
		/** @return never */
		public static function error( string $message, $exit = true ) {}
		/** @return never */
		public static function halt( int $return_code ) {}
	}
}
