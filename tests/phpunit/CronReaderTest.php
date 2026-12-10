<?php
/**
 * SPEC §8 F2: the cron array, normalised.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\CronReader;
use WP_UnitTestCase;

/**
 * Covers CronReader.
 */
class CronReaderTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
	}

	public function test_events_are_normalised_and_sorted_by_next_run(): void {
		$later = time() + 7200;
		$soon  = time() + 60;
		wp_schedule_event( $later, 'hourly', 'perfcron_test_b', array( 1, 'x' ) );
		wp_schedule_single_event( $soon, 'perfcron_test_a' );

		$events = ( new CronReader() )->events();

		$this->assertCount( 2, $events );
		$this->assertSame( 'perfcron_test_a', $events[0]['hook'] );
		$this->assertFalse( $events[0]['schedule'] );
		$this->assertNull( $events[0]['interval'] );
		$this->assertSame( array(), $events[0]['args'] );
		$this->assertSame( $soon, $events[0]['timestamp'] );
		$this->assertSame( 'perfcron_test_b', $events[1]['hook'] );
		$this->assertSame( 'hourly', $events[1]['schedule'] );
		$this->assertSame( HOUR_IN_SECONDS, $events[1]['interval'] );
		$this->assertSame( array( 1, 'x' ), $events[1]['args'] );
	}

	public function test_same_hook_with_different_arguments_gives_distinct_keys(): void {
		$when = time() + 600;
		wp_schedule_single_event( $when, 'perfcron_test_same', array( 1 ) );
		wp_schedule_single_event( $when, 'perfcron_test_same', array( 2 ) );

		$events = ( new CronReader() )->events();

		$this->assertCount( 2, $events );
		$this->assertNotSame( $events[0]['key'], $events[1]['key'] );
	}

	public function test_empty_and_malformed_cron_arrays_do_not_fatal(): void {
		_set_cron_array( array() );
		$this->assertSame( array(), ( new CronReader() )->events() );

		// "version" is the only non-timestamp key WordPress stores; a broken entry must be skipped.
		update_option(
			'cron',
			array(
				time() + 60 => array(
					'perfcron_test_ok'  => array(
						'abc' => array(
							'schedule' => false,
							'args'     => array(),
						),
					),
					'perfcron_test_bad' => 'junk',
				),
				'version'   => 2,
			)
		);
		$events = ( new CronReader() )->events();
		$this->assertCount( 1, $events );
		$this->assertSame( 'perfcron_test_ok', $events[0]['hook'] );
	}

	public function test_reading_never_changes_the_cron_array(): void {
		wp_schedule_event( time() + 60, 'hourly', 'perfcron_test_ro' );
		$before = get_option( 'cron' );
		( new CronReader() )->events();
		$this->assertSame( $before, get_option( 'cron' ) );
	}

	public function test_paused_flag_comes_from_the_paused_hooks_option(): void {
		wp_schedule_single_event( time() + 60, 'perfcron_test_p', array( 'a' ) );
		wp_schedule_single_event( time() + 61, 'perfcron_test_p', array( 'b' ) );
		update_option( 'perfcron_paused_hooks', array( CronReader::pause_key( 'perfcron_test_p', array( 'a' ) ) ), false );

		$events = ( new CronReader() )->events();

		$this->assertTrue( $events[0]['paused'] );
		$this->assertFalse( $events[1]['paused'] );
	}
}
