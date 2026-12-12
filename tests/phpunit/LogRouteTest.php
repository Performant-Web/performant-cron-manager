<?php
/**
 * SPEC §8 F6, §9 (RestController): GET /log, the run log newest first, with filters and paging.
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
	 * Run log the route reads.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	public function set_up() {
		parent::set_up();
		global $wpdb, $wp_rest_server;
		// A real table, not a temporary one (see RunLogTest::set_up()).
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
	 * Store a row, minutes ago.
	 *
	 * @param string               $hook        Hook.
	 * @param int                  $minutes_ago When it started.
	 * @param array<string, mixed> $overrides   Other fields.
	 */
	private function add( string $hook, int $minutes_ago, array $overrides = array() ): void {
		$this->assertTrue(
			$this->log->record(
				array_merge(
					array(
						'run_id'      => 'abcdef0123456789',
						'hook'        => $hook,
						'owner'       => 'my-plugin',
						'started_at'  => gmdate( 'Y-m-d H:i:s', time() - $minutes_ago * MINUTE_IN_SECONDS ),
						'duration_ms' => 12,
						'peak_mem_kb' => 2048,
						'status'      => 'ok',
						'error'       => null,
						'context'     => 'cron',
					),
					$overrides
				)
			)
		);
	}

	public function test_lists_rows_newest_first_with_local_and_relative_times(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$this->add( 'perfcron_old', 30 );
		$this->add(
			'perfcron_new',
			5,
			array(
				'status'      => 'failed',
				'error'       => 'Boom (a.php:3)',
				'duration_ms' => 1500,
				'peak_mem_kb' => 40960,
				'owner'       => 'core',
				'context'     => 'run_now_inline',
			)
		);

		$response = $this->get();
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( array( 'perfcron_new', 'perfcron_old' ), array_column( $data['rows'], 'hook' ) );

		$row = $data['rows'][0];
		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( 'Boom (a.php:3)', $row['error'] );
		$this->assertSame( 1500, $row['duration_ms'] );
		$this->assertSame( 40960, $row['peak_mem_kb'] );
		$this->assertSame( 'core', $row['owner'] );
		$this->assertSame( 'run_now_inline', $row['context'] );
		$this->assertIsInt( $row['id'] );
		$started = time() - 5 * MINUTE_IN_SECONDS;
		$this->assertEqualsWithDelta( $started, $row['started_at'], 2 );
		$this->assertSame( wp_date( 'Y-m-d H:i:s T', $row['started_at'] ), $row['started_local'] );
		$this->assertMatchesRegularExpression( '/CES?T$/', $row['started_local'], 'Site timezone, not UTC.' );
		$this->assertSame( '5 minutes ago', $row['started_relative'] );
		$this->assertNull( $data['rows'][1]['error'] );
	}

	public function test_filters_by_hook_and_status(): void {
		$this->add( 'perfcron_a', 1 );
		$this->add( 'perfcron_a', 2, array( 'status' => 'failed' ) );
		$this->add( 'perfcron_b', 3, array( 'status' => 'failed' ) );
		$this->add( 'perfcron_ab', 4 );

		$this->assertSame( 2, $this->get( array( 'hook' => 'perfcron_a' ) )->get_data()['total'], 'The hook filter is an exact match.' );
		$this->assertSame( 2, $this->get( array( 'status' => 'failed' ) )->get_data()['total'] );
		$both = $this->get(
			array(
				'hook'   => 'perfcron_a',
				'status' => 'failed',
			)
		)->get_data();
		$this->assertSame( 1, $both['total'] );
		$this->assertSame( 'failed', $both['rows'][0]['status'] );
		$this->assertSame( 0, $this->get( array( 'hook' => 'perfcron_none' ) )->get_data()['total'] );
		$this->assertSame( 4, $this->get()->get_data()['total'] );
	}

	public function test_paginates_and_keeps_the_filtered_total(): void {
		for ( $i = 1; $i <= 7; $i++ ) {
			$this->add( 'perfcron_' . $i, $i );
		}

		$first = $this->get( array( 'per_page' => '3' ) )->get_data();
		$this->assertSame( 7, $first['total'] );
		$this->assertSame( 1, $first['page'] );
		$this->assertSame( 3, $first['per_page'] );
		$this->assertSame( 3, $first['pages'] );
		$this->assertSame( array( 'perfcron_1', 'perfcron_2', 'perfcron_3' ), array_column( $first['rows'], 'hook' ) );

		$last = $this->get(
			array(
				'per_page' => '3',
				'page'     => '3',
			)
		)->get_data();
		$this->assertSame( array( 'perfcron_7' ), array_column( $last['rows'], 'hook' ) );
		$this->assertSame( array(), $this->get( array( 'page' => '9' ) )->get_data()['rows'] );
	}

	public function test_rows_with_the_same_second_keep_insert_order_newest_first(): void {
		$this->add( 'perfcron_first', 1 );
		$this->add( 'perfcron_second', 1 );
		$this->assertSame( array( 'perfcron_second', 'perfcron_first' ), array_column( $this->get()->get_data()['rows'], 'hook' ) );
	}

	public function test_per_page_defaults_and_is_capped(): void {
		$data = $this->get()->get_data();
		$this->assertSame( 50, $data['per_page'] );
		$this->assertSame( 1, $data['page'] );
		$this->assertSame( 0, $data['pages'] );
		$this->assertSame( 0, $data['total'] );
		$this->assertSame( array(), $data['rows'] );
	}

	/**
	 * Bad parameters: one 400 with the field named.
	 *
	 * @dataProvider bad_params
	 *
	 * @param array<string, string> $params Query params.
	 * @param string                $field  The field the error names.
	 */
	public function test_bad_parameters_are_rejected( array $params, string $field ): void {
		$response = $this->get( $params );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_param', $response->get_data()['code'] );
		$this->assertSame( $field, $response->get_data()['data']['field'] );
	}

	/**
	 * Parameters the schema refuses.
	 *
	 * @return array<string, array{0: array<string, string>, 1: string}>
	 */
	public static function bad_params(): array {
		return array(
			'unknown status' => array( array( 'status' => 'nonsense' ), 'status' ),
			'page zero'      => array( array( 'page' => '0' ), 'page' ),
			'page not a int' => array( array( 'page' => 'two' ), 'page' ),
			'per_page zero'  => array( array( 'per_page' => '0' ), 'per_page' ),
			'per_page 101'   => array( array( 'per_page' => '101' ), 'per_page' ),
			'hook too long'  => array( array( 'hook' => str_repeat( 'h', 192 ) ), 'hook' ),
		);
	}

	public function test_a_missing_table_is_an_error_not_an_empty_log(): void {
		$this->log->drop_table();
		$response = $this->get();
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'perfcron_log_unavailable', $response->get_data()['code'] );
		$this->assertSame( 'Run log unavailable: table missing.', $response->get_data()['message'] );
	}

	public function test_requires_manage_options_and_a_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get()->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get()->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request  = new WP_REST_Request( 'GET', '/performant-cron/v1/log' );
		$response = rest_do_request( $request );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'perfcron_bad_nonce', $response->get_data()['code'] );
	}
}
