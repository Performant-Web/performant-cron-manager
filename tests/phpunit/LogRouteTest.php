<?php
/**
 * SPEC §8 F6, §9 (RestController): GET /log, the run log newest first with hook and status filters.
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
		// A real table: see TickRecorderTest::set_up().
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
		// After the rollback: DROP TABLE commits.
		$this->log->drop_table();
	}

	/**
	 * Store one run.
	 *
	 * @param string $hook       Hook.
	 * @param int    $age        Seconds ago it started.
	 * @param string $status     ok or failed.
	 * @param string $error      Error text, empty for none.
	 */
	private function add_run( string $hook, int $age, string $status = 'ok', string $error = '' ): void {
		$this->log->record(
			array(
				'run_id'      => 'abcdef0123456789',
				'hook'        => $hook,
				'owner'       => 'my-plugin',
				'started_at'  => gmdate( 'Y-m-d H:i:s', time() - $age ),
				'duration_ms' => 1500,
				'peak_mem_kb' => 2048,
				'status'      => $status,
				'error'       => '' === $error ? null : $error,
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

	public function test_lists_runs_newest_first_with_local_time_and_fields(): void {
		$this->add_run( 'old_hook', 300 );
		$this->add_run( 'new_hook', 10, 'failed', 'Boom in /x.php:3' );

		$response = $this->get();
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['available'] );
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( array( 'new_hook', 'old_hook' ), array_column( $data['rows'], 'hook' ) );

		$row = $data['rows'][0];
		$this->assertSame( 'my-plugin', $row['owner'] );
		$this->assertSame( 1500, $row['duration_ms'] );
		$this->assertSame( 2048, $row['peak_mem_kb'] );
		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( 'Boom in /x.php:3', $row['error'] );
		$this->assertSame( 'cron', $row['context'] );
		$this->assertEqualsWithDelta( time() - 10, $row['started_at'], 5 );
		$this->assertSame( wp_date( 'Y-m-d H:i:s T', $row['started_at'] ), $row['started_at_local'] );
		$this->assertArrayNotHasKey( 'run_id', $row );
		$this->assertNull( $data['rows'][1]['error'] );
	}

	public function test_local_time_follows_the_site_timezone(): void {
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$this->add_run( 'a_hook', 0 );
		$this->assertStringEndsWith( 'JST', $this->get()->get_data()['rows'][0]['started_at_local'] );
	}

	public function test_filters_by_hook_substring_and_status(): void {
		$this->add_run( 'wp_version_check', 50 );
		$this->add_run( 'my_cleanup', 40, 'failed', 'x' );
		$this->add_run( 'my_cleanup', 30 );
		$this->add_run( 'a_100%_hook', 20 );

		$this->assertSame( 2, $this->get( array( 'hook' => 'CLEANUP' ) )->get_data()['total'] );
		$this->assertSame( 1, $this->get( array( 'status' => 'failed' ) )->get_data()['total'] );
		$both = $this->get(
			array(
				'hook'   => 'my_cleanup',
				'status' => 'ok',
			)
		)->get_data();
		$this->assertSame( 1, $both['total'] );
		$this->assertSame( 'ok', $both['rows'][0]['status'] );
		$this->assertSame( 1, $this->get( array( 'hook' => '100%' ) )->get_data()['total'], 'LIKE wildcards are literal.' );
		$this->add_run( 'myxcleanup', 10 );
		$this->assertSame( 2, $this->get( array( 'hook' => 'my_cleanup' ) )->get_data()['total'], 'An underscore is literal too.' );
		$this->assertSame( array(), $this->get( array( 'hook' => 'nothing_like_it' ) )->get_data()['rows'] );
	}

	public function test_paginates_and_keeps_the_filtered_total(): void {
		for ( $i = 0; $i < 7; $i++ ) {
			$this->add_run( 'paged_hook_' . $i, 100 + $i );
		}
		$this->add_run( 'other', 500, 'failed', 'e' );

		$first = $this->get( array( 'per_page' => '3' ) )->get_data();
		$this->assertSame( 8, $first['total'] );
		$this->assertSame( 1, $first['page'] );
		$this->assertSame( 3, $first['per_page'] );
		$this->assertSame( 3, $first['pages'] );
		$this->assertSame( array( 'paged_hook_0', 'paged_hook_1', 'paged_hook_2' ), array_column( $first['rows'], 'hook' ) );

		$last = $this->get(
			array(
				'per_page' => '3',
				'page'     => '3',
			)
		)->get_data();
		$this->assertSame( array( 'paged_hook_6', 'other' ), array_column( $last['rows'], 'hook' ) );

		$filtered = $this->get(
			array(
				'hook'     => 'paged_hook',
				'per_page' => '5',
				'page'     => '2',
			)
		)->get_data();
		$this->assertSame( 7, $filtered['total'] );
		$this->assertCount( 2, $filtered['rows'] );

		$this->assertSame( array(), $this->get( array( 'page' => '9' ) )->get_data()['rows'] );
	}

	public function test_defaults_and_empty_log(): void {
		$data = $this->get()->get_data();
		$this->assertTrue( $data['available'] );
		$this->assertSame( 0, $data['total'] );
		$this->assertSame( 0, $data['pages'] );
		$this->assertSame( 1, $data['page'] );
		$this->assertSame( 50, $data['per_page'] );
		$this->assertSame( array(), $data['rows'] );
	}

	public function test_reports_a_missing_table_instead_of_failing(): void {
		$this->log->drop_table();
		$response = $this->get();
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertFalse( $data['available'] );
		$this->assertSame( array(), $data['rows'] );
		$this->assertSame( 0, $data['total'] );
	}

	public function test_bad_parameters_are_rejected(): void {
		$this->assertSame( 400, $this->get( array( 'status' => 'nonsense' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'per_page' => '101' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'per_page' => '0' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'page' => '0' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'page' => 'abc' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'hook' => str_repeat( 'a', 192 ) ) )->get_status() );
	}

	public function test_requires_manage_options_and_a_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get()->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get()->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'GET', '/performant-cron/v1/log' );
		$this->assertSame( 403, rest_do_request( $request )->get_status(), 'No nonce.' );
	}
}
