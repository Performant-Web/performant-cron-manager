<?php
/**
 * SPEC §8 F2, §9 (RestController): GET /events with owner, status, filters and search.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Covers GET performant-cron/v1/events.
 */
class EventsRouteTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		_set_cron_array( array() );
		remove_all_actions( 'perfcron_test_handled' );
		add_action( 'perfcron_test_handled', static function (): void {} );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Send GET /events.
	 *
	 * @param array<string, string> $params Query params.
	 * @return \WP_REST_Response
	 */
	private function get( array $params = array() ) {
		$request = new WP_REST_Request( 'GET', '/performant-cron/v1/events' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_query_params( $params );
		return rest_do_request( $request );
	}

	public function test_lists_events_with_owner_status_and_times(): void {
		wp_schedule_event( time() + 3600, 'hourly', 'perfcron_test_handled', array( 'x' ) );
		wp_schedule_single_event( time() - 600, 'perfcron_test_nobody' );

		$response = $this->get();
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 2, $data['total'] );

		$by_hook = array_column( $data['events'], null, 'hook' );
		$this->assertSame( 'scheduled', $by_hook['perfcron_test_handled']['status'] );
		$this->assertSame( 'plugin', $by_hook['perfcron_test_handled']['owner']['type'] );
		$this->assertSame( 'hourly', $by_hook['perfcron_test_handled']['schedule'] );
		$this->assertSame( array( 'x' ), $by_hook['perfcron_test_handled']['args'] );
		$this->assertNotEmpty( $by_hook['perfcron_test_handled']['next_run_local'] );
		$this->assertNotEmpty( $by_hook['perfcron_test_handled']['next_run_relative'] );

		$this->assertSame( 'orphaned', $by_hook['perfcron_test_nobody']['status'] );
		$this->assertSame( 'Orphaned: nothing handles this event', $by_hook['perfcron_test_nobody']['owner']['label'] );
	}

	public function test_overdue_and_paused_statuses(): void {
		wp_schedule_single_event( time() - 3600, 'perfcron_test_handled', array( 'late' ) );
		wp_schedule_single_event( time() + 3600, 'perfcron_test_handled', array( 'held' ) );
		update_option( 'perfcron_paused_hooks', array( \Performant\CronManager\CronReader::pause_key( 'perfcron_test_handled', array( 'held' ) ) ), false );

		$by_args = array();
		foreach ( $this->get()->get_data()['events'] as $event ) {
			$by_args[ $event['args'][0] ] = $event['status'];
		}
		$this->assertSame( 'overdue', $by_args['late'] );
		$this->assertSame( 'paused', $by_args['held'] );
	}

	/**
	 * Overdue means more than 10 minutes past due, as in WP Crontrol (Mike's decision on #39).
	 */
	public function test_overdue_waits_ten_minutes_past_due(): void {
		wp_schedule_single_event( time() - 9 * MINUTE_IN_SECONDS, 'perfcron_test_handled', array( 'nine' ) );
		wp_schedule_single_event( time() - 11 * MINUTE_IN_SECONDS, 'perfcron_test_handled', array( 'eleven' ) );

		$by_args = $this->statuses_by_first_arg();
		$this->assertSame( 'scheduled', $by_args['nine'] );
		$this->assertSame( 'overdue', $by_args['eleven'] );
		$this->assertSame( 1, $this->get( array( 'status' => 'overdue' ) )->get_data()['total'] );
	}

	public function test_overdue_grace_is_filterable(): void {
		wp_schedule_single_event( time() - 2 * MINUTE_IN_SECONDS, 'perfcron_test_handled', array( 'two' ) );
		wp_schedule_single_event( time() - 30, 'perfcron_test_handled', array( 'half' ) );
		$grace = static fn (): int => MINUTE_IN_SECONDS;
		add_filter( 'perfcron_overdue_grace', $grace );

		$by_args = $this->statuses_by_first_arg();
		remove_filter( 'perfcron_overdue_grace', $grace );
		$this->assertSame( 'overdue', $by_args['two'] );
		$this->assertSame( 'scheduled', $by_args['half'] );
	}

	public function test_negative_overdue_grace_counts_as_zero(): void {
		wp_schedule_single_event( time() - 5, 'perfcron_test_handled', array( 'just' ) );
		$grace = static fn (): int => -600;
		add_filter( 'perfcron_overdue_grace', $grace );

		$by_args = $this->statuses_by_first_arg();
		remove_filter( 'perfcron_overdue_grace', $grace );
		$this->assertSame( 'overdue', $by_args['just'] );
	}

	/**
	 * Status of each listed event, keyed by its first argument.
	 *
	 * @return array<string, string>
	 */
	private function statuses_by_first_arg(): array {
		$by_args = array();
		foreach ( $this->get()->get_data()['events'] as $event ) {
			$by_args[ $event['args'][0] ] = $event['status'];
		}
		return $by_args;
	}

	public function test_filters_by_status_owner_and_search(): void {
		wp_schedule_single_event( time() + 60, 'perfcron_test_handled' );
		wp_schedule_single_event( time() + 61, 'perfcron_test_nobody' );
		wp_schedule_single_event( time() + 62, 'wp_version_check' );

		$this->assertSame( 1, $this->get( array( 'status' => 'orphaned' ) )->get_data()['total'] );
		$this->assertSame( 1, $this->get( array( 'owner' => 'core' ) )->get_data()['total'] );
		$this->assertSame( 1, $this->get( array( 'owner' => 'orphaned' ) )->get_data()['total'] );
		$this->assertSame( 1, $this->get( array( 'search' => 'NOBODY' ) )->get_data()['total'] );
		$this->assertSame( 3, $this->get()->get_data()['total'] );
	}

	public function test_paginates_and_keeps_the_filtered_total(): void {
		for ( $i = 0; $i < 7; $i++ ) {
			wp_schedule_single_event( time() + 60 + $i, 'perfcron_test_handled', array( $i ) );
		}
		wp_schedule_single_event( time() + 30, 'perfcron_test_nobody' );

		$first = $this->get( array( 'per_page' => '3' ) )->get_data();
		$this->assertSame( 8, $first['total'] );
		$this->assertSame( 1, $first['page'] );
		$this->assertSame( 3, $first['per_page'] );
		$this->assertSame( 3, $first['pages'] );
		$this->assertCount( 3, $first['events'] );
		$this->assertSame( 'perfcron_test_nobody', $first['events'][0]['hook'], 'Soonest first, across pages.' );

		$last = $this->get(
			array(
				'per_page' => '3',
				'page'     => '3',
			)
		)->get_data();
		$this->assertSame( array( array( 5 ), array( 6 ) ), array_column( $last['events'], 'args' ) );

		$filtered = $this->get(
			array(
				'status'   => 'scheduled',
				'per_page' => '5',
				'page'     => '2',
			)
		)->get_data();
		$this->assertSame( 7, $filtered['total'] );
		$this->assertCount( 2, $filtered['events'] );

		$this->assertSame( array(), $this->get( array( 'page' => '9' ) )->get_data()['events'] );
	}

	public function test_per_page_defaults_and_is_capped(): void {
		$data = $this->get()->get_data();
		$this->assertSame( 50, $data['per_page'] );
		$this->assertSame( 1, $data['page'] );
		$this->assertSame( 0, $data['pages'] );
		$this->assertSame( 400, $this->get( array( 'per_page' => '101' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'per_page' => '0' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'page' => '0' ) )->get_status() );
	}

	public function test_a_bad_filter_value_is_rejected(): void {
		$this->assertSame( 400, $this->get( array( 'status' => 'nonsense' ) )->get_status() );
	}

	public function test_requires_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get()->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get()->get_status() );
	}
}
