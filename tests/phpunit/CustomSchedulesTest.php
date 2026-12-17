<?php
/**
 * #336: custom schedules are stored, registered on cron_schedules and added or removed with the F10 rules.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\Lifecycle\SiteSetup;
use Performant\CronManager\CustomSchedules;
use Performant\CronManager\Plugin;
use WP_Error;
use WP_UnitTestCase;

/**
 * The component on its own, with its filter hooked as the plugin hooks it.
 */
class CustomSchedulesTest extends WP_UnitTestCase {

	private const HOOK = 'perfcron_test_custom_schedule';

	/**
	 * Component under test.
	 *
	 * @var CustomSchedules
	 */
	private CustomSchedules $schedules;

	public function set_up() {
		parent::set_up();
		delete_option( CustomSchedules::OPTION );
		$this->schedules = new CustomSchedules();
		$this->schedules->hook();
	}

	public function tear_down() {
		wp_clear_scheduled_hook( self::HOOK );
		remove_filter( 'cron_schedules', array( $this->schedules, 'register' ) );
		delete_option( CustomSchedules::OPTION );
		parent::tear_down();
	}

	public function test_an_added_schedule_is_registered_with_its_interval_and_label(): void {
		$added = $this->schedules->add( 'every_five', 'Every five minutes', 300 );

		$this->assertSame(
			array(
				'name'     => 'every_five',
				'label'    => 'Every five minutes',
				'interval' => 300,
			),
			$added
		);
		$this->assertSame(
			array(
				'interval' => 300,
				'display'  => 'Every five minutes',
			),
			wp_get_schedules()['every_five']
		);
	}

	/**
	 * Inputs each rule refuses, with the error code.
	 *
	 * @return array<string, array{string, string, mixed, string}>
	 */
	public static function refused(): array {
		return array(
			'59 seconds'     => array( 'too_short', 'Label', 59, 'perfcron_schedule_invalid' ),
			'over a year'    => array( 'too_long', 'Label', 31536001, 'perfcron_schedule_invalid' ),
			'not a number'   => array( 'not_int', 'Label', '5 minutes', 'perfcron_schedule_invalid' ),
			'bad name'       => array( 'Hourly!', 'Label', 300, 'perfcron_schedule_invalid' ),
			'newline'        => array( "every_five\n", 'Label', 300, 'perfcron_schedule_invalid' ),
			'65 characters'  => array( str_repeat( 'a', 65 ), 'Label', 300, 'perfcron_schedule_invalid' ),
			'empty label'    => array( 'no_label', '  ', 300, 'perfcron_schedule_invalid' ),
			'long label'     => array( 'long_label', str_repeat( 'a', 101 ), 300, 'perfcron_schedule_invalid' ),
			'core name'      => array( 'daily', 'Daily', 300, 'perfcron_schedule_exists' ),
			'another plugin' => array( 'perfcron_test_other', 'Other', 300, 'perfcron_schedule_exists' ),
		);
	}

