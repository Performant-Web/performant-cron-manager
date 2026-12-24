<?php
/**
 * SPEC §8 F5, §9 components 8 and 13, §10: batched, resumable Action Scheduler clean-up
 * (POST /as/cleanup), through Action Scheduler's store.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The test backdates rows it made; the plugin never does SQL on AS tables.

namespace Performant\CronManager\Tests;

use ActionScheduler;
use Performant\CronManager\ActionSchedulerAdapter;
use Performant\CronManager\Core\RunLog\RunLog;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Covers ActionSchedulerAdapter's clean-up and POST performant-cron/v1/as/cleanup.
 */
class AsCleanupTest extends WP_UnitTestCase {

	private const FINISHED = array( 'complete', 'failed', 'canceled' );

	public function set_up() {
		parent::set_up();
		$this->empty_action_tables();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Start with no Action Scheduler rows, so a large fixture on the shared site can't change the counts.
	 * DELETE, not TRUNCATE: it is rolled back with the test's transaction.
	 */
	private function empty_action_tables(): void {
		global $wpdb;
		foreach ( array( 'actionscheduler_logs', 'actionscheduler_actions', 'actionscheduler_claims' ) as $table ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Fixed table names, test setup.
		}
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Make an action with $status, last changed $age_days ago, and return its id.
	 *
	 * @param string $status   Action Scheduler status.
	 * @param int    $age_days Days since its last attempt.
	 */
	private function action( string $status, int $age_days ): int {
		global $wpdb;
		$id   = (int) as_schedule_single_action( time() - $age_days * DAY_IN_SECONDS, 'perfcron_test_cleanup', array( wp_rand() ), 'perfcron-test' );
		$when = gmdate( 'Y-m-d H:i:s', time() - $age_days * DAY_IN_SECONDS );
		$wpdb->update(
			$wpdb->prefix . 'actionscheduler_actions',
			array(
				'status'             => $status,
				'last_attempt_gmt'   => $when,
				'last_attempt_local' => $when,
			),
			array( 'action_id' => $id )
		);
		return $id;
	}

	/**
	 * Whether the action still exists.
	 *
	 * @param int $id Action id.
	 */
	private function exists( int $id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE action_id = %d", $id ) );
	}

	/**
	 * Send POST /as/cleanup.
	 *
	 * @param array<string, mixed> $params Body.
	 * @param bool                 $nonce  Whether to send a valid nonce.
	 * @return \WP_REST_Response
	 */
	private function post( array $params, bool $nonce = true ) {
		$request = new WP_REST_Request( 'POST', '/performant-cron/v1/as/cleanup' );
		$request->set_body_params( $params );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		return rest_do_request( $request );
	}

	public function test_deletes_only_finished_actions_older_than_the_cutoff(): void {
		$old     = array( $this->action( 'complete', 10 ), $this->action( 'failed', 10 ), $this->action( 'canceled', 10 ) );
		$keep    = array(
			$this->action( 'complete', 2 ),
			$this->action( 'pending', 10 ),
			$this->action( 'in-progress', 10 ),
		);
		$adapter = new ActionSchedulerAdapter();
		$cutoff  = time() - 7 * DAY_IN_SECONDS;
		$before  = $adapter->cleanup_count( self::FINISHED, $cutoff );

		// Asking for pending and in-progress is ignored: they are never deleted.
		$deleted = $adapter->cleanup_batch( array_merge( self::FINISHED, array( 'pending', 'in-progress' ) ), $cutoff );

		$this->assertSame( $before, $deleted );
		foreach ( $old as $id ) {
			$this->assertFalse( $this->exists( $id ), "old finished action $id is deleted" );
		}
		foreach ( $keep as $id ) {
			$this->assertTrue( $this->exists( $id ), "action $id is kept" );
		}
	}

	public function test_only_the_asked_statuses_are_deleted(): void {
		$complete = $this->action( 'complete', 10 );
		$failed   = $this->action( 'failed', 10 );

		( new ActionSchedulerAdapter() )->cleanup_batch( array( 'complete' ), time() - DAY_IN_SECONDS );

		$this->assertFalse( $this->exists( $complete ) );
		$this->assertTrue( $this->exists( $failed ) );
	}

	public function test_deleting_also_removes_the_actions_log_rows(): void {
		global $wpdb;
		$id = $this->action( 'complete', 10 );
		ActionScheduler::logger()->log( $id, 'perfcron test entry' );

		( new ActionSchedulerAdapter() )->cleanup_batch( array( 'complete' ), time() - DAY_IN_SECONDS );

		$logs = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_logs WHERE action_id = %d", $id ) );
		$this->assertSame( 0, $logs );
	}

	public function test_batches_are_at_most_500_and_repeated_calls_finish(): void {
		$start = (int) $this->post(
			array(
				'statuses' => self::FINISHED,
				'dry_run'  => true,
			)
		)->get_data()['remaining'];
		for ( $i = 0; $i < ActionSchedulerAdapter::CLEANUP_BATCH + 3; $i++ ) {
			$this->action( 'complete', 30 );
		}
		$total = $start + ActionSchedulerAdapter::CLEANUP_BATCH + 3;

		$first = $this->post( array( 'statuses' => self::FINISHED ) )->get_data();
		$this->assertSame( ActionSchedulerAdapter::CLEANUP_BATCH, $first['deleted'] );
		$this->assertSame( $total - ActionSchedulerAdapter::CLEANUP_BATCH, $first['remaining'] );

		// Stop here, then resume with the cutoff the first call returned.
		$calls = 1;
		$data  = $first;
		while ( $data['remaining'] > 0 && $calls < 10 ) {
			$data = $this->post(
				array(
					'statuses' => self::FINISHED,
					'cutoff'   => $first['cutoff'],
				)
			)->get_data();
			$this->assertLessThanOrEqual( ActionSchedulerAdapter::CLEANUP_BATCH, $data['deleted'] );
			++$calls;
		}
		$this->assertSame( 0, $data['remaining'] );
	}

	public function test_dry_run_counts_without_deleting(): void {
		$id   = $this->action( 'failed', 40 );
		$data = $this->post(
			array(
				'statuses'        => array( 'failed' ),
				'older_than_days' => 30,
				'dry_run'         => true,
			)
		)->get_data();

		$this->assertSame( 0, $data['deleted'] );
		$this->assertGreaterThanOrEqual( 1, $data['remaining'] );
		$this->assertTrue( $this->exists( $id ) );
	}

	public function test_default_age_is_seven_days(): void {
		$recent = $this->action( 'complete', 5 );
		$old    = $this->action( 'complete', 8 );

		$before = time();
		$data   = $this->post( array( 'statuses' => array( 'complete' ) ) )->get_data();
		$after  = time();

		$this->assertTrue( $this->exists( $recent ) );
		$this->assertFalse( $this->exists( $old ) );
		// The call takes seconds on a site with the large fixture: the cutoff is somewhere in its own window.
		$this->assertGreaterThanOrEqual( $before - 7 * DAY_IN_SECONDS, $data['cutoff'] );
		$this->assertLessThanOrEqual( $after - 7 * DAY_IN_SECONDS, $data['cutoff'] );
	}

	public function test_each_batch_is_logged(): void {
		global $wpdb;
		// A real table, as in LogRouteTest: SHOW TABLES misses the suite's temporary tables before MariaDB 11.2.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$log = new RunLog( $wpdb );
		$log->drop_table();
		$log->create_table();
		$this->action( 'complete', 10 );

		$this->post( array( 'statuses' => array( 'complete' ) ) );

		$row = $wpdb->get_row( "SELECT hook, status, context, error FROM {$wpdb->prefix}perfcron_log WHERE context = 'as_cleanup' ORDER BY id DESC LIMIT 1", ARRAY_A );
		$log->drop_table();
		$log->create_table();
		$this->assertNotNull( $row );
		$this->assertSame( 'action_scheduler_cleanup', $row['hook'] );
		$this->assertSame( 'ok', $row['status'] );
		// A row with `error` set reads as a failure on the Log tab and in Copy diagnostics.
		$this->assertNull( $row['error'] );
	}

	public function test_a_cutoff_newer_than_one_day_is_clamped(): void {
		$hour   = $this->action( 'complete', 0 );
		$twelve = $this->action( 'failed', 0 );
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'actionscheduler_actions', array( 'last_attempt_gmt' => gmdate( 'Y-m-d H:i:s', time() - 12 * HOUR_IN_SECONDS ) ), array( 'action_id' => $twelve ) );
		$old = $this->action( 'complete', 2 );

		foreach ( array( time() + DAY_IN_SECONDS, time(), time() - HOUR_IN_SECONDS ) as $cutoff ) {
			$data = $this->post(
				array(
					'statuses' => self::FINISHED,
					'cutoff'   => $cutoff,
				)
			)->get_data();
			$this->assertLessThanOrEqual( time() - DAY_IN_SECONDS, $data['cutoff'] );
		}

		$this->assertTrue( $this->exists( $hour ), 'an action finished now is kept' );
		$this->assertTrue( $this->exists( $twelve ), 'an action finished 12 hours ago is kept' );
		$this->assertFalse( $this->exists( $old ), 'an action finished 2 days ago is deleted' );
	}

	public function test_resending_the_cutoff_does_not_grow_the_set(): void {
		$this->action( 'complete', 10 );
		$first = $this->post(
			array(
				'statuses' => array( 'complete' ),
				'dry_run'  => true,
			)
		)->get_data();
		$this->action( 'complete', 6 );

		$again = $this->post(
			array(
				'statuses' => array( 'complete' ),
				'cutoff'   => $first['cutoff'],
				'dry_run'  => true,
			)
		)->get_data();

		$this->assertSame( $first['remaining'], $again['remaining'] );
	}

	public function test_refuses_while_a_queue_runner_holds_the_lock(): void {
		$id = $this->action( 'complete', 10 );
		ActionScheduler::lock()->set( 'async-request-runner' );

		$response = $this->post( array( 'statuses' => array( 'complete' ) ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfcron_as_locked', $response->get_data()['code'] );
		$this->assertTrue( $this->exists( $id ) );
	}

	public function test_pending_is_not_an_allowed_status(): void {
		$response = $this->post( array( 'statuses' => array( 'pending' ) ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'statuses', $response->get_data()['data']['field'] );
	}

	public function test_statuses_are_required_and_age_is_at_least_one_day(): void {
		$this->assertSame( 400, $this->post( array() )->get_status() );
		$this->assertSame(
			400,
			$this->post(
				array(
					'statuses'        => array( 'complete' ),
					'older_than_days' => 0,
				)
			)->get_status()
		);
	}

	public function test_editor_is_forbidden_and_nonce_is_required(): void {
		$this->assertSame( 403, $this->post( array( 'statuses' => array( 'complete' ) ), false )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->post( array( 'statuses' => array( 'complete' ) ) )->get_status() );
	}
}
