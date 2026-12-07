<?php
/**
 * Smoke test: the plugin bootstraps inside WordPress.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Plugin;
use WP_UnitTestCase;

/**
 * Covers the bootstrap file.
 */
class PluginLoadsTest extends WP_UnitTestCase {

	public function test_constants_are_defined() {
		$this->assertTrue( defined( 'PERFCRON_VERSION' ) );
		$this->assertTrue( defined( 'PERFCRON_FILE' ) );
		$this->assertTrue( defined( 'PERFCRON_DIR' ) );
		$this->assertFileExists( PERFCRON_FILE );
	}

	public function test_version_constant_matches_the_header() {
		$data = get_plugin_data( PERFCRON_FILE, false, false );
		$this->assertSame( $data['Version'], PERFCRON_VERSION );
	}

	public function test_classes_autoload() {
		$this->assertTrue( class_exists( Plugin::class ) );
	}

	public function test_boot_runs_once() {
		$this->assertSame( 1, did_action( 'perfcron_loaded' ) );
	}
}
