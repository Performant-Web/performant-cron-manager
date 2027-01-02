<?php
/**
 * C12 Lifecycle: deactivation and uninstall (SPEC §8 F9, §14; factory STANDARDS.md §1.3 and §1.5).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests\Core;

use Performant\CronManager\Core\Lifecycle\Lifecycle;
use Performant\CronManager\Core\RunLog\LastFailure;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Plugin;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Covers Core\Lifecycle\Lifecycle through Plugin::lifecycle(), the declaration uninstall.php uses.
 */
class LifecycleTest extends WP_UnitTestCase {

	/**
	 * Start each test with the run-log table in place. Table DDL commits implicitly, so tear_down removes it.
	 */
	public function set_up() {
		parent::set_up();
		// A real table, not the test suite's temporary one: SHOW TABLES (RunLog::table_exists())
		// lists temporary tables only on MariaDB 11.2+, so MySQL and older MariaDB missed it (#62).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->create_table();
	}

	/**
	 * Remove anything a test left behind.
	 */
	public function tear_down() {
		global $wpdb;
		_set_cron_array( array() );
		parent::tear_down();
		// After the rollback: DROP TABLE commits, which would keep the test's writes (#62).
		( new RunLog( $wpdb ) )->drop_table();
	}

	/**
	 * Create the run-log table on the current site.
	 */
	private function create_table(): void {
		global $wpdb;
		( new RunLog( $wpdb ) )->create_table();
	}

	/**
	 * Whether the current site's run-log table exists.
	 */
	private function table_exists(): bool {
		global $wpdb;
		return ( new RunLog( $wpdb ) )->table_exists();
	}

	/**
	 * Store everything the plugin creates on the current site, plus another plugin's data.
	 *
	 * @param bool $keep_data The "keep data on uninstall" setting.
	 */
	private function seed_site( bool $keep_data = false ): void {
		update_option( 'perfcron_settings', array( 'keep_data_on_uninstall' => $keep_data ), false );
		update_option( 'perfcron_last_tick', time() );
		update_option( 'perfcron_alert_state', array( 'status' => 'sent' ) );
		update_option( 'perfcron_paused_hooks', array( 'some_hook:abc' => true ), false );
		set_transient( 'perfcron_run_abc', array( 'hook' => 'x' ), HOUR_IN_SECONDS );
		set_site_transient( 'perfcron_check', 1, HOUR_IN_SECONDS );
		set_transient( LastFailure::TRANSIENT, array( 'during' => 'write' ), HOUR_IN_SECONDS );
		wp_schedule_event( time() + 60, 'daily', 'perfcron_prune_log' );
		wp_schedule_event( time() + 60, 'hourly', 'perfcron_check_stopped' );
		wp_schedule_single_event( time() + 90, 'perfcron_later', array( 'a' => 1 ) );

		update_option( 'other_plugin_option', 'keep me' );
		update_option( 'perfcronish', 'not ours' );
		set_transient( 'other_plugin_cache', 'keep me', HOUR_IN_SECONDS );
		wp_schedule_event( time() + 60, 'daily', 'other_plugin_daily' );
	}

	/**
	 * Assert that another plugin's data on the current site is untouched.
	 */
	private function assert_others_untouched(): void {
		$this->assertSame( 'keep me', get_option( 'other_plugin_option' ) );
		$this->assertSame( 'not ours', get_option( 'perfcronish' ) );
		$this->assertSame( 'keep me', get_transient( 'other_plugin_cache' ) );
		$this->assertNotFalse( wp_next_scheduled( 'other_plugin_daily' ) );
	}

	/**
	 * Assert that the transients only a prefix search can find are gone. With a persistent object cache they are not
	 * in the options table, nothing can list the cache's keys, and a run token expires on its own within minutes,
	 * so the assertion is skipped there; the named transient below is still checked.
	 *
	 * @param bool $network Whether to check the site transient instead of the run token.
	 */
	private function assert_unnamed_transients_removed( bool $network = false ): void {
		if ( ! wp_using_ext_object_cache() ) {
			$this->assertFalse( $network ? get_site_transient( 'perfcron_check' ) : get_transient( 'perfcron_run_abc' ) );
		}
		$this->assertFalse( get_transient( LastFailure::TRANSIENT ), 'the named transient goes on every setup' );
	}

	/**
	 * Assert that nothing of ours is left on the current site, apart from what "keep data" keeps.
	 *
	 * @param bool $kept Whether the log and settings should still be there.
	 */
	private function assert_ours_removed( bool $kept = false ): void {
		$this->assertFalse( get_option( 'perfcron_last_tick' ) );
		$this->assertFalse( get_option( 'perfcron_paused_hooks' ) );
		$this->assertFalse( get_option( 'perfcron_alert_state' ) );
		$this->assert_unnamed_transients_removed();
		$this->assertFalse( wp_next_scheduled( 'perfcron_prune_log' ) );
		$this->assertFalse( wp_next_scheduled( 'perfcron_check_stopped' ) );
		$this->assertFalse( wp_next_scheduled( 'perfcron_later', array( 'a' => 1 ) ) );
		$this->assertSame( $kept, $this->table_exists() );
		$this->assertSame( $kept, is_array( get_option( 'perfcron_settings' ) ) );
		$this->assertSame( $kept, is_string( get_option( 'perfcron_db_version' ) ) );
	}

