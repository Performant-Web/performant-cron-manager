<?php
/**
 * SPEC §8 F5, §9 component 8: detect Action Scheduler, counts by status, past-due count.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use ActionScheduler;
use Performant\CronManager\ActionSchedulerAdapter;
use WP_UnitTestCase;

/**
 * Covers ActionSchedulerAdapter's detection and counts.
 */
class ActionSchedulerAdapterTest extends WP_UnitTestCase {

	/**
	 * Adapter under test.
	 *
	 * @var ActionSchedulerAdapter
	 */
	private ActionSchedulerAdapter $adapter;

	public function set_up() {
		parent::set_up();
		$this->assertTrue( class_exists( ActionScheduler::class ), 'Action Scheduler is installed in the dev image and CI' );
		$this->adapter = new ActionSchedulerAdapter();
	}

	/**
	 * Schedule a single action at $timestamp in the fixture group and return its id.
	 *
	 * @param int    $timestamp When it is due (UTC).
	 * @param string $hook      Hook name.
	 */
	private function action( int $timestamp, string $hook = 'perfcron_test_as' ): int {
		return (int) as_schedule_single_action( $timestamp, $hook, array( wp_rand() ), 'perfcron-test' );
	}

	public function test_detects_action_scheduler() {
		$this->assertTrue( $this->adapter->is_available() );
	}

	public function test_counts_every_status_with_zeros_for_empty_ones() {
		$before = $this->adapter->counts();
		$this->assertSame( ActionSchedulerAdapter::STATUSES, array_keys( $before ) );

		$store = ActionScheduler::store();
		$this->action( time() + HOUR_IN_SECONDS );
		$this->action( time() + HOUR_IN_SECONDS );
		$store->mark_complete( $this->action( time() - DAY_IN_SECONDS ) );
		$store->mark_failure( $this->action( time() - DAY_IN_SECONDS ) );
		$store->cancel_action( $this->action( time() + DAY_IN_SECONDS ) );

		$after = $this->adapter->counts();
		$delta = array();
		foreach ( ActionSchedulerAdapter::STATUSES as $status ) {
			$delta[ $status ] = $after[ $status ] - $before[ $status ];
			$this->assertIsInt( $after[ $status ] );
		}
		$this->assertSame(
			array(
				'pending'     => 2,
				'in-progress' => 0,
				'complete'    => 1,
				'failed'      => 1,
				'canceled'    => 1,
			),
			$delta
		);
	}

	public function test_past_due_is_pending_more_than_ten_minutes_late() {
		$before = $this->adapter->past_due_count();
		$store  = ActionScheduler::store();

		$this->action( time() - 11 * MINUTE_IN_SECONDS );  // Past due.
		$this->action( time() - DAY_IN_SECONDS );          // Past due.
		$this->action( time() - 9 * MINUTE_IN_SECONDS );   // Late, but within 10 minutes.
		$this->action( time() + HOUR_IN_SECONDS );         // Not due yet.
		$store->mark_failure( $this->action( time() - DAY_IN_SECONDS ) ); // Not pending.
		$store->mark_complete( $this->action( time() - DAY_IN_SECONDS ) ); // Not pending.

		$this->assertSame( 2, $this->adapter->past_due_count() - $before );
	}

	public function test_summary_combines_counts_and_past_due() {
		$this->action( time() - HOUR_IN_SECONDS );

		$summary = $this->adapter->summary();

		$this->assertTrue( $summary['available'] );
		$this->assertSame( $this->adapter->counts(), $summary['counts'] );
		$this->assertSame( $this->adapter->past_due_count(), $summary['past_due'] );
		$this->assertGreaterThanOrEqual( 1, $summary['past_due'] );
		$this->assertSame( 600, $summary['past_due_after'] );
	}

	public function test_summary_without_action_scheduler() {
		$adapter = new ActionSchedulerAdapter( static fn(): bool => false );

		$this->assertFalse( $adapter->is_available() );
		$this->assertSame(
			array(
				'available'      => false,
				'counts'         => null,
				'past_due'       => null,
				'past_due_after' => 600,
			),
			$adapter->summary()
		);
	}
}
