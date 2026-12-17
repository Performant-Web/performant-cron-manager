<?php
/**
 * SPEC §8 F10 (#337): the Schedules section of the Settings tab lists every schedule, with Remove on ours.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\ActionSchedulerAdapter;
use Performant\CronManager\ActionSchedulerScreen;
use Performant\CronManager\AdminScreens;
use Performant\CronManager\CopyDiagnosticsSection;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\CustomSchedules;
use Performant\CronManager\DiagnosisScreen;
use Performant\CronManager\LogScreen;
use Performant\CronManager\MissedScreen;
use Performant\CronManager\OverviewScreen;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\Plugin;
use Performant\CronManager\SchedulesScreen;
use Performant\CronManager\SettingsScreen;
use Performant\CronManager\StoppedAlert;
use WP_UnitTestCase;

/**
 * Covers SchedulesScreen.
 */
class SchedulesScreenTest extends WP_UnitTestCase {

	/**
	 * The schedules the section reads.
	 *
	 * @var CustomSchedules
	 */
	private CustomSchedules $schedules;

	public function set_up() {
		parent::set_up();
		delete_option( CustomSchedules::OPTION );
		$this->schedules = new CustomSchedules();
		$this->schedules->hook();
		add_filter( 'cron_schedules', array( $this, 'other_plugin' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		remove_filter( 'cron_schedules', array( $this->schedules, 'register' ) );
		remove_filter( 'cron_schedules', array( $this, 'other_plugin' ) );
		delete_option( CustomSchedules::OPTION );
		foreach ( array( SchedulesScreen::SCRIPT, SettingsScreen::SCRIPT, AdminScreens::SCRIPT, LogScreen::SCRIPT, DiagnosisScreen::SCRIPT, CopyDiagnosticsSection::SCRIPT, MissedScreen::SCRIPT, AdminScreens::TABLE_SCRIPT ) as $handle ) {
			wp_dequeue_script( $handle );
			wp_deregister_script( $handle );
		}
		wp_dequeue_style( AdminScreens::SCRIPT );
		unset( $_GET['tab'] );
		parent::tear_down();
	}

	/**
	 * A schedule another plugin registers.
	 *
	 * @param array<string, mixed> $schedules Schedules so far.
	 * @return array<string, mixed>
	 */
	public function other_plugin( $schedules ): array {
		$schedules['other_plugin_schedule'] = array(
			'interval' => 1800,
			'display'  => 'Other plugin schedule',
		);
		return $schedules;
	}

	/**
	 * The printed section.
	 */
	private function render(): string {
		ob_start();
		( new SchedulesScreen( $this->schedules ) )->render();
		return (string) ob_get_clean();
	}

	/**
	 * One schedule's row in the printed section.
	 *
	 * @param string $html Printed section.
	 * @param string $name Schedule name.
	 */
	private function row( string $html, string $name ): string {
		$this->assertSame( 1, preg_match( '#<tr data-name="' . $name . '".*?</tr>#s', $html, $match ), "A row for $name." );
		return $match[0];
	}

	public function test_lists_core_schedules_as_wordpress_without_remove(): void {
		$html = $this->render();
		foreach ( array( 'hourly', 'twicedaily', 'daily', 'weekly' ) as $name ) {
			$row = $this->row( $html, $name );
			$this->assertStringContainsString( '<td>WordPress</td>', $row );
			$this->assertStringNotContainsString( 'Remove', $row );
		}
		$this->assertStringContainsString( 'Every 12 hours', $this->row( $html, 'twicedaily' ) );
		$this->assertStringContainsString( 'Every 7 days', $this->row( $html, 'weekly' ) );
	}

	public function test_another_plugins_schedule_has_no_remove(): void {
		$row = $this->row( $this->render(), 'other_plugin_schedule' );
		$this->assertStringContainsString( '<td>Another plugin</td>', $row );
		$this->assertStringNotContainsString( 'Remove', $row );
	}

	public function test_a_custom_schedule_has_remove_and_no_empty_line(): void {
		$html = $this->render();
		$this->assertMatchesRegularExpression( '#id="perfcron-schedules-empty" class="description">No custom schedules yet.#', $html, 'Shown with none of ours.' );

		$this->schedules->add( 'every_ten_minutes', 'Every ten minutes', 600 );
		$html = $this->render();
		$row  = $this->row( $html, 'every_ten_minutes' );
		$this->assertStringContainsString( '<td>Custom</td>', $row );
		$this->assertStringContainsString( 'Every 10 minutes', $row );
		$this->assertStringContainsString( '>Remove</button>', $row );
		$this->assertStringContainsString( 'id="perfcron-schedules-empty" class="description" hidden', $html );
	}

	public function test_used_by_counts_events_and_shows_a_dash_for_none(): void {
		wp_schedule_event( time() + 3600, 'hourly', 'perfcron_test_schedules_screen' );
		$html = $this->render();
		wp_clear_scheduled_hook( 'perfcron_test_schedules_screen' );
		$this->assertMatchesRegularExpression( '#<td>[1-9]\d*</td><td></td></tr>#', $this->row( $html, 'hourly' ) );
		$this->assertStringContainsString( '<td>—</td>', $this->row( $html, 'other_plugin_schedule' ) );
	}

	public function test_says_events_on_custom_schedules_stop_without_the_plugin_only_when_one_is_used(): void {
		$line = 'Events on your custom schedules run once more and then stop if Cron Manager is deactivated or deleted, because WordPress no longer knows the schedule.';
		$this->assertStringNotContainsString( $line, $this->render(), 'Not with none of ours.' );

		$this->schedules->add( 'every_ten_minutes', 'Every ten minutes', 600 );
		$this->assertStringNotContainsString( $line, $this->render(), 'Not while ours are unused.' );

		wp_schedule_event( time() + 3600, 'other_plugin_schedule', 'perfcron_test_schedules_note_other' );
		$html = $this->render();
		wp_clear_scheduled_hook( 'perfcron_test_schedules_note_other' );
		$this->assertStringNotContainsString( $line, $html, 'Not for another plugin\'s schedule.' );

		wp_schedule_event( time() + 3600, 'every_ten_minutes', 'perfcron_test_schedules_note' );
		$html = $this->render();
		wp_clear_scheduled_hook( 'perfcron_test_schedules_note' );
		$this->assertStringContainsString( $line, $html );
	}

	public function test_interval_words(): void {
		$this->assertSame( 'Every 15 minutes', SchedulesScreen::interval_words( 900 ) );
		$this->assertSame( 'Every 2 hours', SchedulesScreen::interval_words( 7200 ) );
		$this->assertSame( 'Every 3 days', SchedulesScreen::interval_words( 259200 ) );
		$this->assertSame( 'Every 90 seconds', SchedulesScreen::interval_words( 90 ) );
		$this->assertSame( 'Every 1 minute', SchedulesScreen::interval_words( 60 ) );
	}

	public function test_prints_nothing_without_the_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->render() );
	}

