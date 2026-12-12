<?php
/**
 * SPEC §8 F6, §9 (RestController): GET performant-cron/v1/log with filters, paging and schema validation.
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
		global $wp_rest_server, $wpdb;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		// A real table, not the test suite's temporary one (see TickRecorderTest).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log = new RunLog( $wpdb );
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
	 * Store one run. Times are UTC, as TickRecorder writes them.
	 *
	 * @param string      $hook   Hook name.
	 * @param string      $status ok or failed.
	 * @param int         $at     Unix time of the start.
	 * @param string|null $error  Error message.
	 */
	private function seed( string $hook, string $status, int $at, ?string $error = null ): void {
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => $hook,
				'owner'       => 'plugin',
				'started_at'  => gmdate( 'Y-m-d H:i:s', $at ),
				'duration_ms' => 1500,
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

	public function test_lists_the_newest_runs_first_with_display_fields(): void {
		$now = time();
		$this->seed( 'perfcron_test_old', 'ok', $now - 3600 );
		$this->seed( 'perfcron_test_new', 'failed', $now - 60, 'Boom (plugin.php:12)' );

		$response = $this->get();
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['available'] );
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( array( 'perfcron_test_new', 'perfcron_test_old' ), array_column( $data['runs'], 'hook' ) );

		$new = $data['runs'][0];
		$this->assertSame( 'failed', $new['status'] );
		$this->assertSame( 'Boom (plugin.php:12)', $new['error'] );
		$this->assertSame( 'plugin', $new['owner'] );
		$this->assertSame( 1500, $new['duration_ms'] );
		$this->assertSame( '1.50 s', $new['duration'] );
		$this->assertSame( 2048, $new['peak_mem_kb'] );
		$this->assertStringContainsString( 'MB', $new['peak_memory'] );
		$this->assertSame( gmdate( 'c', $now - 60 ), gmdate( 'c', strtotime( $new['started_at'] ) ) );
		$this->assertSame( wp_date( 'Y-m-d H:i:s T', strtotime( $new['started_at'] ) ), $new['started_local'] );
		$this->assertNull( $data['runs'][1]['error'] );
	}

	public function test_formats_short_durations_in_milliseconds(): void {
		$this->log->record(
			array(
				'run_id'      => 'abcdabcdabcdabcd',
				'hook'        => 'perfcron_test_fast',
				'owner'       => 'core',
				'started_at'  => gmdate( 'Y-m-d H:i:s', time() ),
				'duration_ms' => 42,
				'peak_mem_kb' => 0,
				'status'      => 'ok',
				'context'     => 'cron',
			)
		);
		$run = $this->get()->get_data()['runs'][0];
		$this->assertSame( '42 ms', $run['duration'] );
	}

	public function test_filters_by_status(): void {
		$now = time();
		$this->seed( 'perfcron_test_a', 'ok', $now - 30 );
		$this->seed( 'perfcron_test_b', 'failed', $now - 20, 'x' );
		$this->seed( 'perfcron_test_c', 'failed', $now - 10, 'y' );

		$data = $this->get( array( 'status' => 'failed' ) )->get_data();
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( array( 'failed', 'failed' ), array_column( $data['runs'], 'status' ) );
	}

	public function test_searches_hook_names_without_case(): void {
		$now = time();
		$this->seed( 'perfcron_test_alpha', 'ok', $now - 30 );
		$this->seed( 'perfcron_test_beta', 'ok', $now - 20 );

		$data = $this->get( array( 'hook' => 'ALPHA' ) )->get_data();
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( 'perfcron_test_alpha', $data['runs'][0]['hook'] );
		$this->assertSame( 0, $this->get( array( 'hook' => 'no_such_hook' ) )->get_data()['total'] );
	}

	public function test_a_hook_search_with_wildcard_characters_is_literal(): void {
		$now = time();
		$this->seed( 'perfcron_test_100%', 'ok', $now - 30 );
		$this->seed( 'perfcron_test_1000', 'ok', $now - 20 );

		$data = $this->get( array( 'hook' => '100%' ) )->get_data();
		$this->assertSame( array( 'perfcron_test_100%' ), array_column( $data['runs'], 'hook' ) );
	}

	public function test_paginates_and_keeps_the_filtered_total(): void {
		$now = time();
		for ( $i = 0; $i < 5; $i++ ) {
			$this->seed( 'perfcron_test_page', 'ok', $now - 100 + $i );
		}
		$this->seed( 'perfcron_test_other', 'failed', $now - 50, 'x' );

		$first = $this->get(
			array(
				'per_page' => '2',
				'status'   => 'ok',
			)
		)->get_data();
		$this->assertSame( 5, $first['total'] );
		$this->assertSame( 3, $first['pages'] );
		$this->assertSame( 1, $first['page'] );
		$this->assertCount( 2, $first['runs'] );

		$last = $this->get(
			array(
				'per_page' => '2',
				'page'     => '3',
				'status'   => 'ok',
			)
		)->get_data();
		$this->assertCount( 1, $last['runs'] );
		$this->assertSame( array(), $this->get( array( 'page' => '9' ) )->get_data()['runs'] );
	}

	public function test_per_page_defaults_and_is_capped(): void {
		$data = $this->get()->get_data();
		$this->assertSame( 50, $data['per_page'] );
		$this->assertSame( 0, $data['pages'] );
		$this->assertSame( 400, $this->get( array( 'per_page' => '101' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'per_page' => '0' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'page' => '0' ) )->get_status() );
	}

	public function test_bad_filter_values_are_rejected(): void {
		$this->assertSame( 400, $this->get( array( 'status' => 'nonsense' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'status' => '' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'hook' => str_repeat( 'x', 192 ) ) )->get_status() );
	}

	public function test_a_missing_table_is_reported_not_an_error(): void {
		$this->log->drop_table();
		$data = $this->get()->get_data();
		$this->assertFalse( $data['available'] );
		$this->assertSame( 0, $data['total'] );
		$this->assertSame( array(), $data['runs'] );
	}

	public function test_requires_manage_options_and_a_nonce(): void {
		$this->seed( 'perfcron_test_a', 'ok', time() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get()->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get()->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'GET', '/performant-cron/v1/log' );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );
	}
}
