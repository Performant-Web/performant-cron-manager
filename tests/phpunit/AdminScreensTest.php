<?php
/**
 * SPEC §8 F2, §9 (AdminScreens): the Events screen under Tools, assets only on our screen.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals.

namespace Performant\CronManager\Tests;

use Performant\CronManager\AdminScreens;
use Performant\CronManager\LogScreen;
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
		$this->screens = new AdminScreens();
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

	public function test_render_refuses_without_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		ob_start();
		$this->screens->render();
		$this->assertSame( '', (string) ob_get_clean() );
	}

	public function test_tabs_link_events_and_log_and_mark_the_current_one(): void {
		ob_start();
		$this->screens->render();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/<a[^>]+nav-tab-active[^>]+aria-current="page"[^>]*>Events<\/a>/', $html );
		$this->assertMatchesRegularExpression( '/<a[^>]+href="[^"]*tab=log"[^>]*>Log<\/a>/', $html );

		$_GET['tab'] = 'log';
		ob_start();
		$this->screens->render();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/<a[^>]+nav-tab-active[^>]+aria-current="page"[^>]*>Log<\/a>/', $html );
	}

	public function test_an_unknown_tab_falls_back_to_events(): void {
		$_GET['tab'] = 'nonsense';
		ob_start();
		$this->screens->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="perfcron-events"', $html );
		$this->assertStringNotContainsString( 'id="perfcron-log"', $html );
	}

	public function test_render_log_has_filters_table_pager_and_live_region(): void {
		$_GET['tab'] = 'log';
		ob_start();
		$this->screens->render();
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '/<label[^>]+for="perfcron-log-hook"/', $html );
		$this->assertMatchesRegularExpression( '/<label[^>]+for="perfcron-log-status"/', $html );
		$this->assertStringContainsString( 'value="failed"', $html );
		$this->assertStringContainsString( 'id="perfcron-log"', $html );
		$this->assertStringNotContainsString( 'id="perfcron-events"', $html );
		$this->assertStringContainsString( 'aria-live="polite"', $html );
		$this->assertStringContainsString( 'id="perfcron-pager"', $html );
		foreach ( array( 'Time', 'Hook', 'Owner', 'Duration', 'Peak memory', 'Status', 'Error' ) as $column ) {
			$this->assertStringContainsString( '>' . $column . '</th>', $html );
		}
	}

	public function test_the_log_tab_loads_the_log_script_only(): void {
		$_GET['tab'] = 'log';
		$this->screens->add_menu();
		$this->screens->enqueue( get_plugin_page_hookname( AdminScreens::SLUG, 'tools.php' ) );

		$this->assertTrue( wp_script_is( AdminScreens::LOG_SCRIPT, 'enqueued' ) );
		$this->assertFalse( wp_script_is( AdminScreens::SCRIPT, 'enqueued' ) );
		$this->assertTrue( wp_style_is( AdminScreens::SCRIPT, 'enqueued' ) );
		$this->assertContains( 'wp-api-fetch', wp_scripts()->registered[ AdminScreens::LOG_SCRIPT ]->deps );
	}

	public function test_log_screen_data_has_route_page_size_and_text(): void {
		$data = ( new LogScreen() )->data();

		$this->assertSame( '/performant-cron/v1/log', $data['path'] );
		$this->assertSame( 50, $data['perPage'] );
		$this->assertSame( 'Failed', $data['statuses']['failed'] );
		foreach ( array( 'loading', 'error', 'retry', 'empty', 'noMatch', 'unavailable' ) as $key ) {
			$this->assertArrayHasKey( $key, $data['text'] );
		}
	}
}
