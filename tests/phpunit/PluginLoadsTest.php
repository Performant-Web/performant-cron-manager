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

	/**
	 * Activating the plugin creates and verifies the run log table (SPEC §12 P7).
	 */
	public function test_activation_creates_the_run_log_table() {
		global $wpdb;
		$log = new \Performant\CronManager\Core\RunLog\RunLog( $wpdb );
		// A real table, as in RunLogTest: SHOW TABLES misses the suite's temporary tables before MariaDB 11.2.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$log->drop_table();

		do_action( 'activate_' . plugin_basename( PERFCRON_FILE ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own activation hook.

		$this->assertTrue( $log->table_exists() );
		$this->assertNotFalse( wp_next_scheduled( 'perfcron_prune_log' ), 'activation schedules the daily prune' );
		wp_clear_scheduled_hook( 'perfcron_prune_log' );
		$log->drop_table();
	}

	/**
	 * A site that missed activation (network activation, an update) gets the prune event on the next admin load.
	 */
	public function test_admin_load_schedules_a_missing_prune_event() {
		global $wp_filter;
		wp_clear_scheduled_hook( 'perfcron_prune_log' );
		// Only our callback: the rest of admin_init (update checks) would call WordPress.org.
		$ours = array();
		foreach ( $wp_filter['admin_init']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof \Performant\CronManager\Core\RunLog\RunLog ) {
					$ours[] = $callback['function'];
				}
			}
		}
		$this->assertCount( 1, $ours, 'the plugin hooks the prune check to admin_init' );
		call_user_func( $ours[0] );
		$this->assertNotFalse( wp_next_scheduled( 'perfcron_prune_log' ) );
		wp_clear_scheduled_hook( 'perfcron_prune_log' );
	}
}
