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
use Performant\CronManager\ActionSchedulerAdapter;
use Performant\CronManager\CronReader;
use Performant\CronManager\LogScreen;
use Performant\CronManager\OverviewScreen;
use Performant\CronManager\OwnerResolver;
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
		$log           = new RunLog( $wpdb );
		$overview      = new OverviewScreen( new CronReader(), new OwnerResolver(), $log, new ActionSchedulerAdapter( static fn() => false ) );
		$this->screens = new AdminScreens( new LogScreen( $log ), $overview );
	}

	public function tear_down() {
		foreach ( array( AdminScreens::SCRIPT, LogScreen::SCRIPT, AdminScreens::TABLE_SCRIPT ) as $handle ) {
			wp_dequeue_script( $handle );
			wp_deregister_script( $handle );
		}
		unset( $_GET['tab'] );
		wp_dequeue_style( AdminScreens::SCRIPT );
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
		$_GET['tab'] = 'events';
		$this->screens->enqueue( get_plugin_page_hookname( AdminScreens::SLUG, 'tools.php' ) );
		$this->assertTrue( wp_script_is( AdminScreens::SCRIPT, 'enqueued' ) );
		$this->assertTrue( wp_style_is( AdminScreens::SCRIPT, 'enqueued' ) );
		$this->assertContains( 'wp-api-fetch', wp_scripts()->registered[ AdminScreens::TABLE_SCRIPT ]->deps );
	}

	public function test_only_the_open_tabs_script_loads(): void {
		$this->screens->add_menu();
		$suffix = get_plugin_page_hookname( AdminScreens::SLUG, 'tools.php' );

		$this->screens->enqueue( $suffix );
		$this->assertTrue( wp_style_is( AdminScreens::SCRIPT, 'enqueued' ), 'The overview has its style.' );
		$this->assertFalse( wp_script_is( AdminScreens::SCRIPT, 'enqueued' ), 'The overview is server-rendered: no script.' );
		$this->assertFalse( wp_script_is( LogScreen::SCRIPT, 'enqueued' ) );

		$this->tear_down();
		$this->set_up();
		$this->screens->add_menu();
		$_GET['tab'] = 'events';
		$this->screens->enqueue( $suffix );
		$this->assertTrue( wp_script_is( AdminScreens::SCRIPT, 'enqueued' ) );
		$this->assertFalse( wp_script_is( LogScreen::SCRIPT, 'enqueued' ) );
		$this->assertContains( AdminScreens::TABLE_SCRIPT, wp_scripts()->registered[ AdminScreens::SCRIPT ]->deps );

		$this->tear_down();
		$this->set_up();
		$this->screens->add_menu();
		$_GET['tab'] = 'log';
		$this->screens->enqueue( $suffix );
		$this->assertTrue( wp_script_is( LogScreen::SCRIPT, 'enqueued' ) );
		$this->assertFalse( wp_script_is( AdminScreens::SCRIPT, 'enqueued' ) );
		$this->assertContains( AdminScreens::TABLE_SCRIPT, wp_scripts()->registered[ LogScreen::SCRIPT ]->deps );
		$this->assertStringContainsString( 'perfcronLog', implode( '', wp_scripts()->get_data( LogScreen::SCRIPT, 'before' ) ) );
	}

	public function test_tabs_mark_the_open_one_and_unknown_tabs_fall_back_to_the_overview(): void {
		$_GET['tab'] = 'log';
		$this->assertSame( 'log', $this->screens->current_tab() );
		ob_start();
		$this->screens->render();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/<a href="[^"]*tab=log"[^>]*nav-tab-active[^>]*aria-current="page"[^>]*>Log<\/a>/', $html );
		$this->assertStringContainsString( 'id="perfcron-log"', $html );
		$this->assertStringNotContainsString( 'id="perfcron-events"', $html );

		$_GET['tab'] = 'nope';
		$this->assertSame( 'overview', $this->screens->current_tab() );
	}

	public function test_the_overview_is_the_default_tab(): void {
		ob_start();
		$this->screens->render();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/<a href="[^"]*page=performant-cron-manager"[^>]*nav-tab-active[^>]*aria-current="page"[^>]*>Overview<\/a>/', $html );
		$this->assertStringContainsString( 'perfcron-overview', $html );
		$this->assertStringNotContainsString( 'id="perfcron-events"', $html );
		$this->assertMatchesRegularExpression( '/<a href="[^"]*tab=events"[^>]*>Events<\/a>/', $html );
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
		$_GET['tab'] = 'events';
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
}
