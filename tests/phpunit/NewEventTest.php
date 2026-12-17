<?php
/**
 * SPEC §8 F10 "Add event": parsing and validating the input of POST /events/add.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\NewEvent;
use WP_Error;
use WP_UnitTestCase;

/**
 * NewEvent::from_input() on its own: no cron writes.
 */
class NewEventTest extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( 'timezone_string' );
		delete_option( 'gmt_offset' );
		parent::tear_down();
	}

	/**
	 * Each refused input, its error code and the field it names.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
	 */
	public static function refused(): array {
		return array(
			'empty hook'          => array( array( 'hook' => '   ' ), 'perfcron_invalid_hook', 'hook' ),
			'192-character hook'  => array( array( 'hook' => str_repeat( 'h', 192 ) ), 'perfcron_invalid_hook', 'hook' ),
			'WP Crontrol PHP'     => array( array( 'hook' => 'crontrol_cron_job' ), 'perfcron_invalid_hook', 'hook' ),
			'WP Crontrol URL'     => array( array( 'hook' => 'crontrol_url_cron_job' ), 'perfcron_invalid_hook', 'hook' ),
			'not json'            => array(
				array(
					'hook' => 'h',
					'args' => 'not json',
				),
				'perfcron_invalid_args',
				'args',
			),
			'a JSON object'       => array(
				array(
					'hook' => 'h',
					'args' => '{"a":1}',
				),
				'perfcron_invalid_args',
				'args',
			),
			'a JSON scalar'       => array(
				array(
					'hook' => 'h',
					'args' => '5',
				),
				'perfcron_invalid_args',
				'args',
			),
			'month 13'            => array(
				array(
					'hook'      => 'h',
					'first_run' => '2026-13-01 10:00',
				),
				'perfcron_invalid_time',
				'first_run',
			),
			'not a time'          => array(
				array(
					'hook'      => 'h',
					'first_run' => 'tomorrow',
				),
				'perfcron_invalid_time',
				'first_run',
			),
			'an unknown schedule' => array(
				array(
					'hook'     => 'h',
					'schedule' => 'every_blue_moon',
				),
				'perfcron_invalid_schedule',
				'schedule',
			),
		);
	}

	/**
	 * Each refusal is a 400 naming the field.
	 *
	 * @dataProvider refused
	 * @param array<string, mixed> $input Input.
	 * @param string               $code  Expected error code.
	 * @param string               $field Expected field.
	 */
	public function test_refused_input( array $input, string $code, string $field ): void {
		$result = NewEvent::from_input( $input );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame(
			array(
				'status' => 400,
				'field'  => $field,
			),
			$result->get_error_data()
		);
	}

	public function test_empty_args_are_none_and_empty_time_is_now(): void {
		$before = time();
		$event  = NewEvent::from_input(
			array(
				'hook'      => ' my_hook ',
				'args'      => '',
				'first_run' => '',
				'schedule'  => '',
			)
		);
		$this->assertInstanceOf( NewEvent::class, $event );
		$this->assertSame( 'my_hook', $event->hook );
		$this->assertSame( array(), $event->args );
		$this->assertSame( '', $event->schedule );
		$this->assertGreaterThanOrEqual( $before, $event->timestamp );
		$this->assertLessThanOrEqual( time(), $event->timestamp );
	}

	public function test_args_list_and_schedule_are_kept(): void {
		$event = NewEvent::from_input(
			array(
				'hook'     => 'my_hook',
				'args'     => '[1, "two", {"three": 3}]',
				'schedule' => 'hourly',
			)
		);
		$this->assertInstanceOf( NewEvent::class, $event );
		$this->assertSame( array( 1, 'two', array( 'three' => 3 ) ), $event->args );
		$this->assertSame( 'hourly', $event->schedule );
	}

	public function test_first_run_is_site_time(): void {
		update_option( 'timezone_string', 'America/Toronto' );
		$event = NewEvent::from_input(
			array(
				'hook'      => 'my_hook',
				'first_run' => '2026-12-20 03:00',
			)
		);
		$this->assertInstanceOf( NewEvent::class, $event );
		// Toronto is UTC-5 in December.
		$this->assertSame( gmmktime( 8, 0, 0, 12, 20, 2026 ), $event->timestamp );
		$this->assertSame( 'once at 2026-12-20 03:00', $event->describe() );
	}

	public function test_describe_a_recurring_event(): void {
		$event = NewEvent::from_input(
			array(
				'hook'      => 'my_hook',
				'first_run' => '2026-12-20 03:00',
				'schedule'  => 'hourly',
			)
		);
		$this->assertInstanceOf( NewEvent::class, $event );
		$this->assertSame( 'hourly from 2026-12-20 03:00', $event->describe() );
	}
}
