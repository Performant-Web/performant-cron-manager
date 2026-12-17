<?php
/**
 * SPEC §9 #14 (Cli): the rows `wp performant-cron events` prints.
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
 * Covers Cli\EventRows.
 */
class EventRowsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
		remove_all_actions( 'perfcron_test_handled' );
		add_action( 'perfcron_test_handled', '__return_null' );
	}

	/**
	 * Rows for the given filters.
	 *
	 * @param string $status Status filter.
	 * @param string $owner  Owner type filter.
	 * @param string $search Hook search.
	 * @return array<int, array<string, mixed>>
	 */
	private function rows( string $status = '', string $owner = '', string $search = '' ): array {
		return iterator_to_array( ( new EventRows( new CronReader(), new OwnerResolver() ) )->rows( $status, $owner, $search ), false );
	}

	public function test_rows_carry_every_field_soonest_first(): void {
		$next = time() + 3600;
		wp_schedule_event( $next, 'hourly', 'perfcron_test_handled', array( 'x', 2 ) );
		wp_schedule_single_event( time() - 600, 'perfcron_test_nobody' );

		$rows = $this->rows();

		$this->assertCount( 2, $rows );
		$this->assertSame(
			array( 'hook', 'owner', 'also', 'status', 'next_run', 'next_run_relative', 'recurrence', 'args', 'owner_type', 'owner_slug', 'timestamp', 'schedule', 'interval', 'key' ),
			array_keys( $rows[0] )
		);

		$this->assertSame( 'perfcron_test_nobody', $rows[0]['hook'] );
		$this->assertSame( 'orphaned', $rows[0]['status'] );
		$this->assertSame( 'Orphaned: nothing handles this event', $rows[0]['owner'] );
		$this->assertSame( '10 minutes ago', $rows[0]['next_run_relative'] );
		$this->assertSame( 'Non-repeating', $rows[0]['recurrence'] );
		$this->assertSame( '', $rows[0]['schedule'] );
		$this->assertNull( $rows[0]['interval'] );

		$this->assertSame( 'perfcron_test_handled', $rows[1]['hook'] );
		$this->assertSame( 'scheduled', $rows[1]['status'] );
		$this->assertSame( 'WordPress core', $rows[1]['owner'] );
		$this->assertSame( 'core', $rows[1]['owner_type'] );
		$this->assertSame( wp_date( 'Y-m-d H:i:s T', $next ), $rows[1]['next_run'] );
		$this->assertSame( 'in 1 hour', $rows[1]['next_run_relative'] );
		$this->assertSame( 'hourly', $rows[1]['recurrence'] );
		$this->assertSame( 'hourly', $rows[1]['schedule'] );
		$this->assertSame( HOUR_IN_SECONDS, $rows[1]['interval'] );
		$this->assertSame( array( 'x', 2 ), $rows[1]['args'] );
		$this->assertSame( $next, $rows[1]['timestamp'] );
		$this->assertStringStartsWith( $next . ':perfcron_test_handled:', $rows[1]['key'] );
	}

	public function test_filters_by_status_owner_and_search(): void {
		wp_schedule_single_event( time() - HOUR_IN_SECONDS, 'perfcron_test_handled' );
		wp_schedule_single_event( time() + 60, 'perfcron_test_nobody' );
		wp_schedule_single_event( time() + 120, 'perfcron_test_handled', array( 'later' ) );

		$this->assertSame( array( 'perfcron_test_handled' ), array_column( $this->rows( 'overdue' ), 'hook' ) );
		$this->assertSame( array( 'perfcron_test_nobody' ), array_column( $this->rows( '', 'orphaned' ), 'hook' ) );
		$this->assertCount( 2, $this->rows( '', 'core' ) );
		$this->assertCount( 2, $this->rows( '', '', 'HANDLED' ) );
		$this->assertSame( array(), $this->rows( 'paused' ) );
	}

	/**
	 * #228: rows come one at a time, so the command never holds every row next to the cron array,
	 * and `--format=count` counts the same events without building rows.
	 */
	public function test_rows_are_yielded_one_at_a_time_and_count_matches(): void {
		wp_schedule_single_event( time() - HOUR_IN_SECONDS, 'perfcron_test_handled' );
		wp_schedule_single_event( time() + 60, 'perfcron_test_nobody' );
		wp_schedule_single_event( time() + 120, 'perfcron_test_handled', array( 'later' ) );
		$events = new EventRows( new CronReader(), new OwnerResolver() );

		$rows = $events->rows();
		$this->assertInstanceOf( \Generator::class, $rows );
		$this->assertSame( 'perfcron_test_handled', $rows->current()['hook'] );

		$this->assertSame( 3, $events->count() );
		$this->assertSame( 2, $events->count( '', '', 'handled' ) );
		$this->assertSame( 1, $events->count( 'overdue' ) );
		$this->assertSame( 0, $events->count( 'paused' ) );
	}
}
