<?php
/**
 * SPEC §8 F6, §9 (RestController): GET /log with hook and status filters and paging.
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
		// A real table, as in RunLogTest: SHOW TABLES must see it.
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
		// After the rollback: DROP TABLE commits.
		$this->log->drop_table();
	}

	/**
	 * Store a run.
	 *
	 * @param string               $hook      Hook.
	 * @param int                  $timestamp Start time.
	 * @param array<string, mixed> $more      Other columns.
	 */
	private function add_run( string $hook, int $timestamp, array $more = array() ): void {
		$this->log->record(
			array_merge(
				array(
					'run_id'      => 'abcdef0123456789',
					'hook'        => $hook,
					'owner'       => 'my-plugin',
					'started_at'  => gmdate( 'Y-m-d H:i:s', $timestamp ),
					'duration_ms' => 25,
					'peak_mem_kb' => 4096,
					'status'      => 'ok',
					'context'     => 'cron',
				),
				$more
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

	public function test_lists_rows_newest_first_with_local_time(): void {
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$this->add_run( 'perfcron_old', 1_700_000_000 );
		$this->add_run(
			'perfcron_new',
			1_700_000_600,
			array(
				'status' => 'failed',
				'error'  => 'boom in a.php:3',
			)
		);

		$response = $this->get();
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 2, $data['total'] );
		$this->assertTrue( $data['available'] );
		$this->assertSame( array( 'perfcron_new', 'perfcron_old' ), array_column( $data['rows'], 'hook' ) );

		$row = $data['rows'][0];
		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( 'boom in a.php:3', $row['error'] );
		$this->assertSame( 'my-plugin', $row['owner'] );
		$this->assertSame( 25, $row['duration_ms'] );
		$this->assertSame( 4096, $row['peak_mem_kb'] );
		$this->assertSame( 1_700_000_600, $row['started_at'] );
		$this->assertSame( '2023-11-15 07:23:20 JST', $row['started_at_local'], 'Shown in the site timezone.' );
		$this->assertNull( $data['rows'][1]['error'] );
	}

	public function test_filters_by_hook_and_status(): void {
		$this->add_run( 'perfcron_alpha', 1_700_000_000 );
		$this->add_run( 'perfcron_beta', 1_700_000_060, array( 'status' => 'failed' ) );
		$this->add_run( 'perfcron_alpha_two', 1_700_000_120, array( 'status' => 'failed' ) );

		$this->assertSame( 2, $this->get( array( 'hook' => 'alpha' ) )->get_data()['total'] );
		$this->assertSame( 2, $this->get( array( 'status' => 'failed' ) )->get_data()['total'] );
		$both = $this->get(
			array(
				'hook'   => 'alpha',
				'status' => 'failed',
			)
		)->get_data();
		$this->assertSame( 1, $both['total'] );
		$this->assertSame( 'perfcron_alpha_two', $both['rows'][0]['hook'] );
		$this->assertSame( 3, $this->get()->get_data()['total'] );
	}

	public function test_paginates_and_keeps_the_filtered_total(): void {
		for ( $i = 0; $i < 7; $i++ ) {
			$this->add_run( 'perfcron_run_' . $i, 1_700_000_000 + $i );
		}

		$first = $this->get( array( 'per_page' => '3' ) )->get_data();
		$this->assertSame( 7, $first['total'] );
		$this->assertSame( 1, $first['page'] );
		$this->assertSame( 3, $first['per_page'] );
		$this->assertSame( 3, $first['pages'] );
		$this->assertSame( array( 'perfcron_run_6', 'perfcron_run_5', 'perfcron_run_4' ), array_column( $first['rows'], 'hook' ) );

		$last = $this->get(
			array(
				'per_page' => '3',
				'page'     => '3',
			)
		)->get_data();
		$this->assertSame( array( 'perfcron_run_0' ), array_column( $last['rows'], 'hook' ) );
		$this->assertSame( array(), $this->get( array( 'page' => '9' ) )->get_data()['rows'] );
	}

	public function test_defaults_and_empty_log(): void {
		$data = $this->get()->get_data();
		$this->assertSame( 50, $data['per_page'] );
		$this->assertSame( 1, $data['page'] );
		$this->assertSame( 0, $data['pages'] );
		$this->assertSame( array(), $data['rows'] );
		$this->assertTrue( $data['available'] );
	}

	public function test_a_missing_table_is_reported_not_thrown(): void {
		$this->log->drop_table();
		$response = $this->get();
		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['available'] );
		$this->assertSame( array(), $response->get_data()['rows'] );
	}

	public function test_bad_parameters_are_rejected(): void {
		$this->assertSame( 400, $this->get( array( 'status' => 'nonsense' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'per_page' => '101' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'per_page' => '0' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'page' => '0' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'hook' => str_repeat( 'a', 192 ) ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'page' => 'x' ) )->get_status() );
	}

	public function test_requires_manage_options_and_a_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get()->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'GET', '/performant-cron/v1/log' );
		$this->assertSame( 403, rest_do_request( $request )->get_status(), 'No nonce.' );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get()->get_status() );
	}
}
