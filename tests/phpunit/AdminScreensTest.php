<?php
/**
 * SPEC §8 F2, §9 (AdminScreens): the Events screen under Tools, assets only on our screen.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals.

namespace Performant\CronManager\Tests;

use Performant\CronManager\ActionSchedulerAdapter;
use Performant\CronManager\ActionSchedulerScreen;
use Performant\CronManager\AddEventForm;
use Performant\CronManager\AdminScreens;
use Performant\CronManager\CopyDiagnosticsSection;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\CustomSchedules;
use Performant\CronManager\DiagnosisScreen;
use Performant\CronManager\LogScreen;
use Performant\CronManager\WeekScreen;
use Performant\CronManager\WeekView;
use Performant\CronManager\MissedScreen;
use Performant\CronManager\OverviewScreen;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\Plugin;
use Performant\CronManager\SchedulesScreen;
use Performant\CronManager\SettingsScreen;
use Performant\CronManager\StoppedAlert;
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
		$this->screens = $this->screens( true );
	}

	/**
	 * Screens with Action Scheduler present or not.
	 *
	 * @param bool $action_scheduler Whether the adapter reports Action Scheduler as loaded.
	 */
	private function screens( bool $action_scheduler ): AdminScreens {
		global $wpdb;
		$log = new RunLog( $wpdb );
		return new AdminScreens(
			new LogScreen( $log ),
			new ActionSchedulerScreen( new ActionSchedulerAdapter( static fn(): bool => $action_scheduler ) ),
			new OverviewScreen( new CronReader(), new OwnerResolver(), $log, new ActionSchedulerAdapter( static fn(): bool => false ) ),
			new SettingsScreen( Plugin::settings(), new StoppedAlert( $log ) ),
			new DiagnosisScreen( new CopyDiagnosticsSection( Plugin::diagnostics() ) ),
			new MissedScreen(),
			new SchedulesScreen( new CustomSchedules() )
		);
	}

	public function tear_down() {
		foreach ( array( AdminScreens::SCRIPT, WeekScreen::SCRIPT, LogScreen::SCRIPT, ActionSchedulerScreen::SCRIPT, DiagnosisScreen::SCRIPT, CopyDiagnosticsSection::SCRIPT, MissedScreen::SCRIPT, SchedulesScreen::SCRIPT, AddEventForm::SCRIPT, AdminScreens::TABLE_SCRIPT ) as $handle ) {
			wp_dequeue_script( $handle );
			wp_deregister_script( $handle );
		}
		unset( $_GET['tab'] );
		wp_dequeue_style( AdminScreens::SCRIPT );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * SPEC §10: an admin load of another screen reads no transient of ours; the run-log failure is
	 * read on the Overview only.
	 */
	public function test_other_admin_screens_do_not_read_the_run_log_failure(): void {
		$reads = 0;
		$count = static function ( $value ) use ( &$reads ) {
			++$reads;
			return $value;
		};
		add_filter( 'pre_transient_' . RunLog::FAILURE_TRANSIENT, $count );
		$this->screens->hook();
		do_action( 'admin_menu' );
		do_action( 'admin_enqueue_scripts', 'index.php' );
		do_action( 'admin_notices' );
		$this->assertSame( 0, $reads, 'not on the Dashboard' );

		ob_start();
		$this->screens->render(); // The Overview is the default tab.
		ob_end_clean();
		remove_filter( 'pre_transient_' . RunLog::FAILURE_TRANSIENT, $count );
		remove_action( 'admin_menu', array( $this->screens, 'add_menu' ) );
		remove_action( 'admin_enqueue_scripts', array( $this->screens, 'enqueue' ) );
		$this->assertSame( 1, $reads, 'once on the Overview' );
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

	/**
	 * #315: settings.js formats "Last test email" with wp.date, in the site's timezone.
	 */
	public function test_the_settings_script_loads_wp_date(): void {
		$this->screens->add_menu();
		$_GET['tab'] = 'settings';
		$this->screens->enqueue( get_plugin_page_hookname( AdminScreens::SLUG, 'tools.php' ) );
		$this->assertContains( 'wp-date', wp_scripts()->registered[ SettingsScreen::SCRIPT ]->deps );
	}

	public function test_week_tab_sits_between_events_and_log_and_loads_only_its_script(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		$this->screens->render();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/>Overview<.*>Events<.*>Week<.*>Log</s', $html );
		$this->assertStringNotContainsString( 'perfcron-week-section', $html, 'Other tabs print no Week markup.' );

		$this->screens->add_menu();
		$_GET['tab'] = 'week';
		$this->screens->enqueue( get_plugin_page_hookname( AdminScreens::SLUG, 'tools.php' ) );
		$this->assertTrue( wp_script_is( WeekScreen::SCRIPT, 'enqueued' ) );
		$this->assertFalse( wp_script_is( AdminScreens::SCRIPT, 'enqueued' ) );
		$this->assertFalse( wp_script_is( LogScreen::SCRIPT, 'enqueued' ) );
	}

	/**
	 * SPEC §10 "+0 queries on any other screen" (#433): the Week tab adds no markup, no script and no
	 * Week query to the Overview, Events or Log. The Week query is the run-log grouping that
	 * WeekView::failures() makes; its SQL carries the alias day_index, which no other screen's SQL has.
	 *
	 * @dataProvider other_tabs
	 *
	 * @param string $tab The tab under test.
	 */
	public function test_other_tabs_load_no_week_script_and_run_no_week_query( string $tab ): void {
		$_GET['tab'] = $tab;
		$this->screens->add_menu();
		$sql    = array();
		$record = $this->record_queries( $sql );

		ob_start();
		$this->screens->render();
		$html = (string) ob_get_clean();
		$this->screens->enqueue( get_plugin_page_hookname( AdminScreens::SLUG, 'tools.php' ) );
		remove_filter( 'query', $record );

		$this->assertStringNotContainsString( 'perfcron-week', $html, "$tab prints no Week markup." );
		$this->assertFalse( wp_script_is( WeekScreen::SCRIPT, 'enqueued' ), "$tab does not load week.js." );
		$this->assertSame( array(), array_values( array_filter( $sql, static fn( string $statement ): bool => str_contains( $statement, 'day_index' ) ) ), "$tab runs no Week query." );
	}

	/**
	 * Control for the test above: the probe does see the Week query, so "no Week query" is not vacuous.
	 */
	public function test_the_query_probe_sees_the_week_query(): void {
		global $wpdb;
		$sql    = array();
		$record = $this->record_queries( $sql );
		( new WeekView( new CronReader(), new OwnerResolver(), new RunLog( $wpdb ) ) )->failures( time() );
		remove_filter( 'query', $record );

		$this->assertNotEmpty( array_filter( $sql, static fn( string $statement ): bool => str_contains( $statement, 'day_index' ) ) );
	}

	/**
	 * The tabs that must not change: each has its own data (SPEC §10).
	 *
	 * @return array<string, array{string}>
	 */
	public function other_tabs(): array {
		return array(
			'overview' => array( 'overview' ),
			'events'   => array( 'events' ),
			'log'      => array( 'log' ),
		);
	}

	/**
	 * Append every SQL statement to $sql until the returned filter is removed.
	 *
	 * @param array<int, string> $sql Receives the statements.
	 * @return callable The filter to pass to remove_filter( 'query', ... ).
	 */
	private function record_queries( array &$sql ): callable {
		$record = static function ( $statement ) use ( &$sql ) {
			$sql[] = (string) $statement;
			return $statement;
		};
		add_filter( 'query', $record );
		return $record;
	}

	public function test_only_the_open_tabs_script_loads(): void {
		$this->screens->add_menu();
		$suffix = get_plugin_page_hookname( AdminScreens::SLUG, 'tools.php' );

		$this->screens->enqueue( $suffix );
		$this->assertTrue( wp_style_is( AdminScreens::SCRIPT, 'enqueued' ), 'The overview has its style.' );
		$this->assertFalse( wp_script_is( AdminScreens::SCRIPT, 'enqueued' ), 'The overview is server-rendered: only the missed-posts script.' );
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

	/**
	 * SPEC §8 F10 (#339): the Add event script loads on the Events tab only, with the schedules
	 * (Once first, then by interval, custom ones included) and the site's timezone.
	 */
	public function test_add_event_script_loads_on_the_events_tab_only_with_schedules_and_timezone(): void {
		$custom = static fn( array $schedules ): array => $schedules + array(
			'perfcron_test_ninety' => array(
				'interval' => 90,
				'display'  => 'Every 90 seconds',
			),
		);
		add_filter( 'cron_schedules', $custom ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- 90 s, test only.
		update_option( 'timezone_string', 'Europe/Berlin' );
		$this->screens->add_menu();
		$suffix = get_plugin_page_hookname( AdminScreens::SLUG, 'tools.php' );

		foreach ( array( 'overview', 'log', 'diagnosis', 'settings' ) as $tab ) {
			$_GET['tab'] = $tab;
			$this->screens->enqueue( $suffix );
			$this->assertFalse( wp_script_is( AddEventForm::SCRIPT, 'enqueued' ), "Not on the $tab tab." );
		}

		$_GET['tab'] = 'events';
		$this->screens->enqueue( $suffix );
		$this->assertTrue( wp_script_is( AddEventForm::SCRIPT, 'enqueued' ) );
		$this->assertContains( 'wp-api-fetch', wp_scripts()->registered[ AddEventForm::SCRIPT ]->deps );
		$this->assertContains( 'wp-a11y', wp_scripts()->registered[ AddEventForm::SCRIPT ]->deps );
		$inline = implode( '', wp_scripts()->get_data( AddEventForm::SCRIPT, 'before' ) );
		$this->assertStringStartsWith( 'window.perfcronAddEvent = ', $inline );
		$data = json_decode( substr( rtrim( $inline, ';' ), strlen( 'window.perfcronAddEvent = ' ) ), true );

		$this->assertSame( '/performant-cron/v1/events/add', $data['path'] );
		$this->assertSame( 'Europe/Berlin', $data['timezone'] );
		$this->assertSame(
			array(
				'name'  => '',
				'label' => 'Once',
			),
			$data['schedules'][0]
		);
		$all       = wp_get_schedules();
		$names     = array_slice( array_column( $data['schedules'], 'name' ), 1 );
		$intervals = array_map( static fn( string $name ): int => (int) $all[ $name ]['interval'], $names );
		$sorted    = $intervals;
		sort( $sorted );
		$this->assertSame( $sorted, $intervals, 'Ordered by interval.' );
		$this->assertEqualsCanonicalizing( array_keys( $all ), $names, 'Every schedule, custom ones included.' );
		$labels = array_column( $data['schedules'], 'label', 'name' );
		$this->assertSame( 'Every 90 seconds', $labels['perfcron_test_ninety'] );
		$this->assertSame( $all['hourly']['display'], $labels['hourly'] );
		$this->assertSame( AdminScreens::diagnostics_url(), $data['diagnosticsUrl'] );
		$this->assertSame( 'Site time (Europe/Berlin). Leave empty to run at the next cron run.', $data['text']['firstRunHelp'] ?? '' );
		remove_filter( 'cron_schedules', $custom );
	}

	/**
	 * SPEC §8 F10 (#339): the Events tab prints the Add event button and its closed form, hidden
	 * until the script shows the button: the list itself needs JavaScript.
	 */
	public function test_events_tab_prints_the_add_event_button_and_its_closed_form(): void {
		$_GET['tab'] = 'events';
		ob_start();
		$this->screens->render();
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '#<button[^>]*id="perfcron-add-event-toggle"[^>]*aria-expanded="false"[^>]*aria-controls="perfcron-add-event"[^>]*hidden[^>]*>Add event</button>#', $html );
		$this->assertMatchesRegularExpression( '#<form[^>]*id="perfcron-add-event"[^>]*hidden#', $html );
		foreach ( array( 'hook', 'args', 'first-run', 'schedule' ) as $field ) {
			$this->assertStringContainsString( 'for="perfcron-add-' . $field . '"', $html );
			$this->assertStringContainsString( 'id="perfcron-add-' . $field . '"', $html );
		}
		$this->assertStringContainsString( 'type="datetime-local"', $html );
		$this->assertStringContainsString( 'placeholder="[]"', $html );
		$this->assertLessThan( strpos( $html, 'id="perfcron-events"' ), strpos( $html, 'id="perfcron-add-event"' ), 'The form is above the table.' );

		$_GET['tab'] = 'log';
		ob_start();
		$this->screens->render();
		$this->assertStringNotContainsString( 'perfcron-add-event', (string) ob_get_clean() );
	}

	/**
	 * SPEC §8 F7 (#314): the missed-posts block is on the Overview, after the status header, and
	 * not on the Events tab.
	 */
	public function test_missed_posts_block_is_on_the_overview_only(): void {
		$this->screens->add_menu();
		$suffix = get_plugin_page_hookname( AdminScreens::SLUG, 'tools.php' );

		$this->screens->enqueue( $suffix );
		$this->assertTrue( wp_script_is( MissedScreen::SCRIPT, 'enqueued' ) );
		$this->assertTrue( wp_script_is( AdminScreens::TABLE_SCRIPT, 'enqueued' ) );
		$this->assertContains( AdminScreens::TABLE_SCRIPT, wp_scripts()->registered[ MissedScreen::SCRIPT ]->deps );
		$this->assertStringContainsString( 'window.perfcronMissed', implode( '', wp_scripts()->get_data( MissedScreen::SCRIPT, 'before' ) ) );
		ob_start();
		$this->screens->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="perfcron-missed"', $html );
		$this->assertLessThan( strpos( $html, 'id="perfcron-missed"' ), strpos( $html, 'perfcron-overview-title' ), 'After the status header.' );
		$this->assertGreaterThan( strpos( $html, 'id="perfcron-missed"' ), strpos( $html, 'perfcron-counts' ), 'Before the counts.' );

		$this->tear_down();
		$this->set_up();
		$this->screens->add_menu();
		$_GET['tab'] = 'events';
		$this->screens->enqueue( $suffix );
		$this->assertFalse( wp_script_is( MissedScreen::SCRIPT, 'enqueued' ) );
		ob_start();
		$this->screens->render();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'id="perfcron-missed"', $html );
		$this->assertStringContainsString( 'id="perfcron-events"', $html );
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

	public function test_action_scheduler_tab_is_listed_when_action_scheduler_is_loaded(): void {
		ob_start();
		$this->screens->render();
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '/<a href="[^"]*tab=as"[^>]*>Action Scheduler<\/a>/', $html );

		$_GET['tab'] = 'as';
		$this->assertSame( 'as', $this->screens->current_tab() );
		ob_start();
		$this->screens->render();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/<a href="[^"]*tab=as"[^>]*nav-tab-active[^>]*aria-current="page"[^>]*>Action Scheduler<\/a>/', $html );
		$this->assertStringContainsString( 'id="perfcron-as"', $html );
		$this->assertStringNotContainsString( 'id="perfcron-events"', $html );
	}

	public function test_without_action_scheduler_there_is_no_tab_and_tab_as_shows_the_overview(): void {
		$screens     = $this->screens( false );
		$_GET['tab'] = 'as';

		$this->assertSame( 'overview', $screens->current_tab() );
		ob_start();
		$screens->render();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'tab=as', $html );
		$this->assertStringNotContainsString( '>Action Scheduler</a>', $html );
		$this->assertStringContainsString( 'perfcron-overview', $html );
		$this->assertStringNotContainsString( 'id="perfcron-as"', $html );
	}

	public function test_action_scheduler_tab_enqueues_only_its_own_script(): void {
		$this->screens->add_menu();
		$_GET['tab'] = 'as';
		$this->screens->enqueue( get_plugin_page_hookname( AdminScreens::SLUG, 'tools.php' ) );

		$this->assertTrue( wp_script_is( ActionSchedulerScreen::SCRIPT, 'enqueued' ) );
		$this->assertFalse( wp_script_is( AdminScreens::SCRIPT, 'enqueued' ) );
		$this->assertFalse( wp_script_is( LogScreen::SCRIPT, 'enqueued' ) );
		$this->assertContains( AdminScreens::TABLE_SCRIPT, wp_scripts()->registered[ ActionSchedulerScreen::SCRIPT ]->deps );
		$this->assertStringContainsString( 'perfcronAs', implode( '', wp_scripts()->get_data( ActionSchedulerScreen::SCRIPT, 'before' ) ) );
	}

	public function test_without_action_scheduler_tab_as_enqueues_no_script(): void {
		$screens = $this->screens( false );
		$screens->add_menu();
		$_GET['tab'] = 'as';
		$screens->enqueue( get_plugin_page_hookname( AdminScreens::SLUG, 'tools.php' ) );

		// The overview, which is server-rendered, is what shows.
		$this->assertTrue( wp_style_is( AdminScreens::SCRIPT, 'enqueued' ) );
		$this->assertFalse( wp_script_is( AdminScreens::SCRIPT, 'enqueued' ) );
		$this->assertFalse( wp_script_is( ActionSchedulerScreen::SCRIPT, 'enqueued' ) );
	}

	public function test_screen_data_has_labels_and_schedules(): void {
		$data = $this->screens->screen_data();

		$this->assertSame( '/performant-cron/v1/events', $data['path'] );
		$this->assertSame( 'Once Hourly', $data['schedules']['hourly'] );
		$this->assertSame( 'Handler not seen', $data['statuses']['orphaned'] );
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

	public function test_screen_data_carries_the_run_now_texts_translated(): void {
		$translate = static fn( string $translation, string $text, string $domain ): string => 'performant-cron-manager' === $domain ? '[x] ' . $text : $translation;
		add_filter( 'gettext', $translate, 10, 3 );

		$data = $this->screens->screen_data();
		remove_filter( 'gettext', $translate );

		$this->assertSame( '/performant-cron/v1/events/run', $data['runPath'] );
		$this->assertStringEndsWith( 'tools.php?page=performant-cron-manager&tab=diagnosis', $data['diagnosisUrl'], 'Run now\'s fallback links to the Diagnosis tab.' );
		$keys = array( 'runNow', 'running', 'ranIn', 'failed', 'runError', 'confirm', 'cancel', 'diagnosis' );
		foreach ( $keys as $key ) {
			$this->assertArrayHasKey( $key, $data['text'] );
			$this->assertStringStartsWith( '[x] ', $data['text'][ $key ], $key );
		}
	}

	/**
	 * SPEC §8 F2: the orphaned event's Remove button posts to EventActions' delete route, and its
	 * confirmation names the limit of "orphaned" (#37): only this request's callbacks are known.
	 */
	public function test_screen_data_carries_the_remove_route_and_texts_translated(): void {
		$translate = static fn( string $translation, string $text, string $domain ): string => 'performant-cron-manager' === $domain ? '[x] ' . $text : $translation;
		// "Removed %s." has a context ("event hook"): the Schedules section words it for a schedule.
		$with_context = static fn( string $translation, string $text, string $context, string $domain ): string => $translate( $translation, $text, $domain );
		add_filter( 'gettext', $translate, 10, 3 );
		add_filter( 'gettext_with_context', $with_context, 10, 4 );

		$data = $this->screens->screen_data();
		remove_filter( 'gettext', $translate );
		remove_filter( 'gettext_with_context', $with_context );

		$this->assertSame( '/performant-cron/v1/events/delete', $data['deletePath'] );
		$keys = array( 'remove', 'removeTitle', 'removeWhy', 'removeLists', 'removeConfirm', 'removing', 'removed', 'removeError', 'hook', 'arguments', 'nextRun', 'recurrence', 'everyRun' );
		foreach ( $keys as $key ) {
			$this->assertArrayHasKey( $key, $data['text'] );
			$this->assertStringStartsWith( '[x] ', $data['text'][ $key ], $key );
		}
		$this->assertStringContainsString( "no callback is registered for this hook on this screen's request", $data['text']['removeWhy'] );
	}

	/**
	 * #169: Pause / Resume posts to EventActions' pause route; the grace lets the row tell
	 * overdue from scheduled after a resume, as GET /events does.
	 */
	public function test_screen_data_carries_the_pause_route_and_texts_translated(): void {
		$translate = static fn( string $translation, string $text, string $domain ): string => 'performant-cron-manager' === $domain ? '[x] ' . $text : $translation;
		add_filter( 'gettext', $translate, 10, 3 );
		$grace     = static fn(): int => 90;
		add_filter( 'perfcron_overdue_grace', $grace );

		$data = $this->screens->screen_data();
		remove_filter( 'gettext', $translate );
		remove_filter( 'perfcron_overdue_grace', $grace );

		$this->assertSame( '/performant-cron/v1/events/pause', $data['pausePath'] );
		$this->assertSame( 90, $data['overdueGrace'] );
		foreach ( array( 'pause', 'resume', 'paused', 'resumed', 'pauseError', 'resumeError' ) as $key ) {
			$this->assertStringStartsWith( '[x] ', $data['text'][ $key ] ?? '', $key );
		}
	}

	/**
	 * #170: Edit posts to EventActions' edit route, and the script turns the entered site time into
	 * a Unix time with the site's timezone, never the browser's.
	 */
	public function test_screen_data_carries_the_edit_route_timezone_and_texts_translated(): void {
		$translate = static fn( string $translation, string $text, string $domain ): string => 'performant-cron-manager' === $domain ? '[x] ' . $text : $translation;
		add_filter( 'gettext', $translate, 10, 3 );
		update_option( 'timezone_string', 'Europe/Berlin' );

		$data = $this->screens->screen_data();
		remove_filter( 'gettext', $translate );
		update_option( 'timezone_string', '' );

		$this->assertSame( '/performant-cron/v1/events/edit', $data['editPath'] );
		$this->assertSame( 'Europe/Berlin', $data['timezone'] );
		foreach ( array( 'edit', 'editTitle', 'nonRepeating', 'save', 'saveAnyway', 'saved', 'editError', 'siteTime' ) as $key ) {
			$this->assertStringStartsWith( '[x] ', $data['text'][ $key ] ?? '', $key );
		}
	}

	public function test_screen_data_sends_a_manual_offset_as_plus_minus_hh_mm(): void {
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', -5.5 );

		$data = $this->screens->screen_data();
		update_option( 'gmt_offset', 0 );

		$this->assertSame( '-05:30', $data['timezone'] );
	}

	public function test_events_table_has_an_actions_column_and_the_script_can_speak(): void {
		$_GET['tab'] = 'events';
		ob_start();
		$this->screens->render();
		$this->assertStringContainsString( '>Actions</th>', (string) ob_get_clean() );

		$this->screens->add_menu();
		$this->screens->enqueue( get_plugin_page_hookname( AdminScreens::SLUG, 'tools.php' ) );
		$this->assertContains( 'wp-a11y', wp_scripts()->registered[ AdminScreens::SCRIPT ]->deps );
	}

	/**
	 * #182: the Diagnosis tab comes after the list tabs and before Settings (SPEC §9 component 12).
	 */
	public function test_diagnosis_tab_is_listed_before_settings(): void {
		$_GET['tab'] = 'diagnosis';
		$this->assertSame( 'diagnosis', $this->screens->current_tab() );
		ob_start();
		$this->screens->render();
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '/tab=as"[^>]*>Action Scheduler<\/a><a href="[^"]*tab=diagnosis"[^>]*nav-tab-active[^>]*aria-current="page"[^>]*>Diagnosis<\/a><a href="[^"]*tab=settings"/', $html );
		$this->assertStringContainsString( 'id="perfcron-diagnose"', $html );
		$this->assertStringNotContainsString( 'id="perfcron-events"', $html );
	}

	public function test_diagnosis_script_loads_on_its_tab_only(): void {
		$this->screens->add_menu();
		$suffix = get_plugin_page_hookname( AdminScreens::SLUG, 'tools.php' );

		foreach ( array( 'events', 'log', 'as', 'settings' ) as $tab ) {
			$_GET['tab'] = $tab;
			$this->screens->enqueue( $suffix );
			$this->assertFalse( wp_script_is( DiagnosisScreen::SCRIPT, 'enqueued' ), $tab );
		}

		$_GET['tab'] = 'diagnosis';
		$this->screens->enqueue( $suffix );
		$this->assertTrue( wp_script_is( DiagnosisScreen::SCRIPT, 'enqueued' ) );
		$deps = wp_scripts()->registered[ DiagnosisScreen::SCRIPT ]->deps;
		foreach ( array( AdminScreens::TABLE_SCRIPT, 'wp-a11y' ) as $dep ) {
			$this->assertContains( $dep, $deps );
		}
		$this->assertStringContainsString( 'perfcronDiagnosis', implode( '', wp_scripts()->get_data( DiagnosisScreen::SCRIPT, 'before' ) ) );
	}

	public function test_copy_diagnostics_script_loads_on_the_diagnosis_tab_only(): void {
		$this->screens->add_menu();
		$suffix = get_plugin_page_hookname( AdminScreens::SLUG, 'tools.php' );

		foreach ( array( '', 'events', 'log', 'as', 'settings' ) as $tab ) {
			$_GET['tab'] = $tab;
			$this->screens->enqueue( $suffix );
			$this->assertFalse( wp_script_is( CopyDiagnosticsSection::SCRIPT, 'enqueued' ), "Tab: {$tab}" );
		}

		$_GET['tab'] = 'diagnosis';
		$this->screens->enqueue( $suffix );
		$this->assertTrue( wp_script_is( CopyDiagnosticsSection::SCRIPT, 'enqueued' ) );
		$script = wp_scripts()->registered[ CopyDiagnosticsSection::SCRIPT ];
		$this->assertStringEndsWith( 'assets/copy-diagnostics.js', $script->src );
		$this->assertSame( array( 'wp-a11y' ), $script->deps );
	}

	public function test_screen_data_links_errors_to_copy_diagnostics(): void {
		$data = $this->screens->screen_data();

		$this->assertStringEndsWith( '&tab=diagnosis#perfcron-diagnostics', $data['diagnosticsUrl'] );
		$this->assertSame( 'Copy diagnostics', $data['text']['copyDiagnostics'] );
	}
}
