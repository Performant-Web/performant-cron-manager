<?php
/**
 * The parts of WP-CLI that src/Cli.php uses, for PHPStan only (WP-CLI isn't a Composer dependency).
 *
 * @package Performant\CronManager
 */

// phpcs:ignoreFile -- signatures copied from WP-CLI.

namespace {
	class WP_CLI {
		/**
		 * @param string               $name     Command name.
		 * @param callable|object|string $callable Command implementation.
		 * @param array<string, mixed> $args     Options.
		 * @return bool
		 */
		public static function add_command( $name, $callable, $args = array() ) {}

		/**
		 * @param string $message Message.
		 * @return void
		 */
		public static function warning( $message ) {}

		/**
		 * @param int $return_code Exit code.
		 * @return never
		 */
		public static function halt( $return_code ) {}
	}
}

namespace WP_CLI {
	class Formatter {
		/**
		 * @param array<string, mixed> $assoc_args Command options.
		 * @param string[]|null        $fields     Default fields.
		 * @param string|false         $prefix     Field prefix.
		 */
		public function __construct( &$assoc_args, $fields = null, $prefix = false ) {}

		/**
		 * @param iterable<mixed> $items Items.
		 * @return void
		 */
		public function display_items( $items ) {}

		/**
		 * @param mixed $item Item.
		 * @return void
		 */
		public function display_item( $item ) {}
	}
}
