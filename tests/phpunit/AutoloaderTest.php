<?php
/**
 * The autoloader loads only files named by class-name characters (#153).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Autoloader;
use WP_UnitTestCase;

/**
 * Covers Autoloader.
 */
class AutoloaderTest extends WP_UnitTestCase {

	/**
	 * A directory with a `src/` inside, and a file next to it that must never be loaded.
	 *
	 * @var string
	 */
	private string $root = '';

	/**
	 * The autoloader this test registered, to unregister it afterwards.
	 *
	 * @var callable|null
	 */
	private $loader = null;

	/**
	 * Build <root>/src/ and <root>/Outside.php, and register an autoloader for <root>/src.
	 */
	public function set_up() {
		parent::set_up();
		$this->root = get_temp_dir() . 'perfcron-autoloader-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->root . '/src' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test fixture in the temp dir.
		file_put_contents( $this->root . '/Outside.php', "<?php\n\$GLOBALS['perfcron_outside_loaded'] = true;\n" );
		unset( $GLOBALS['perfcron_outside_loaded'] );

		Autoloader::register( $this->root . '/src' );
		$loaders      = spl_autoload_functions();
		$this->loader = end( $loaders );
	}

	/**
	 * Unregister the test's autoloader and remove its files.
	 */
	public function tear_down() {
		if ( $this->loader ) {
			spl_autoload_unregister( $this->loader );
		}
		wp_delete_file( $this->root . '/Outside.php' );
		rmdir( $this->root . '/src' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		rmdir( $this->root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		unset( $GLOBALS['perfcron_outside_loaded'] );
		parent::tear_down();
	}

	/**
	 * A prefixed name with `..` and `/` requires no file outside src/, and raises nothing.
	 * The loader is called directly: PHP's class_exists() already refuses such names before any
	 * autoloader runs, but spl_autoload_call() and other callers pass any string through.
	 */
	public function test_path_traversal_in_class_name_loads_nothing(): void {
		$this->assertFileExists( $this->root . '/src/../Outside.php' );

		call_user_func( $this->loader, 'Performant\\CronManager\\../Outside' );
		call_user_func( $this->loader, 'Performant\\CronManager\\..\\Outside' );

		$this->assertArrayNotHasKey( 'perfcron_outside_loaded', $GLOBALS );
	}

	/**
	 * Ordinary class names still load.
	 */
	public function test_plugin_classes_still_load(): void {
		$this->assertTrue( class_exists( 'Performant\\CronManager\\Core\\Lifecycle\\Lifecycle' ) );
	}
}