	/**
	 * Deactivate: our events are unscheduled (whatever their args); data and other plugins' events stay.
	 */
	public function test_deactivate_unschedules_only_our_events(): void {
		$this->seed_site();

		Plugin::deactivate();

		$this->assertFalse( wp_next_scheduled( 'perfcron_prune_log' ) );
		$this->assertFalse( wp_next_scheduled( 'perfcron_check_stopped' ) );
		$this->assertFalse( wp_next_scheduled( 'perfcron_later', array( 'a' => 1 ) ) );
		$this->assertNotFalse( get_option( 'perfcron_last_tick' ) );
		$this->assertNotFalse( get_option( 'perfcron_settings' ) );
		$this->assertTrue( $this->table_exists() );
		$this->assertNotFalse( get_transient( 'perfcron_run_abc' ) );
		$this->assert_others_untouched();
	}

	/**
	 * Deactivate leaves a paused event scheduled: pausing never removed it (SPEC §14).
	 */
	public function test_deactivate_keeps_other_plugins_paused_events(): void {
		update_option( 'perfcron_paused_hooks', array( 'their_hook:abc' => true ), false );
		wp_schedule_event( time() + 60, 'hourly', 'their_hook' );

		Plugin::deactivate();

		$this->assertNotFalse( wp_next_scheduled( 'their_hook' ) );
	}

	/**
	 * Uninstall: table, options, transients and events go; nothing else is touched.
	 */
	public function test_uninstall_leaves_nothing_of_ours(): void {
		$this->seed_site();

		Plugin::lifecycle()->uninstall();

		$this->assert_ours_removed();
		$this->assert_unnamed_transients_removed( true );
		$this->assert_others_untouched();
	}

	/**
	 * The uninstall.php file, as WordPress runs it, does the same.
	 */
	public function test_uninstall_file_removes_our_data(): void {
		$this->seed_site();
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'performant-cron-manager/performant-cron-manager.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		}

		require dirname( __DIR__, 3 ) . '/uninstall.php';

		$this->assert_ours_removed();
		$this->assert_others_untouched();
	}

	/**
	 * Uninstall with "keep data": the log and settings stay; the rest goes.
	 */
	public function test_uninstall_with_keep_data_keeps_log_and_settings(): void {
		$this->seed_site( true );

		Plugin::lifecycle()->uninstall();

		$this->assert_ours_removed( true );
		$this->assertTrue( Plugin::settings()->get( 'keep_data_on_uninstall' ) );
		$this->assert_others_untouched();
	}

	/**
	 * Uninstall removes a transient's timeout row even if the value row is already gone.
	 */
	public function test_uninstall_removes_orphaned_transient_timeouts(): void {
		update_option( '_transient_timeout_perfcron_orphan', time() + 60, false );

		Plugin::lifecycle()->uninstall();

		$this->assertFalse( get_option( '_transient_timeout_perfcron_orphan' ) );
	}

	/**
	 * Uninstall twice is harmless (no table, no options: no errors).
	 */
	public function test_uninstall_is_idempotent(): void {
		Plugin::lifecycle()->uninstall();
		Plugin::lifecycle()->uninstall();

		$this->assertFalse( $this->table_exists() );
	}

	/**
	 * Deleting a site on a network drops its run-log table with it (STANDARDS.md §1.5).
	 */
	public function test_site_deletion_drops_our_table(): void {
		global $wpdb;

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter, applied as core does.
		$tables = apply_filters( 'wpmu_drop_tables', array( 'posts' => $wpdb->get_blog_prefix( 7 ) . 'posts' ), 7 );

		$this->assertContains( $wpdb->get_blog_prefix( 7 ) . 'perfcron_log', $tables );
		$this->assertContains( $wpdb->get_blog_prefix( 7 ) . 'posts', $tables );
	}

	/**
	 * Network uninstall cleans every site, each by its own "keep data" setting (lead review of #29).
	 *
	 * @group ms-required
	 */
	public function test_network_uninstall_cleans_every_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		$this->seed_site();
		$sites = self::factory()->blog->create_many( 3 );
		foreach ( $sites as $i => $site_id ) {
			switch_to_blog( $site_id );
			$this->create_table();
			$this->seed_site( 2 === $i );
			restore_current_blog();
		}

		Plugin::lifecycle()->uninstall();

		$this->assert_ours_removed();
		$this->assert_unnamed_transients_removed( true );
		foreach ( $sites as $i => $site_id ) {
			switch_to_blog( $site_id );
			$this->assert_ours_removed( 2 === $i );
			$this->assert_others_untouched();
			( new RunLog( $GLOBALS['wpdb'] ) )->drop_table();
			restore_current_blog();
		}
	}

	/**
	 * A per-site callback that throws leaves the blog the caller was on, and the exception reaches the caller (#153).
	 *
	 * @group ms-required
	 */
	public function test_throwing_site_callback_restores_the_current_blog(): void {
		global $wpdb;
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		self::factory()->blog->create_many( 2 );

		$calls     = 0;
		$lifecycle = new Lifecycle(
			$wpdb,
			'perfcron_',
			array(),
			array(),
			static function () use ( &$calls ): bool {
				++$calls;
				if ( 2 === $calls ) {
					throw new RuntimeException( 'second site failed' );
				}
				return true;
			}
		);

		$before = get_current_blog_id();

		try {
			$lifecycle->uninstall();
			$this->fail( 'The exception did not reach the caller.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'second site failed', $e->getMessage() );
		}

		$this->assertSame( 2, $calls );
		$this->assertSame( $before, get_current_blog_id() );
		$this->assertFalse( ms_is_switched() );
	}

	/**
	 * Network deactivation unschedules our events on every site.
	 *
	 * @group ms-required
	 */
	public function test_network_deactivate_unschedules_on_every_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		$site_id = self::factory()->blog->create();
		switch_to_blog( $site_id );
		wp_schedule_event( time() + 60, 'daily', 'perfcron_prune_log' );
		restore_current_blog();

		Plugin::deactivate( true );

		switch_to_blog( $site_id );
		$this->assertFalse( wp_next_scheduled( 'perfcron_prune_log' ) );
		restore_current_blog();
	}
}
