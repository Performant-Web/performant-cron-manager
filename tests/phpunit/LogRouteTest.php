<?php
/**
 * SPEC §8 F6, §9 (RestController, RunLog): GET /log lists run-log rows, newest first, filtered and paged.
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
	 * Run log under test.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	public function set_up() {
		parent::set_up();
		global $wp_rest_server, $wpdb;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		$this->log = new RunLog( $wpdb );
		// A real table, as in RunLogTest: SHOW TABLES misses temporary tables on MySQL and older MariaDB.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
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

	/**
	 * Store one row, started $ago seconds before now.
	 *
	 * @param string      $hook   Hook.
	 * @param int         $ago    Seconds before now.
	 * @param string      $status Status.
	 * @param string|null $error  Error.
	 */
	private function row( string $hook, int $ago, string $status = 'ok', ?string $error = null ): void {
		$this->assertTrue(
			$this->log->record(
				array(
					'run_id'      => 'abcdef0123456789',
					'hook'        => $hook,
					'owner'       => 'my-plugin',
					'started_at'  => gmdate( 'Y-m-d H:i:s', time() - $ago ),
					'duration_ms' => 1234,
					'peak_mem_kb' => 20480,
					'status'      => $status,
					'error'       => $error,
					'context'     => 'cron',
				)
			)
		);
	}

	public function test_lists_rows_newest_first_with_local_time(): void {
		update_option( 'timezone_string', 'Europe/Amsterdam' );
		$this->row( 'perfcron_test_old', 600 );
		$this->row( 'perfcron_test_new', 60, 'failed', 'Boom (x.php:3)' );

		$response = $this->get();
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( array( 'perfcron_test_new', 'perfcron_test_old' ), array_column( $data['runs'], 'hook' ) );

		$run = $data['runs'][0];
		$this->assertSame( 'failed', $run['status'] );
		$this->assertSame( 'Boom (x.php:3)', $run['error'] );
		$this->assertSame( 'my-plugin', $run['owner'] );
		$this->assertSame( 1234, $run['duration_ms'] );
		$this->assertSame( 20480, $run['peak_mem_kb'] );
		$this->assertSame( 'cron', $run['context'] );
		$this->assertIsInt( $run['started_at'] );
		$this->assertEqualsWithDelta( time() - 60, $run['started_at'], 2 );
		$this->assertSame( wp_date( 'Y-m-d H:i:s T', $run['started_at'] ), $run['started_local'] );
		$this->assertMatchesRegularExpression( '/CES?T$/', $run['started_local'], 'Shown in the site timezone.' );
		$this->assertStringEndsWith( 'ago', $run['started_relative'] );
		$this->assertSame( '', $data['runs'][1]['error'], 'No error is an empty string, not null.' );
	}

	public function test_filters_by_hook_and_status(): void {
		$this->row( 'perfcron_test_a', 30 );
		$this->row( 'perfcron_test_a', 20, 'failed', 'x' );
		$this->row( 'perfcron_test_b', 10, 'failed', 'y' );

		$this->assertSame( 2, $this->get( array( 'hook' => 'perfcron_test_a' ) )->get_data()['total'] );
		$this->assertSame( 2, $this->get( array( 'status' => 'failed' ) )->get_data()['total'] );
		$both = $this->get(
			array(
				'hook'   => 'perfcron_test_a',
				'status' => 'failed',
			)
		)->get_data();
		$this->assertSame( 1, $both['total'] );
		$this->assertSame( 'x', $both['runs'][0]['error'] );
		$this->assertSame( 0, $this->get( array( 'hook' => 'perfcron_test_' ) )->get_data()['total'], 'The hook filter is an exact match.' );
		$this->assertSame( 0, $this->get( array( 'hook' => "perfcron_test_a' OR 1=1 -- " ) )->get_data()['total'] );
	}

	public function test_paginates_and_keeps_the_filtered_total(): void {
		for ( $i = 1; $i <= 7; $i++ ) {
			$this->row( 'perfcron_test_' . $i, 100 - $i );
		}

		$first = $this->get( array( 'per_page' => '3' ) )->get_data();
		$this->assertSame( 7, $first['total'] );
		$this->assertSame( 1, $first['page'] );
		$this->assertSame( 3, $first['per_page'] );
		$this->assertSame( 3, $first['pages'] );
		$this->assertSame( array( 'perfcron_test_7', 'perfcron_test_6', 'perfcron_test_5' ), array_column( $first['runs'], 'hook' ) );

		$last = $this->get(
			array(
				'per_page' => '3',
				'page'     => '3',
			)
		)->get_data();
		$this->assertSame( array( 'perfcron_test_1' ), array_column( $last['runs'], 'hook' ) );
		$this->assertSame( array(), $this->get( array( 'page' => '9' ) )->get_data()['runs'] );
	}

	public function test_same_second_rows_keep_insert_order(): void {
		$this->row( 'perfcron_test_first', 5 );
		$this->row( 'perfcron_test_second', 5 );
		$this->assertSame( array( 'perfcron_test_second', 'perfcron_test_first' ), array_column( $this->get()->get_data()['runs'], 'hook' ) );
	}

	public function test_empty_log_and_defaults(): void {
		$data = $this->get()->get_data();
		$this->assertSame( 0, $data['total'] );
		$this->assertSame( 0, $data['pages'] );
		$this->assertSame( 1, $data['page'] );
		$this->assertSame( 50, $data['per_page'] );
		$this->assertSame( array(), $data['runs'] );
	}

	public function test_bad_parameters_are_rejected(): void {
		$this->assertSame( 400, $this->get( array( 'status' => 'nonsense' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'per_page' => '101' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'per_page' => '0' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'page' => '0' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'page' => 'two' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'hook' => str_repeat( 'h', 192 ) ) )->get_status() );
		$this->assertSame( 'perfcron_invalid_param', $this->get( array( 'status' => 'nonsense' ) )->get_data()['code'] );
	}

	public function test_missing_table_is_an_error_not_an_empty_log(): void {
		$this->log->drop_table();
		$response = $this->get();
		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'perfcron_log_missing', $response->get_data()['code'] );
	}

	public function test_requires_manage_options_and_a_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get()->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'GET', '/performant-cron/v1/log' );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get()->get_status() );
	}
}
