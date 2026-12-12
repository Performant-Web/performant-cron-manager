<?php
/**
 * SPEC §8 F6, §9 (RestController): GET /log, newest first, filtered by hook and status, paged.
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

	/**
	 * A fresh, real table for each test. Table DDL commits implicitly, so tear_down drops it.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb, $wp_rest_server;
		$this->log = new RunLog( $wpdb );
		// A real table, not the test suite's temporary one: SHOW TABLES (RunLog::table_exists())
		// lists temporary tables only on MariaDB 11.2+, so MySQL and older MariaDB missed it.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();

		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		update_option( 'timezone_string', '' );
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
	 * Store one run, $ago seconds ago.
	 *
	 * @param int                  $ago       Seconds before now.
	 * @param array<string, mixed> $overrides Fields to change.
	 */
	private function add_run( int $ago, array $overrides = array() ): void {
		$this->log->record(
			array_merge(
				array(
					'run_id'      => 'abcdef0123456789',
					'hook'        => 'perfcron_test_hook',
					'owner'       => 'my-plugin',
					'started_at'  => gmdate( 'Y-m-d H:i:s', time() - $ago ),
					'duration_ms' => 12,
					'peak_mem_kb' => 2048,
					'status'      => 'ok',
					'error'       => null,
					'context'     => 'cron',
				),
				$overrides
			)
		);
	}

	public function test_lists_runs_newest_first_with_formatted_fields(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$this->add_run( 600, array( 'hook' => 'perfcron_older' ) );
		$this->add_run(
			60,
			array(
				'hook'        => 'perfcron_newer',
				'owner'       => 'core',
				'duration_ms' => 1500,
				'peak_mem_kb' => 51200,
				'status'      => 'failed',
				'error'       => 'Boom (file.php:3)',
			)
		);

		$response = $this->get();
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( array( 'perfcron_newer', 'perfcron_older' ), array_column( $data['runs'], 'hook' ) );

		$run = $data['runs'][0];
		$this->assertSame( 'failed', $run['status'] );
		$this->assertSame( 'Boom (file.php:3)', $run['error'] );
		$this->assertSame( 'WordPress core', $run['owner_label'] );
		$this->assertSame( 1500, $run['duration_ms'] );
		$this->assertSame( '1.50 s', $run['duration'] );
		$this->assertSame( 51200, $run['peak_mem_kb'] );
		$this->assertSame( '50.0 MB', $run['peak_memory'] );
		$this->assertSame( 'cron', $run['context'] );
		$this->assertSame( gmdate( 'c', time() - 60 ), gmdate( 'c', strtotime( $run['started_at'] ) ), 'ISO 8601, UTC.' );
		$this->assertStringEndsWith( 'CET', str_replace( 'CEST', 'CET', $run['started_local'] ), 'Site timezone.' );
		$this->assertMatchesRegularExpression( '/^1 min(ute)? ago$/', $run['started_relative'] );

		$older = $data['runs'][1];
		$this->assertSame( 'my-plugin', $older['owner_label'] );
		$this->assertSame( '12 ms', $older['duration'] );
		$this->assertSame( '', $older['error'] );
	}

	public function test_filters_by_hook_and_status(): void {
		$this->add_run( 30, array( 'hook' => 'perfcron_a' ) );
		$this->add_run(
			20,
			array(
				'hook'   => 'perfcron_a',
				'status' => 'failed',
			)
		);
		$this->add_run(
			10,
			array(
				'hook'   => 'perfcron_b',
				'status' => 'failed',
			)
		);

		$this->assertSame( 2, $this->get( array( 'hook' => 'perfcron_a' ) )->get_data()['total'] );
		$this->assertSame( 2, $this->get( array( 'status' => 'failed' ) )->get_data()['total'] );
		$both = $this->get(
			array(
				'hook'   => 'perfcron_a',
				'status' => 'failed',
			)
		)->get_data();
		$this->assertSame( 1, $both['total'] );
		$this->assertSame( 'perfcron_a', $both['runs'][0]['hook'] );
		$this->assertSame( 0, $this->get( array( 'hook' => 'perfcron_' ) )->get_data()['total'], 'The hook filter is an exact match.' );
		$this->assertSame( 3, $this->get()->get_data()['total'] );
	}

	public function test_paginates_and_keeps_the_filtered_total(): void {
		for ( $i = 1; $i <= 7; $i++ ) {
			$this->add_run( $i * 10, array( 'hook' => 'perfcron_' . $i ) );
		}

		$first = $this->get( array( 'per_page' => '3' ) )->get_data();
		$this->assertSame( 7, $first['total'] );
		$this->assertSame( 1, $first['page'] );
		$this->assertSame( 3, $first['per_page'] );
		$this->assertSame( 3, $first['pages'] );
		$this->assertSame( array( 'perfcron_1', 'perfcron_2', 'perfcron_3' ), array_column( $first['runs'], 'hook' ) );

		$last = $this->get(
			array(
				'per_page' => '3',
				'page'     => '3',
			)
		)->get_data();
		$this->assertSame( array( 'perfcron_7' ), array_column( $last['runs'], 'hook' ) );

		$this->assertSame( array(), $this->get( array( 'page' => '9' ) )->get_data()['runs'] );
	}

	public function test_per_page_defaults_and_bad_parameters_are_rejected(): void {
		$data = $this->get()->get_data();
		$this->assertSame( 50, $data['per_page'] );
		$this->assertSame( 0, $data['pages'] );
		$this->assertSame( array(), $data['runs'] );

		foreach ( array(
			array( 'per_page' => '101' ),
			array( 'per_page' => '0' ),
			array( 'page' => '0' ),
			array( 'page' => 'two' ),
			array( 'status' => 'nonsense' ),
			array( 'hook' => str_repeat( 'x', 192 ) ),
		) as $params ) {
			$response = $this->get( $params );
			$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $params ) );
			$this->assertSame( 'perfcron_invalid_param', $response->get_data()['code'] );
		}
	}

	public function test_a_missing_table_is_an_error_not_an_empty_log(): void {
		$this->log->drop_table();
		$response = $this->get();
		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'perfcron_log_missing', $response->get_data()['code'] );
	}

	public function test_requires_manage_options_and_a_nonce(): void {
		$request = new WP_REST_Request( 'GET', '/performant-cron/v1/log' );
		$this->assertSame( 403, rest_do_request( $request )->get_status(), 'No nonce.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get()->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get()->get_status() );
	}
}
