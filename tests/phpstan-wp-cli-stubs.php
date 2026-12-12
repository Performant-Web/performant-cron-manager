<?php
/**
 * The parts of WP-CLI the plugin calls, for PHPStan (WP-CLI isn't a Composer dependency here).
 *
 * Signatures follow wp-cli/wp-cli 2.x. Scanned, never loaded.
 *
 * @package Performant\CronManager
 */

// phpcs:ignoreFile -- Stubs, shaped like the WP-CLI classes they stand for.

namespace {
	class WP_CLI {
		/**
		 * @param string                $name     Command name.
		 * @param callable|object|string $callable Command.
		 * @param array<string, mixed>  $args     Options.
		 */
		public static function add_command( $name, $callable, $args = array() ): bool {}

		/** @param string $message Message. */
		public static function warning( $message ): void {}

		/**
		 * @param string   $message Message.
		 * @param bool|int $exit    Exit code.
		 * @return never
		 */
		public static function error( $message, $exit = true ) {}
	}
}

namespace WP_CLI {
	class Formatter {
		/**
		 * @param array<string, mixed> $assoc_args Options.
		 * @param string[]|null        $fields     Default fields.
		 * @param string|false         $prefix     Field prefix.
		 */
		public function __construct( &$assoc_args, $fields = null, $prefix = false ) {}

		/** @param iterable<mixed> $items Items. */
		public function display_items( $items, $ascii_pre_colorized = false ): void {}

		/** @param array<string, mixed>|object $item Item. */
		public function display_item( $item, $ascii_pre_colorized = false ): void {}
	}
}