	/**
	 * Each validation rule refuses and stores nothing.
	 *
	 * @dataProvider refused
	 *
	 * @param string $name     Name.
	 * @param string $label    Label.
	 * @param mixed  $interval Interval.
	 * @param string $code     Expected error code.
	 */
	public function test_each_rule_refuses( string $name, string $label, mixed $interval, string $code ): void {
		$other = static fn( array $s ): array => $s + array(
			'perfcron_test_other' => array(
				'interval' => 120,
				'display'  => 'Other',
			),
		);
		add_filter( 'cron_schedules', $other, 20 ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- 120 s, test only.

		$result = $this->schedules->add( $name, $label, $interval );

		remove_filter( 'cron_schedules', $other, 20 );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( array(), get_option( CustomSchedules::OPTION, array() ) );
	}

	/**
	 * SPEC §8 F10: 60 and 31,536,000 seconds are the two accepted ends of the interval range.
	 */
	public function test_the_interval_limits_are_accepted(): void {
		$this->schedules->add( 'at_minimum', 'Minimum', 60 );
		$this->schedules->add( 'at_maximum', 'Maximum', 31536000 );

		$this->assertSame( 60, wp_get_schedules()['at_minimum']['interval'] );
		$this->assertSame( 31536000, wp_get_schedules()['at_maximum']['interval'] );
	}

	public function test_a_schedule_in_use_is_kept_and_the_message_names_the_event(): void {
		$this->schedules->add( 'every_five', 'Every five minutes', 300 );
		wp_schedule_event( time() + 300, 'every_five', self::HOOK );

		$result = $this->schedules->remove( 'every_five' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfcron_schedule_in_use', $result->get_error_code() );
		$this->assertStringContainsString( self::HOOK, $result->get_error_message() );
		$this->assertStringContainsString( 'Every five minutes', $result->get_error_message() );
		$this->assertSame( 1, $result->get_error_data()['total'] );
		$this->assertSame( self::HOOK, $result->get_error_data()['events'][0]['hook'] );
		$this->assertArrayHasKey( 'every_five', wp_get_schedules() );
	}

	public function test_a_removed_schedule_is_gone(): void {
		$this->schedules->add( 'every_five', 'Every five minutes', 300 );

		$this->assertSame( array( 'deleted' => 'every_five' ), $this->schedules->remove( 'every_five' ) );
		$this->assertArrayNotHasKey( 'every_five', wp_get_schedules() );
		$this->assertSame( 'perfcron_schedule_not_found', $this->schedules->remove( 'every_five' )->get_error_code() );
	}

	public function test_another_plugin_with_the_same_name_wins(): void {
		$this->schedules->add( 'every_five', 'Ours', 300 );
		$theirs = static function ( array $s ): array {
			$s['every_five'] = array(
				'interval' => 600,
				'display'  => 'Theirs',
			);
			return $s;
		};
		add_filter( 'cron_schedules', $theirs, 20 ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- 600 s, test only.

		$rows = $this->schedules->all();

		remove_filter( 'cron_schedules', $theirs, 20 );
		$named = array_values( array_filter( $rows, static fn( array $r ): bool => 'every_five' === $r['name'] ) );
		$this->assertCount( 2, $named );
		$this->assertSame( array( 'ours', 'other' ), array( $named[0]['source'], $named[1]['source'] ) );
		$this->assertStringContainsString( 'Not registered', $named[0]['note'] );
	}

	/**
	 * The issue expected core to keep such events running from their stored interval. It doesn't:
	 * wp_reschedule_event() ends in wp_schedule_event(), which refuses an unregistered schedule.
	 * This pins what core does, so a change in core is noticed.
	 */
	public function test_without_our_filter_wordpress_does_not_reschedule_the_event(): void {
		$this->schedules->add( 'every_five', 'Every five minutes', 300 );
		$start = time() - 10;
		wp_schedule_event( $start, 'every_five', self::HOOK );
		remove_all_filters( 'cron_schedules' );
		$this->assertArrayNotHasKey( 'every_five', wp_get_schedules() );
		$this->assertSame( 300, wp_get_scheduled_event( self::HOOK, array(), $start )->interval );

		$result = wp_reschedule_event( $start, 'every_five', self::HOOK, array(), true );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_schedule', $result->get_error_code() );
	}

	public function test_site_setup_creates_the_option_autoloaded(): void {
		global $wpdb;
		delete_option( CustomSchedules::OPTION );

		Plugin::site_setup()->run();

		$this->assertSame( array(), get_option( CustomSchedules::OPTION ) );
		$sql      = $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", CustomSchedules::OPTION );
		$autoload = $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- reads the autoload column itself; prepared above.
		$this->assertContains( $autoload, array( 'yes', 'on', 'auto-on' ) );
		$this->assertInstanceOf( SiteSetup::class, Plugin::site_setup() );
	}

	public function test_the_list_is_sorted_and_counts_events(): void {
		$this->schedules->add( 'every_five', 'Every five minutes', 300 );
		wp_schedule_event( time() + 300, 'every_five', self::HOOK );

		$rows = $this->schedules->all();

		$intervals = array_column( $rows, 'interval' );
		$sorted    = $intervals;
		sort( $sorted );
		$this->assertSame( $sorted, $intervals );
		$five = array_values( array_filter( $rows, static fn( array $r ): bool => 'every_five' === $r['name'] ) )[0];
		$this->assertSame( 'ours', $five['source'] );
		$this->assertSame( 1, $five['in_use'] );
		$daily = array_values( array_filter( $rows, static fn( array $r ): bool => 'daily' === $r['name'] ) )[0];
		$this->assertSame( 'core', $daily['source'] );
	}
}
