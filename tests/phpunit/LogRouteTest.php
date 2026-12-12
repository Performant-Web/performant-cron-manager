<?php
/**
 * SPEC §8 F6, §9 (RestController): GET /log, the run log for the Log screen.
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
		$this->log = new RunLog( $wpdb );
		// A real table (see TickRecorderTest): SHOW TABLES skips temporary tables on some servers.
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
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * Store one run.
	 *
	 * @param string               $hook  Hook.
	 * @param string               $time  UTC start time.
	 * @param array<string, mixed> $extra Other columns.
	 */
	private function add( string $hook, string $time, array $extra = array() ): void {
		$this->log->record(
			array_merge(
				array(
					'run_id'      => 'abcdef0123456789',
					'hook'        => $hook,
					'owner'       => 'Plugin: Test',
					'started_at'  => $time,
					'duration_ms' => 12,
					'peak_mem_kb' => 2048,
					'status'      => 'ok',
					'error'       => null,
					'context'     => 'cron',
				),
				$extra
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

	public function test_lists_runs_newest_first_with_local_time(): void {
		update_option( 'timezone_string', 'Europe/Paris' );
		$this->add( 'perfcron_old', '2026-01-01 10:00:00' );
		$this->add(
			'perfcron_new',
			'2026-01-01 12:00:00',
			array(
				'status' => 'failed',
				'error'  => 'Exception: boom',
			)
		);

		$response = $this->get();
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['available'] );
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( array( 'perfcron_new', 'perfcron_old' ), array_column( $data['rows'], 'hook' ) );

		$row = $data['rows'][0];
		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( 'Exception: boom', $row['error'] );
		$this->assertSame( 'Plugin: Test', $row['owner'] );
		$this->assertSame( 12, $row['duration_ms'] );
		$this->assertSame( 2048, $row['peak_mem_kb'] );
		$this->assertSame( 'cron', $row['context'] );
		$this->assertStringStartsWith( '2026-01-01 13:00:00', $row['started_local'], 'Paris is UTC+1 in January.' );
		$this->assertSame( strtotime( '2026-01-01 12:00:00 UTC' ), $row['started_at'] );
		$this->assertSame( '', $data['rows'][1]['error'], 'No error is an empty string, not null.' );
	}

	public function test_filters_by_status(): void {
		$this->add( 'perfcron_a', '2026-01-01 10:00:00' );
		$this->add( 'perfcron_b', '2026-01-01 11:00:00', array( 'status' => 'failed' ) );

		$data = $this->get( array( 'status' => 'failed' ) )->get_data();
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( 'perfcron_b', $data['rows'][0]['hook'] );
	}

	public function test_filters_by_hook_substring_ignoring_like_wildcards(): void {
		$this->add( 'perfcron_alpha', '2026-01-01 10:00:00' );
		$this->add( 'perfcron_beta', '2026-01-01 11:00:00' );
		$this->add( 'other_hook', '2026-01-01 12:00:00' );

		$this->assertSame( 2, $this->get( array( 'hook' => 'PERFCRON_' ) )->get_data()['total'] );
		$this->assertSame( 1, $this->get( array( 'hook' => 'alpha' ) )->get_data()['total'] );
		$this->assertSame( 0, $this->get( array( 'hook' => '%' ) )->get_data()['total'], 'A percent sign is a character, not a wildcard.' );
		$this->assertSame( 0, $this->get( array( 'hook' => 'perf_ron' ) )->get_data()['total'], 'So is an underscore.' );
	}

	public function test_filters_combine(): void {
		$this->add( 'perfcron_a', '2026-01-01 10:00:00', array( 'status' => 'failed' ) );
		$this->add( 'perfcron_a', '2026-01-01 11:00:00' );
		$this->add( 'perfcron_b', '2026-01-01 12:00:00', array( 'status' => 'failed' ) );

		$data = $this->get(
			array(
				'hook'   => 'perfcron_a',
				'status' => 'failed',
			)
		)->get_data();
		$this->assertSame( 1, $data['total'] );
	}

	public function test_paginates_and_keeps_the_filtered_total(): void {
		for ( $i = 1; $i <= 7; $i++ ) {
			$this->add( 'perfcron_run', sprintf( '2026-01-01 10:0%d:00', $i ), array( 'duration_ms' => $i ) );
		}
		$this->add( 'perfcron_other', '2026-01-01 09:00:00' );

		$first = $this->get( array( 'per_page' => '3' ) )->get_data();
		$this->assertSame( 8, $first['total'] );
		$this->assertSame( 1, $first['page'] );
		$this->assertSame( 3, $first['per_page'] );
		$this->assertSame( 3, $first['pages'] );
		$this->assertSame( array( 7, 6, 5 ), array_column( $first['rows'], 'duration_ms' ) );

		$last = $this->get(
			array(
				'per_page' => '3',
				'page'     => '3',
			)
		)->get_data();
		$this->assertSame( array( 1, 12 ), array_column( $last['rows'], 'duration_ms' ) );

		$filtered = $this->get(
			array(
				'hook'     => 'perfcron_run',
				'per_page' => '5',
				'page'     => '2',
			)
		)->get_data();
		$this->assertSame( 7, $filtered['total'] );
		$this->assertCount( 2, $filtered['rows'] );

		$this->assertSame( array(), $this->get( array( 'page' => '9' ) )->get_data()['rows'] );
	}

	public function test_defaults_and_caps(): void {
		$data = $this->get()->get_data();
		$this->assertSame( 50, $data['per_page'] );
		$this->assertSame( 1, $data['page'] );
		$this->assertSame( 0, $data['pages'] );
		$this->assertSame( array(), $data['rows'] );
		$this->assertSame( 400, $this->get( array( 'per_page' => '101' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'per_page' => '0' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'page' => '0' ) )->get_status() );
	}

	public function test_bad_parameters_are_rejected(): void {
		$this->assertSame( 400, $this->get( array( 'status' => 'nonsense' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'page' => 'abc' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'hook' => str_repeat( 'a', 192 ) ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'hook' => array( 'x' ) ) )->get_status() );
	}

	public function test_a_missing_table_is_reported_not_fatal(): void {
		$this->log->drop_table();
		$response = $this->get();
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertFalse( $data['available'] );
		$this->assertSame( 0, $data['total'] );
		$this->assertSame( array(), $data['rows'] );
	}

	public function test_requires_manage_options_and_a_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get()->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get()->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'GET', '/performant-cron/v1/log' );
		$this->assertSame( 403, rest_do_request( $request )->get_status(), 'No nonce, no data.' );
	}
}
