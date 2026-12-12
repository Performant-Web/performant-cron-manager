<?php
/**
 * SPEC §9 #14 (Cli), §8 F2: the rows `wp performant-cron events` prints.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests\Cli;

use Performant\CronManager\Cli\EventRows;
use Performant\CronManager\CronReader;
use Performant\CronManager\OwnerResolver;
use WP_UnitTestCase;

/**
 * Covers the event rows: fields, times, and the status, owner and search filters.
 */
class EventRowsTest extends WP_UnitTestCase {

	private const NOW = 1_800_000_000;

	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
		delete_option( 'perfcron_paused_hooks' );
	}

	public function tear_down() {
		remove_all_actions( 'perfcron_test_due' );
		_set_cron_array( array() );
		delete_option( 'perfcron_paused_hooks' );
		parent::tear_down();
	}

	/**
	 * Rows for the given filters, at a fixed time.
	 *
	 * @param array<string, string> $filters Status, owner and search filters.
	 * @return array<int, array<string, string>>
	 */
	private function rows( array $filters = array() ): array {
		return ( new EventRows( new CronReader(), new OwnerResolver() ) )->rows( $filters, self::NOW );
	}

	/**
	 * One overdue recurring event with args (handled by a callback, so it has an owner), and one single
	 * event in the future that nothing handles.
	 */
	private function seed(): void {
		add_action( 'perfcron_test_due', static function (): void {} );
		_set_cron_array(
			array(
				self::NOW - 60   => array(
					'perfcron_test_due' => array(
						'sig-due' => array(
							'schedule' => 'hourly',
							'interval' => HOUR_IN_SECONDS,
							'args'     => array( 7 ),
						),
					),
				),
				self::NOW + 3600 => array(
					'perfcron_test_once' => array(
						'sig-once' => array(
							'schedule' => false,
							'args'     => array(),
						),
					),
				),
			)
		);
	}

	/**
	 * Soonest first, with the core WP-CLI time columns, the recurrence, the owner and the status.
	 */
	public function test_rows_are_soonest_first_with_times_recurrence_owner_and_status(): void {
		$this->seed();

		$rows = $this->rows();

		$this->assertSame( array( 'perfcron_test_due', 'perfcron_test_once' ), array_column( $rows, 'hook' ) );
		$due = $rows[0];
		$this->assertSame( 'overdue', $due['status'] );
		$this->assertSame( 'plugin', $due['owner_type'] );
		$this->assertNotSame( 'Orphaned: nothing handles this event', $due['owner'] );
		$this->assertSame( 'orphaned', $rows[1]['status'] );
		$this->assertSame( 'Orphaned: nothing handles this event', $rows[1]['owner'] );
		$this->assertSame( '1 hour', $due['recurrence'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW - 60 ), $due['next_run_gmt'] );
		$this->assertSame( human_time_diff( self::NOW - 60, self::NOW ) . ' ago', $due['next_run_relative'] );
		$this->assertSame( '[7]', $due['args'] );
		$this->assertSame( 'Non-repeating', $rows[1]['recurrence'] );
	}

	/**
	 * Paused wins over the other statuses, the way it does in the REST list.
	 */
	public function test_status_filter_matches_the_rest_statuses(): void {
		$this->seed();
		update_option( 'perfcron_paused_hooks', array( CronReader::pause_key( 'perfcron_test_once', array() ) ) );

		$this->assertSame( array( 'perfcron_test_due' ), array_column( $this->rows( array( 'status' => 'overdue' ) ), 'hook' ) );
		$this->assertSame( array( 'perfcron_test_once' ), array_column( $this->rows( array( 'status' => 'paused' ) ), 'hook' ) );
		$this->assertSame( array(), $this->rows( array( 'status' => 'scheduled' ) ) );
	}

	/**
	 * Owner filters by owner type; search matches the hook name without caring about case.
	 */
	public function test_owner_and_search_filters(): void {
		$this->seed();

		$this->assertSame( array( 'perfcron_test_once' ), array_column( $this->rows( array( 'owner' => 'orphaned' ) ), 'hook' ) );
		$this->assertSame( array( 'perfcron_test_due' ), array_column( $this->rows( array( 'owner' => 'plugin' ) ), 'hook' ) );
		$this->assertSame( array(), $this->rows( array( 'owner' => 'core' ) ) );
		$this->assertSame( array( 'perfcron_test_once' ), array_column( $this->rows( array( 'search' => 'ONCE' ) ), 'hook' ) );
	}
}