	public function test_the_script_loads_on_the_settings_tab_only(): void {
		$suffix = get_plugin_page_hookname( AdminScreens::SLUG, 'tools.php' );
		foreach ( array( 'overview', 'events', 'log', 'diagnosis' ) as $tab ) {
			$_GET['tab'] = $tab;
			$this->screens()->enqueue( $suffix );
			$this->assertFalse( wp_script_is( SchedulesScreen::SCRIPT, 'enqueued' ), "Not on the $tab tab." );
		}
		$_GET['tab'] = 'settings';
		$this->screens()->enqueue( $suffix );
		$this->assertTrue( wp_script_is( SchedulesScreen::SCRIPT, 'enqueued' ) );
		$this->assertStringContainsString( 'window.perfcronSchedules', implode( '', array_filter( (array) wp_scripts()->get_data( SchedulesScreen::SCRIPT, 'before' ) ) ) );
	}

	/**
	 * The admin screens, with the menu added so enqueue() knows its page.
	 */
	private function screens(): AdminScreens {
		global $wpdb;
		$log     = new RunLog( $wpdb );
		$screens = new AdminScreens(
			new LogScreen( $log ),
			new ActionSchedulerScreen( new ActionSchedulerAdapter( static fn(): bool => false ) ),
			new OverviewScreen( new CronReader(), new OwnerResolver(), $log, new ActionSchedulerAdapter( static fn(): bool => false ) ),
			new SettingsScreen( Plugin::settings(), new StoppedAlert( $log ) ),
			new DiagnosisScreen( new CopyDiagnosticsSection( Plugin::diagnostics() ) ),
			new MissedScreen(),
			new SchedulesScreen( $this->schedules )
		);
		$screens->add_menu();
		return $screens;
	}
}
