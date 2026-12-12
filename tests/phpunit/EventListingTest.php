<?php
/**
 * SPEC §8 F2, §9 #16: the event list shared by the REST routes and the WP-CLI `events` command.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\CronReader;
use Performant\CronManager\EventListing;
use Performant\CronManager\OwnerResolver;
use WP_UnitTestCase;

/**
 * Covers filtering by status, owner and hook text, and the presented shape.
 */
class EventListingTest extends WP_UnitTestCase {

	private const NOW = 1_800_000_000;

	/**
	 * The listing under test.
	 *
	 * @var EventListing
	 */
	private EventListing $listing;

	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
		$this->listing = new EventListing( new CronReader(), new OwnerResolver() );
	}

	public function tear_down() {
		_set_cron_array( array() );
		delete_option( 'perfcron_paused_hooks' );
		remove_all_actions( 'perfcron_overdue' );
		remove_all_actions( 'perfcron_later' );
		parent::tear_down();
	}

	/**
	 * Four events, one per status: scheduled, overdue, orphaned, paused (paused wins over orphaned).
	 */
	private function seed(): void {
		add_action( 'perfcron_overdue', static function (): void {} );
		add_action( 'perfcron_later', static function (): void {} );
		_set_cron_array(
			array(
				self::NOW + 3600 => array(
					'perfcron_later' => array(
						'abc' => array(
							'schedule' => false,
							'args'     => array(),
						),
					),
				),
				self::NOW - 600  => array(
					'perfcron_overdue' => array(
						'def' => array(
							'schedule' => 'hourly',
							'interval' => 3600,
							'args'     => array( 1 ),
						),
					),
				),
				self::NOW - 100  => array(
					'perfcron_paused' => array(
						'ghi' => array(
							'schedule' => false,
							'args'     => array(),
						),
					),
				),
			)
		);
		update_option( 'perfcron_paused_hooks', array( CronReader::pause_key( 'perfcron_paused', array() ) ) );
	}

	public function test_lists_every_event_soonest_first_with_status(): void {
		$this->seed();

		$events = $this->listing->matching( '', '', '', self::NOW );

		$this->assertSame( array( 'perfcron_overdue', 'perfcron_paused', 'perfcron_later' ), array_column( $events, 'hook' ) );
		$this->assertSame( array( 'overdue', 'paused', 'scheduled' ), array_column( $events, 'status' ) );
	}

	public function test_filters_by_status(): void {
		$this->seed();

		$events = $this->listing->matching( 'overdue', '', '', self::NOW );

		$this->assertSame( array( 'perfcron_overdue' ), array_column( $events, 'hook' ) );
	}

	public function test_filters_by_owner_type(): void {
		$this->seed();

		$events = $this->listing->matching( '', 'orphaned', '', self::NOW );

		$this->assertSame( array( 'perfcron_paused' ), array_column( $events, 'hook' ) );
	}

	public function test_filters_by_hook_text_case_insensitively(): void {
		$this->seed();

		$events = $this->listing->matching( '', '', '  OVERDUE ', self::NOW );

		$this->assertSame( array( 'perfcron_overdue' ), array_column( $events, 'hook' ) );
	}

	public function test_presents_the_shape_the_screens_use(): void {
		$this->seed();
		$event = $this->listing->matching( 'overdue', '', '', self::NOW )[0];

		$shown = $this->listing->present( $event, self::NOW );

		$this->assertSame( 'perfcron_overdue', $shown['hook'] );
		$this->assertSame( 'hourly', $shown['schedule'] );
		$this->assertSame( array( 1 ), $shown['args'] );
		$this->assertSame( self::NOW - 600, $shown['next_run'] );
		$this->assertSame( 'overdue', $shown['status'] );
		$this->assertNotEmpty( $shown['owner']['label'] );
		$this->assertStringEndsWith( 'ago', $shown['next_run_relative'] );
	}
}
