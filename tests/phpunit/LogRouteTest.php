<?php
/**
 * SPEC §8 F6, §9 (RestController, RunLog): GET performant-cron/v1/log with filters, paging and validation.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Covers GET performant-cron/v1/log.
 */
class LogRouteTest extends WP_UnitTestCase {

	/**
	 * The run log the route reads.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	public function set_up() {
		parent::set_up();
		global $wpdb, $wp_rest_server;
		// A real table, not the test suite's temporary one (see TickRecorderTest for why).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log = new RunLog( $wpdb );
		$this->log->drop_table();
		$this->log->create_table();

		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
		// After the rollback: DROP TABLE commits, which would keep the test's writes.
		$this->log->drop_table();
	}

	/**
	 * Store one run in the log.
	 *
	 * @param string      $hook    Hook name.
	 * @param string      $started Start time, UTC, as the table stores it.
	 * @param string      $status  ok or failed.
	 * @param string|null $error   Error message.
	 */
	private function log_run( string $hook, string $started, string $status = 'ok', ?string $error = null ): void {
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => $hook,
				'owner'       => 'plugin-x',
				'started_at'  => $started,
				'duration_ms' => 12,
				'peak_mem_kb' => 2048,
				'status'      => $status,
				'error'       => $error,
				'context'     => 'cron',
			)
		);
	}

	/**
	 * Send GET /log.
	 *
	 * @param array<string, string> $params Query params.
	 * @return \WP_REST_Response
	 */
	private function get( array $params = array() ) {
		$request = new WP_REST_Request( 'GET', '/performant-cron/v1/log' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_query_params( $params );
		return rest_do_request( $request );
	}

	public function test_returns_rows_newest_first_with_site_local_time(): void {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$this->log_run( 'perfcron_test_old', '2026-12-01 10:00:00' );
		$this->log_run( 'perfcron_test_new', '2026-12-02 10:00:00', 'failed', 'Boom in plugin.php:12' );

		$data = $this->get()->get_data();
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( array( 'perfcron_test_new', 'perfcron_test_old' ), array_column( $data['rows'], 'hook' ) );

		$new = $data['rows'][0];
		$this->assertSame( 'failed', $new['status'] );
		$this->assertSame( 'Boom in plugin.php:12', $new['error'] );
		$this->assertSame( 'plugin-x', $new['owner'] );
		$this->assertSame( 12, $new['duration_ms'] );
		$this->assertSame( 2048, $new['peak_mem_kb'] );
		$this->assertSame( 'cron', $new['context'] );
		$this->assertSame( strtotime( '2026-12-02 10:00:00 UTC' ), $new['started'] );
		// Auckland is UTC+13 in December: the screen shows the site's clock, not UTC.
		$this->assertStringStartsWith( '2026-12-02 23:00:00', $new['started_local'] );
		$this->assertNull( $data['rows'][1]['error'] );
	}

	public function test_filters_by_hook_and_status(): void {
		$this->log_run( 'perfcron_test_a', '2026-12-01 10:00:00' );
		$this->log_run( 'perfcron_test_a', '2026-12-01 11:00:00', 'failed', 'x' );
		$this->log_run( 'perfcron_test_b', '2026-12-01 12:00:00' );

		$this->assertSame( 2, $this->get( array( 'hook' => 'perfcron_test_a' ) )->get_data()['total'] );
		$this->assertSame( 1, $this->get( array( 'status' => 'failed' ) )->get_data()['total'] );

		$both = $this->get(
			array(
				'hook'   => 'perfcron_test_a',
				'status' => 'ok',
			)
		)->get_data();
		$this->assertSame( 1, $both['total'] );
		$this->assertSame( 'perfcron_test_a', $both['rows'][0]['hook'] );

		// The hook filter is an exact name: a fragment matches nothing.
		$this->assertSame( 0, $this->get( array( 'hook' => 'test_a' ) )->get_data()['total'] );
	}

	public function test_paginates_and_keeps_the_filtered_total(): void {
		for ( $i = 0; $i < 7; $i++ ) {
			$this->log_run( 'perfcron_test_a', gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 10:00:00 UTC' ) + $i * 60 ) );
		}
		$this->log_run( 'perfcron_test_b', '2026-12-01 09:00:00' );

		$first = $this->get( array( 'per_page' => '3' ) )->get_data();
		$this->assertSame( 8, $first['total'] );
		$this->assertSame( 1, $first['page'] );
		$this->assertSame( 3, $first['per_page'] );
		$this->assertSame( 3, $first['pages'] );
		$this->assertCount( 3, $first['rows'] );

		$last = $this->get(
			array(
				'per_page' => '3',
				'page'     => '3',
			)
		)->get_data();
		$this->assertCount( 2, $last['rows'] );
		$this->assertSame( 'perfcron_test_b', $last['rows'][1]['hook'], 'The oldest row is last.' );

		$filtered = $this->get(
			array(
				'hook'     => 'perfcron_test_a',
				'per_page' => '5',
				'page'     => '2',
			)
		)->get_data();
		$this->assertSame( 7, $filtered['total'] );
		$this->assertSame( 2, $filtered['pages'] );
		$this->assertCount( 2, $filtered['rows'] );

		$this->assertSame( array(), $this->get( array( 'page' => '9' ) )->get_data()['rows'] );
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

	public function test_bad_parameters_are_rejected(): void {
		$this->assertSame( 400, $this->get( array( 'status' => 'nonsense' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'hook' => str_repeat( 'x', 192 ) ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'page' => 'two' ) )->get_status() );
	}

	public function test_says_so_when_the_table_is_missing(): void {
		$this->log->drop_table();
		$response = $this->get();
		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'perfcron_log_unavailable', $response->get_data()['code'] );
	}

	public function test_requires_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get()->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get()->get_status() );
	}
}
