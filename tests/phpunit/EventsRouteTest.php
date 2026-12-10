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
