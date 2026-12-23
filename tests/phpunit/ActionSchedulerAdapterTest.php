<?php
/**
 * SPEC §8 F5, §9 component 8: detect Action Scheduler, counts by status, past-due count,
 * and the past-due and failed lists (#124).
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
	 * @param string $group     Group slug; empty for none.
	 */
	private function action( int $timestamp, string $hook = 'perfcron_test_as', string $group = 'perfcron-test' ): int {
		return (int) as_schedule_single_action( $timestamp, $hook, array( wp_rand() ), $group );
	}

	/**
	 * Mark an action failed, optionally logging $messages against it first (oldest first).
	 *
	 * @param int      $id       Action id.
	 * @param string[] $messages Log messages to add before failing it.
	 */
	private function failed_action( int $id, array $messages = array() ): int {
		ActionScheduler::store()->mark_failure( $id );
		if ( $messages ) {
			global $wpdb;
			// Our own fixture rows: a clean log, then dated entries so "last" is unambiguous.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test fixture rows.
			$wpdb->delete( $wpdb->actionscheduler_logs, array( 'action_id' => $id ) );
			foreach ( $messages as $i => $message ) {
				ActionScheduler::logger()->log( $id, $message, as_get_datetime_object( time() - 100 + $i ) );
			}
		}
		return $id;
	}

	/**
	 * The ids of a list's rows, in order.
	 *
	 * @param array{rows: array<int, array<string, mixed>>, total: int} $result A list result.
	 * @return int[]
	 */
	private static function ids( array $result ): array {
		return array_map( static fn( array $row ): int => $row['id'], $result['rows'] );
	}

	/**
	 * Paging arguments.
	 *
	 * @param int $per_page Rows per page.
	 * @param int $page     Page number.
	 * @return array{per_page: int, page: int}
	 */
	private static function paging( int $per_page, int $page ): array {
		return array(
			'per_page' => $per_page,
			'page'     => $page,
		);
	}

	/**
	 * Queries run by $call.
	 *
	 * @param callable $call What to measure.
	 */
	private static function queries( callable $call ): int {
		global $wpdb;
		$before = $wpdb->num_queries;
		$call();
		return $wpdb->num_queries - $before;
	}

	/**
	 * Remove every action so list totals are exact.
	 */
	private function empty_store(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test fixture rows.
		$wpdb->query( "DELETE FROM {$wpdb->actionscheduler_actions}" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test fixture rows.
		$wpdb->query( "DELETE FROM {$wpdb->actionscheduler_logs}" );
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

	public function test_past_due_list_holds_pending_actions_older_than_ten_minutes_oldest_first() {
		$this->empty_store();
		$store  = ActionScheduler::store();
		$day    = $this->action( time() - DAY_IN_SECONDS, 'perfcron_a' );
		$eleven = $this->action( time() - 11 * MINUTE_IN_SECONDS, 'perfcron_b', '' );
		$this->action( time() - 9 * MINUTE_IN_SECONDS );   // Late, but within 10 minutes.
		$this->action( time() + HOUR_IN_SECONDS );         // Not due yet.
		$this->failed_action( $this->action( time() - DAY_IN_SECONDS ) );
		$store->mark_complete( $this->action( time() - DAY_IN_SECONDS ) );

		$list = $this->adapter->past_due();

		$this->assertSame( 2, $list['total'] );
		$this->assertSame( array( $day, $eleven ), self::ids( $list ) );
		$row = $list['rows'][1];
		$this->assertSame( array( 'id', 'hook', 'group', 'args', 'scheduled' ), array_keys( $row ) );
		$this->assertSame( 'perfcron_b', $row['hook'] );
		$this->assertSame( '', $row['group'], 'No group is an empty string' );
		$this->assertIsArray( $row['args'] );
		$this->assertEqualsWithDelta( time() - 11 * MINUTE_IN_SECONDS, $row['scheduled'], 2 );
		$this->assertSame( 'perfcron-test', $list['rows'][0]['group'] );
	}

	public function test_failed_list_is_newest_first_with_the_last_log_message() {
		$this->empty_store();
		$old    = $this->failed_action( $this->action( time() - 2 * DAY_IN_SECONDS ), array( 'started', 'first error', 'final error' ) );
		$new    = $this->failed_action( $this->action( time() - HOUR_IN_SECONDS ) );
		$silent = $this->failed_action( $this->action( time() - DAY_IN_SECONDS ), array() );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test fixture rows.
		$wpdb->delete( $wpdb->actionscheduler_logs, array( 'action_id' => $silent ) );
		$this->action( time() - DAY_IN_SECONDS ); // Pending: not in the list.

		$list = $this->adapter->failed();

		$this->assertSame( 3, $list['total'] );
		$this->assertSame( array( $new, $silent, $old ), self::ids( $list ) );
		$this->assertSame( array( 'id', 'hook', 'group', 'args', 'scheduled', 'last_log' ), array_keys( $list['rows'][0] ) );
		$this->assertNull( $list['rows'][1]['last_log'], 'No log entries: null' );
		$this->assertSame( 'final error', $list['rows'][2]['last_log'] );
	}

	public function test_group_and_hook_filters_narrow_rows_and_total() {
		$this->empty_store();
		$a1 = $this->failed_action( $this->action( time() - DAY_IN_SECONDS, 'perfcron_a', 'perfcron-one' ) );
		$a2 = $this->failed_action( $this->action( time() - DAY_IN_SECONDS + 1, 'perfcron_a', 'perfcron-two' ) );
		$b1 = $this->failed_action( $this->action( time() - DAY_IN_SECONDS + 2, 'perfcron_b', 'perfcron-one' ) );
		$this->action( time() - DAY_IN_SECONDS, 'perfcron_a', 'perfcron-one' );
		$this->action( time() - DAY_IN_SECONDS + 1, 'perfcron_b', 'perfcron-two' );

		$this->assertSame( array( $b1, $a1 ), self::ids( $this->adapter->failed( array( 'group' => 'perfcron-one' ) ) ) );
		$this->assertSame( array( $a2, $a1 ), self::ids( $this->adapter->failed( array( 'hook' => 'perfcron_a' ) ) ) );
		$both = $this->adapter->failed(
			array(
				'hook'  => 'perfcron_a',
				'group' => 'perfcron-two',
			)
		);
		$this->assertSame( array( $a2 ), self::ids( $both ) );
		$this->assertSame( 1, $both['total'] );
		$empty_hook = array(
			'group' => 'perfcron-one',
			'hook'  => '',
		);
		$this->assertSame( 1, $this->adapter->past_due( $empty_hook )['total'], 'An empty filter is no filter' );
		$this->assertSame( 1, $this->adapter->past_due( array( 'hook' => 'perfcron_b' ) )['total'] );
		$this->assertSame( 0, $this->adapter->past_due( array( 'group' => 'no-such-group' ) )['total'] );
	}

	public function test_paging_returns_the_right_slice_and_the_full_total() {
		$this->empty_store();
		$ids = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = $this->action( time() - DAY_IN_SECONDS + $i * 60 );
		}

		$page2 = $this->adapter->past_due( self::paging( 2, 2 ) );
		$this->assertSame( array_slice( $ids, 2, 2 ), self::ids( $page2 ) );
		$this->assertSame( 5, $page2['total'] );

		$past_end = $this->adapter->past_due( self::paging( 2, 9 ) );
		$this->assertSame( array(), $past_end['rows'] );
		$this->assertSame( 5, $past_end['total'] );

		$this->assertCount( 5, $this->adapter->past_due( array( 'per_page' => 0 ) )['rows'], 'per_page under 1 falls back to the default (50)' );
		$this->assertSame( array_slice( $ids, 0, 2 ), self::ids( $this->adapter->past_due( self::paging( 2, 0 ) ) ), 'page under 1 is page 1' );
	}

	public function test_per_page_is_capped_at_one_hundred() {
		$this->assertSame( 100, ActionSchedulerAdapter::list_args( array( 'per_page' => 5000 ) )['per_page'] );
		$this->assertSame( 50, ActionSchedulerAdapter::list_args( array() )['per_page'] );
		$this->assertSame( 1, ActionSchedulerAdapter::list_args( array( 'page' => -3 ) )['page'] );
	}

	public function test_queries_do_not_grow_with_per_page() {
		$this->empty_store();
		for ( $i = 0; $i < 3; $i++ ) {
			$this->action( time() - DAY_IN_SECONDS );
			$this->failed_action( $this->action( time() - DAY_IN_SECONDS ), array( 'boom' ) );
		}

		$small = self::queries( fn() => $this->adapter->past_due( array( 'per_page' => 10 ) ) );
		$large = self::queries( fn() => $this->adapter->past_due( array( 'per_page' => 100 ) ) );
		$this->assertSame( $small, $large, 'A larger per_page with the same rows runs no extra queries' );

		// Each row costs Action Scheduler's fetch_action() (no batch fetch exists; the hybrid
		// store adds a status lookup), the same for both lists. Failed rows add one log lookup.
		$failed = self::queries( fn() => $this->adapter->failed( array( 'per_page' => 100 ) ) );
		$this->assertSame( $small + 3, $failed );
	}

	public function test_failed_since_counts_only_actions_last_attempted_since_then() {
		// Action Scheduler filters on the last attempt with `modified`: an unknown key is dropped, and then every failure counted (#381).
		$this->empty_store();
		global $wpdb;
		foreach ( array( 2 * DAY_IN_SECONDS, HOUR_IN_SECONDS ) as $age ) {
			$id = $this->failed_action( $this->action( time() - $age ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test fixture row: when it was last attempted.
			$wpdb->update( $wpdb->actionscheduler_actions, array( 'last_attempt_gmt' => gmdate( 'Y-m-d H:i:s', time() - $age ) ), array( 'action_id' => $id ) );
		}

		$this->assertSame( 1, $this->adapter->failed_since( time() - DAY_IN_SECONDS ) );
		$this->assertSame( 2, $this->adapter->failed_since( time() - 3 * DAY_IN_SECONDS ) );
	}
}
