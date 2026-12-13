<?php
/**
 * PSR-4 autoloader for Performant\CronManager\ → src/.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Maps Performant\CronManager\Foo\Bar to src/Foo/Bar.php. No Composer autoloader at runtime:
 * the plugin ships without vendor/ until it needs a runtime dependency (bundled with Strauss, CORE.md).
 */
final class Autoloader {

	private const PREFIX = __NAMESPACE__ . '\\';

	/**
	 * Register the autoloader.
	 *
	 * @param string $base_dir Absolute path to src/.
	 */
	public static function register( string $base_dir ): void {
		spl_autoload_register(
			static function ( string $class_name ) use ( $base_dir ): void {
				if ( ! str_starts_with( $class_name, self::PREFIX ) ) {
					return;
				}
				$relative = substr( $class_name, strlen( self::PREFIX ) );
				// The name becomes a path: anything but class-name characters (`.`, `/`) could leave src/.
				if ( ! preg_match( '/^[A-Za-z0-9_\\\\]+$/', $relative ) ) {
					return;
				}
				$file = $base_dir . '/' . str_replace( '\\', '/', $relative ) . '.php';
				if ( is_readable( $file ) ) {
					require $file;
				}
			}
		);
	}
}
