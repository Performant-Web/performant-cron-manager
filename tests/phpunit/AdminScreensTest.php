<?php
/**
 * SPEC §8 F2, §9 (AdminScreens): the Events screen under Tools, assets only on our screen.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals.

namespace Performant\CronManager\Tests;

use Performant\CronManager\AdminScreens;
use Performant\CronManager\Core\RunLog\RunLog;
use WP_UnitTestCase;

/**
 * Covers the Tools → Cron Manager screen.
 */
class AdminScreensTest extends WP_UnitTestCase {

	/**
	 * Screens under test.
	 *
	 * @var AdminScreens
	 */
	private AdminScreens $screens;

	public function set_up() {
		parent::set_up();
		// Start each test with an empty Tools menu.
		global $submenu, $_registered_pages;
		$submenu           = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$_registered_pages = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );
		global $wpdb;
		$this->screens = new AdminScreens( new RunLog( $wpdb ) );
	}

	public function tear_down() {
		wp_dequeue_script( AdminScreens::SCRIPT );
		wp_deregister_script( AdminScreens::SCRIPT );
		wp_dequeue_style( AdminScreens::SCRIPT );
		wp_dequeue_script( AdminScreens::LOG_SCRIPT );
		wp_deregister_script( AdminScreens::LOG_SCRIPT );
		unset( $_GET['tab'] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_adds_one_submenu_under_tools_for_manage_options(): void {
		global $submenu;
		$this->screens->add_menu();

		$items = array_values( array_filter( $submenu['tools.php'] ?? array(), static fn( $item ) => AdminScreens::SLUG === $item[2] ) );
		$this->assertCount( 1, $items );
		$this->assertSame( 'Cron Manager', $items[0][0] );
		$this->assertSame( 'manage_options', $items[0][1] );
	}

	public function test_no_menu_for_editors(): void {
		global $submenu;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->screens->add_menu();

		$slugs = array_column( $submenu['tools.php'] ?? array(), 2 );
		$this->assertNotContains( AdminScreens::SLUG, $slugs );
	}

	public function test_assets_load_only_on_our_screen(): void {
		$this->screens->add_menu();

		$this->screens->enqueue( 'plugins.php' );
		$this->assertFalse( wp_script_is( AdminScreens::SCRIPT, 'enqueued' ) );

		// The suffix WordPress gave our page ("tools_page_…" in a real admin request).
		$this->screens->enqueue( get_plugin_page_hookname( AdminScreens::SLUG, 'tools.php' ) );
		$this->assertTrue( wp_script_is( AdminScreens::SCRIPT, 'enqueued' ) );
		$this->assertTrue( wp_style_is( AdminScreens::SCRIPT, 'enqueued' ) );
		$this->assertContains( 'wp-api-fetch', wp_scripts()->registered[ AdminScreens::SCRIPT ]->deps );
	}

	public function test_screen_data_has_labels_and_schedules(): void {
		$data = $this->screens->screen_data();

		$this->assertSame( '/performant-cron/v1/events', $data['path'] );
		$this->assertSame( 'Once Hourly', $data['schedules']['hourly'] );
		$this->assertSame( 'Orphaned', $data['statuses']['orphaned'] );
		$this->assertArrayHasKey( 'loading', $data['text'] );
		$this->assertArrayHasKey( 'error', $data['text'] );
		$this->assertArrayHasKey( 'empty', $data['text'] );
	}

	public function test_render_has_filters_table_and_live_region(): void {
		ob_start();
		$this->screens->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<h1', $html );
		$this->assertMatchesRegularExpression( '/<label[^>]+for="perfcron-owner"/', $html );
		$this->assertMatchesRegularExpression( '/<label[^>]+for="perfcron-status"/', $html );
		$this->assertMatchesRegularExpression( '/<label[^>]+for="perfcron-search"/', $html );
		$this->assertStringContainsString( 'value="orphaned"', $html );
		$this->assertStringContainsString( 'id="perfcron-events"', $html );
		$this->assertStringContainsString( 'aria-live="polite"', $html );
		foreach ( array( 'Hook', 'Owner', 'Recurrence', 'Next run', 'Arguments', 'Status' ) as $column ) {
			$this->assertStringContainsString( '>' . $column . '</th>', $html );
		}
	}

	public function test_tabs_switch_between_events_and_log(): void {
		$this->assertSame( 'events', $this->screens->current_tab() );
		$_GET['tab'] = 'log';
		$this->assertSame( 'log', $this->screens->current_tab() );
		$_GET['tab'] = 'nonsense';
		$this->assertSame( 'events', $this->screens->current_tab(), 'An unknown tab falls back to Events.' );

		$_GET['tab'] = 'log';
		ob_start();
		$this->screens->render();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/<nav[^>]+class="nav-tab-wrapper[^"]*"[^>]+aria-label="/', $html );
		$this->assertMatchesRegularExpression( '/<a[^>]+href="[^"]*tab=log"[^>]+class="nav-tab nav-tab-active"[^>]+aria-current="page"/', $html );
		$this->assertMatchesRegularExpression( '/<a[^>]+href="[^"]*page=performant-cron-manager"[^>]+class="nav-tab"/', $html );
		$this->assertStringNotContainsString( 'id="perfcron-events"', $html );
	}

	public function test_log_tab_has_filters_table_and_live_region(): void {
		global $wpdb;
		$log = new RunLog( $wpdb );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$log->create_table();
		$log->record(
			array(
				'hook'       => 'perfcron_logged_hook',
				'started_at' => gmdate( 'Y-m-d H:i:s' ),
				'status'     => 'ok',
			)
		);
		$_GET['tab'] = 'log';
		ob_start();
		$this->screens->render();
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '/<label[^>]+for="perfcron-log-hook"/', $html );
		$this->assertMatchesRegularExpression( '/<label[^>]+for="perfcron-log-status"/', $html );
		$this->assertStringContainsString( 'value="failed"', $html );
		$this->assertStringContainsString( 'id="perfcron-log"', $html );
		$this->assertStringContainsString( 'id="perfcron-log-state"', $html );
		$this->assertStringContainsString( 'aria-live="polite"', $html );
		foreach ( array( 'Time', 'Hook', 'Owner', 'Duration', 'Peak memory', 'Status', 'Error' ) as $column ) {
			$this->assertStringContainsString( '>' . $column . '</th>', $html );
		}
		$this->assertStringContainsString( '<option value="perfcron_logged_hook">perfcron_logged_hook</option>', $html, 'The hook filter lists logged hooks.' );
		$log->drop_table();
	}

	public function test_log_tab_loads_its_own_script_and_data(): void {
		$_GET['tab'] = 'log';
		$this->screens->add_menu();
		$this->screens->enqueue( get_plugin_page_hookname( AdminScreens::SLUG, 'tools.php' ) );

		$this->assertTrue( wp_script_is( AdminScreens::LOG_SCRIPT, 'enqueued' ) );
		$this->assertFalse( wp_script_is( AdminScreens::SCRIPT, 'enqueued' ) );
		$this->assertTrue( wp_style_is( AdminScreens::SCRIPT, 'enqueued' ), 'One stylesheet for both screens.' );
		$inline = implode( '', (array) wp_scripts()->get_data( AdminScreens::LOG_SCRIPT, 'before' ) );
		$this->assertStringContainsString( 'window.perfcronLog', $inline );
		$this->assertStringContainsString( '"path":"\\/performant-cron\\/v1\\/log"', $inline );
	}

	public function test_render_refuses_without_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		ob_start();
		$this->screens->render();
		$this->assertSame( '', (string) ob_get_clean() );
	}
}
