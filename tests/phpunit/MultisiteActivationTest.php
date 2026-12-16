<?php
/**
 * Network activation sets up every site: run log table, schema version, both events (#173, SPEC §11, §14).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\Plugin;
use Performant\CronManager\StoppedAlert;
use Performant\CronManager\TickRecorder;
use WP_UnitTestCase;

/**
 * Real tables (not the test suite's temporary ones), so SHOW TABLES sees them.
 */
class MultisiteActivationTest extends WP_UnitTestCase {

	/**
	 * Sites whose table this test may have created.
	 *
	 * @var int[]
	 */
	private array $sites = array();

	/**
	 * Whether the main site had its table before the test, to leave it as found.
	 *
	 * @var bool
	 */
	private bool $had_table = false;

	/**
	 * Real tables, and a clean start on the main site.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->had_table = ( new RunLog( $GLOBALS['wpdb'] ) )->table_exists();
		$this->reset_site();
	}

	/**
	 * Drop every table we made and forget the network activation.
	 */
	public function tear_down() {
		remove_filter( 'wp_is_large_network', '__return_true' );
		remove_filter( 'wp_doing_cron', '__return_true' );
		foreach ( $this->sites as $site_id ) {
			if ( get_site( $site_id ) ) {
				switch_to_blog( $site_id );
				$this->reset_site();
				restore_current_blog();
			}
		}
		$this->reset_site();
		parent::tear_down();
		if ( $this->had_table ) {
			( new RunLog( $GLOBALS['wpdb'] ) )->create_table();
		}
	}

	/**
	 * Network activation with three sites: each has its table, version and both events; the current blog is restored.
	 *
	 * @group ms-required
	 */
	public function test_network_activation_sets_up_every_site(): void {
		$this->require_multisite();
		$this->sites = self::factory()->blog->create_many( 3 );
		$before      = get_current_blog_id();

		Plugin::activate( true );

		$this->assertSame( $before, get_current_blog_id() );
		$this->assertFalse( ms_is_switched() );
		foreach ( array_merge( array( $before ), $this->sites ) as $site_id ) {
			switch_to_blog( $site_id );
			$this->assert_set_up( "site {$site_id}" );
			restore_current_blog();
		}
	}

	/**
	 * A large network: activation sets up nothing per site; the first cron request on a site does,
	 * and its run is recorded.
	 *
	 * @group ms-required
	 */
	public function test_large_network_sets_up_a_site_on_its_first_cron_request(): void {
		$this->require_multisite();
		$this->sites = self::factory()->blog->create_many( 3 );
		add_filter( 'wp_is_large_network', '__return_true' );

		Plugin::activate( true );

		foreach ( $this->sites as $site_id ) {
			switch_to_blog( $site_id );
			$this->assertFalse( ( new RunLog( $GLOBALS['wpdb'] ) )->table_exists(), "site {$site_id} got a table" );
			$this->assertFalse( wp_next_scheduled( RunLog::PRUNE_HOOK ) );
			restore_current_blog();
		}

		switch_to_blog( $this->sites[2] );
		global $wpdb;
		$log = new RunLog( $wpdb );
		add_filter( 'wp_doing_cron', '__return_true' );
		$recorder = new TickRecorder( $log, new OwnerResolver(), null, Plugin::site_setup() );
		$recorder->hook();
		$recorder->watch( array( 'perfcron_ms_test_hook' ) );
		do_action( 'perfcron_ms_test_hook' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- ours.
		$recorder->write( null );

		$this->assert_set_up( 'site 3 after its cron request' );
		$this->assertSame( array( 'perfcron_ms_test_hook' ), $log->hooks() );
		restore_current_blog();
	}

	/**
	 * A site created after a network activation is set up; deleting it drops its table.
	 *
	 * @group ms-required
	 */
	public function test_new_site_is_set_up_and_its_table_dropped_with_it(): void {
		global $wpdb;
		$this->require_multisite();
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( PERFCRON_FILE ) => time() ) );

		$site_id     = self::factory()->blog->create();
		$this->sites = array( $site_id );
		delete_site_option( 'active_sitewide_plugins' );

		switch_to_blog( $site_id );
		$this->assert_set_up( 'the new site' );
		$table = ( new RunLog( $wpdb ) )->table();
		restore_current_blog();

		wp_delete_site( $site_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) );
	}

	/**
	 * Not network-active: a new site gets nothing from us.
	 *
	 * @group ms-required
	 */
	public function test_new_site_is_left_alone_when_not_network_active(): void {
		$this->require_multisite();
		$this->sites = array( self::factory()->blog->create() );

		switch_to_blog( $this->sites[0] );
		$this->assertFalse( ( new RunLog( $GLOBALS['wpdb'] ) )->table_exists() );
		restore_current_blog();
	}

	/**
	 * Single-site activation: this site only, as before.
	 */
	public function test_single_site_activation_sets_up_this_site(): void {
		Plugin::activate( false );

		$this->assert_set_up( 'this site' );
	}

	/**
	 * Our screen's load sets up a site that missed activation.
	 */
	public function test_loading_our_screen_sets_up_the_site(): void {
		do_action( 'load-tools_page_performant-cron-manager' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- core's load- action for our screen.

		$this->assert_set_up( 'after our screen loaded' );
	}

	/**
	 * Another admin screen on a site without the table runs no query of ours on the table or its version (SPEC §10).
	 */
	public function test_other_admin_screen_runs_no_query_of_ours(): void {
		global $wpdb;
		$queries = array();
		$watch   = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $watch );
		do_action( 'load-index.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- core's.
		do_action( 'load-edit.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- core's.
		remove_filter( 'query', $watch );

		$ours = array_filter( $queries, static fn( $sql ) => str_contains( (string) $sql, 'perfcron_' ) );
		$this->assertSame( array(), array_values( $ours ) );
		$this->assertFalse( ( new RunLog( $wpdb ) )->table_exists() );
	}

	/**
	 * The current site has its table, version and both events.
	 *
	 * @param string $where For the failure message.
	 */
	private function assert_set_up( string $where ): void {
		$this->assertTrue( ( new RunLog( $GLOBALS['wpdb'] ) )->table_exists(), "No table on {$where}." );
		$this->assertSame( PERFCRON_DB_VERSION, get_option( 'perfcron_db_version' ), "No version on {$where}." );
		$this->assertNotFalse( wp_next_scheduled( RunLog::PRUNE_HOOK ), "No prune event on {$where}." );
		$this->assertNotFalse( wp_next_scheduled( StoppedAlert::CHECK_HOOK ), "No stopped check on {$where}." );
	}

	/**
	 * Drop the current site's table, its version and our two events.
	 */
	private function reset_site(): void {
		( new RunLog( $GLOBALS['wpdb'] ) )->drop_table();
		wp_clear_scheduled_hook( RunLog::PRUNE_HOOK );
		wp_clear_scheduled_hook( StoppedAlert::CHECK_HOOK );
	}

	/**
	 * Skip outside the multisite pass.
	 */
	private function require_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
	}
}
