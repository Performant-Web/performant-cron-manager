<?php
/**
 * SPEC §7: the opt-in "Cron status" Dashboard widget, off by default (#174).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\ActionSchedulerAdapter;
use Performant\CronManager\Cli\StatusReport;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\DashboardWidget;
use Performant\CronManager\Diagnosis\Check;
use Performant\CronManager\Diagnosis\Result;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\Plugin;
use Performant\CronManager\TickRecorder;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers DashboardWidget.
 */
class DashboardWidgetTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		global $wpdb;
		// A real table, as in SiteHealthInfoTest: SHOW TABLES misses the test suite's temporary tables on MySQL.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		( new RunLog( $wpdb ) )->create_table();
		_set_cron_array( array() );
		delete_option( 'perfcron_settings' );
		update_option( TickRecorder::LAST_TICK_OPTION, time() - 3 * MINUTE_IN_SECONDS );
		add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked', 'No HTTP in this test.' ) );
		require_once ABSPATH . 'wp-admin/includes/dashboard.php';
		set_current_screen( 'dashboard' );
		$GLOBALS['wp_meta_boxes'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A clean slate for each test.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'perfcron_diagnosis_checks' );
		remove_all_actions( 'wp_dashboard_setup' );
		unset( $GLOBALS['wp_meta_boxes'] );
		set_current_screen( 'front' );
		parent::tear_down();
		global $wpdb;
		( new RunLog( $wpdb ) )->drop_table();
	}

	private function widget(): DashboardWidget {
		global $wpdb;
		$report = new StatusReport( new CronReader(), new OwnerResolver(), new RunLog( $wpdb ) );
		return new DashboardWidget( Plugin::settings(), $report, new ActionSchedulerAdapter( static fn(): bool => false ) ); // Another test's Action Scheduler stub may already be loaded.
	}

	private function registered(): bool {
		return isset( $GLOBALS['wp_meta_boxes']['dashboard']['normal']['core'][ DashboardWidget::ID ] );
	}

	private function html(): string {
		ob_start();
		$this->widget()->render();
		return (string) ob_get_clean();
	}

	private function turn_on(): void {
		$this->assertTrue( Plugin::settings()->update( array( 'dashboard_widget' => true ) ) );
	}

	/**
	 * Add one failing check through the public filter.
	 *
	 * @param Result $result What the check returns.
	 */
	private function add_check( Result $result ): void {
		add_filter(
			'perfcron_diagnosis_checks',
			function ( array $checks ) use ( $result ) {
				$checks[] = new class( $result ) implements Check {
					/**
					 * Create it.
					 *
					 * @param Result $result Result.
					 */
					public function __construct( private Result $result ) {}

					/**
					 * Run it.
					 */
					public function run(): Result {
						return $this->result;
					}
				};
				return $checks;
			}
		);
	}

	public function test_off_by_default_registers_nothing_and_runs_no_query_beyond_reading_the_setting(): void {
		global $wpdb;
		$this->widget()->hook();
		$this->assertFalse( Plugin::settings()->get( 'dashboard_widget' ), 'Off by default.' );
		// The first load on a site with no copy yet reads the setting once and makes the copy (see the missing-copy test).
		do_action( 'wp_dashboard_setup' );
		wp_load_alloptions();

		$before = $wpdb->num_queries;
		do_action( 'wp_dashboard_setup' );

		$this->assertFalse( $this->registered() );
		$this->assertSame( 0, $wpdb->num_queries - $before, 'No status is built while the widget is off.' );
	}

	public function test_on_an_administrator_gets_the_widget(): void {
		$this->turn_on();
		$this->widget()->hook();
		do_action( 'wp_dashboard_setup' );

		$this->assertTrue( $this->registered() );
		$this->assertSame( 'Cron status', $GLOBALS['wp_meta_boxes']['dashboard']['normal']['core'][ DashboardWidget::ID ]['title'] );
	}

	public function test_on_an_editor_does_not_get_it_and_the_setting_is_not_read(): void {
		$this->turn_on();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->widget()->hook();
		$read = 0;
		add_filter(
			'option_perfcron_settings',
			static function ( $value ) use ( &$read ) {
				++$read;
				return $value;
			}
		);

		do_action( 'wp_dashboard_setup' );

		$this->assertFalse( $this->registered() );
		$this->assertSame( 0, $read );
		remove_all_filters( 'option_perfcron_settings' );
	}

	public function test_healthy_site_shows_the_last_tick_and_the_link(): void {
		$html = $this->html();

		$this->assertStringContainsString( 'dashicons-yes-alt', $html );
		$this->assertStringContainsString( 'Healthy.', $html );
		$this->assertStringContainsString( 'Cron ran 3 minutes ago', $html );
		$this->assertStringNotContainsString( '<ul>', $html, 'No problems and no counts on a healthy site.' );
		$this->assertStringContainsString( 'Open Cron Manager', $html );
		$this->assertStringContainsString( esc_url( admin_url( 'tools.php?page=performant-cron-manager' ) ), $html );
	}

	public function test_no_tick_yet(): void {
		delete_option( TickRecorder::LAST_TICK_OPTION );

		$this->assertStringContainsString( 'Cron hasn&#039;t run yet', $this->html() );
	}

	public function test_four_problems_show_three_causes_and_one_more(): void {
		foreach ( array( 1, 2, 3, 4 ) as $n ) {
			$this->add_check( Result::fail( "custom_$n", "Custom $n", "Cause number $n.", 'Fix it.' ) );
		}

		$html = $this->html();

		$this->assertStringContainsString( 'dashicons-dismiss', $html );
		$this->assertStringContainsString( 'Not working.', $html );
		$this->assertStringContainsString( '<li>Cause number 1.</li><li>Cause number 2.</li><li>Cause number 3.</li><li>and 1 more</li>', $html );
		$this->assertStringNotContainsString( 'Cause number 4.', $html );
	}

	public function test_a_warning_shows_its_cause_with_the_warning_icon(): void {
		$this->add_check( Result::warn( 'custom', 'Custom', 'Something to look at.', 'Look at it.' ) );

		$html = $this->html();

		$this->assertStringContainsString( 'dashicons-warning', $html );
		$this->assertStringContainsString( 'Needs attention.', $html );
		$this->assertStringContainsString( '<li>Something to look at.</li>', $html );
	}

	public function test_counts_show_only_when_not_zero(): void {
		wp_schedule_single_event( time() - HOUR_IN_SECONDS, 'perfcron_test_overdue' );
		add_action( 'perfcron_test_overdue', '__return_null' );

		$html = $this->html();

		$this->assertStringContainsString( '<li>1 overdue</li>', $html );
		$this->assertStringNotContainsString( 'paused', $html );
		$this->assertStringNotContainsString( 'orphaned', $html );
		$this->assertStringNotContainsString( 'past-due', $html, 'Action Scheduler is not loaded here.' );
		remove_all_actions( 'perfcron_test_overdue' );
	}

	public function test_saving_the_setting_keeps_an_autoloaded_copy_of_it(): void {
		$this->widget()->hook_sync();

		$this->turn_on();
		$this->assertSame( '1', get_option( DashboardWidget::COPY_OPTION ) );

		$this->assertTrue( Plugin::settings()->update( array( 'dashboard_widget' => false ) ) );
		$this->assertSame( '0', get_option( DashboardWidget::COPY_OPTION ) );
		$this->assertArrayHasKey( DashboardWidget::COPY_OPTION, wp_load_alloptions(), 'Autoloaded, so no query on admin loads.' );
	}

	public function test_dashboard_with_the_widget_on_runs_no_query_for_the_setting(): void {
		global $wpdb;
		$this->widget()->hook_sync();
		$this->turn_on();
		$this->widget()->hook();
		wp_load_alloptions();

		$before = $wpdb->num_queries;
		do_action( 'wp_dashboard_setup' );

		$this->assertTrue( $this->registered() );
		$this->assertSame( 0, $wpdb->num_queries - $before );
	}

	public function test_dashboard_with_the_widget_off_runs_no_query_for_the_setting(): void {
		global $wpdb;
		$this->widget()->hook_sync();
		$this->turn_on();
		Plugin::settings()->update( array( 'dashboard_widget' => false ) );
		$this->widget()->hook();
		wp_load_alloptions();

		$before = $wpdb->num_queries;
		do_action( 'wp_dashboard_setup' );

		$this->assertFalse( $this->registered() );
		$this->assertSame( 0, $wpdb->num_queries - $before );
	}

	public function test_a_missing_copy_is_made_on_the_first_dashboard_load_and_never_read_again(): void {
		global $wpdb;
		// A site saved before the copy existed: the setting is on and there is no copy.
		$this->turn_on();
		delete_option( DashboardWidget::COPY_OPTION );
		$this->assertNull( get_option( DashboardWidget::COPY_OPTION, null ) );
		$this->widget()->hook();

		do_action( 'wp_dashboard_setup' );

		$this->assertTrue( $this->registered(), 'The first load still uses the saved setting.' );
		$this->assertSame( '1', get_option( DashboardWidget::COPY_OPTION ) );
		wp_load_alloptions();
		$before = $wpdb->num_queries;
		do_action( 'wp_dashboard_setup' );
		$this->assertSame( 0, $wpdb->num_queries - $before, 'The second load reads only the autoloaded copy.' );
	}
}
