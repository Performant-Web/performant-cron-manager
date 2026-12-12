<?php
/**
 * The parts of WP-CLI we call, for PHPStan only (WP-CLI isn't loaded under PHPUnit; no new dependency for stubs).
 *
 * @package Performant\CronManager
 */

// phpcs:disable

namespace {
	class WP_CLI {
		/** @param callable|object|string $callable */
		public static function add_command( string $name, $callable, array $args = array() ): bool {
			return true;
		}
		/** @param array<string, mixed> $assoc_args */
		public static function print_value( mixed $value, array $assoc_args = array() ): void {}
		public static function line( string $message = '' ): void {}
		public static function warning( string $message ): void {}
		/** @return never */
		public static function error( string $message ): void {
			exit( 1 );
		}
		/** @return never */
		public static function halt( int $code ): void {
			exit( $code );
		}
	}
}

namespace WP_CLI\Utils {
	/**
	 * @param array<int, array<string, mixed>> $items
	 * @param string[]                         $fields
	 */
	function format_items( string $format, array $items, array $fields ): void {}
}
