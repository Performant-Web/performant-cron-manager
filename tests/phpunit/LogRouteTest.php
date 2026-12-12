<?php
/**
 * SPEC §8 F6, §9 (RestController): GET /log with hook and status filters, paging and validation.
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
		global $wp_rest_server, $wpdb;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		// A real table, not the test suite's temporary one (see RunLogTest::set_up).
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
		// After the rollback: DROP TABLE commits.
		$this->log->drop_table();
		parent::tear_down();
	}

	/**
	 * Send GET /log.
	 *
	 * @param array<string, string> $params  Query params.
	 * @param bool                  $nonce   Whether to send the REST nonce.
	 * @return \WP_REST_Response
	 */
	private function get( array $params = array(), bool $nonce = true ) {
		$request = new WP_REST_Request( 'GET', '/performant-cron/v1/log' );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		$request->set_query_params( $params );
		return rest_do_request( $request );
	}

	/**
	 * Store one run.
	 *
	 * @param string               $hook    Hook name.
	 * @param string               $started UTC start time.
	 * @param array<string, mixed> $extra   Other columns.
	 */
	private function store( string $hook, string $started, array $extra = array() ): void {
		$this->assertTrue(
			$this->log->record(
				array_merge(
					array(
						'run_id'      => bin2hex( random_bytes( 8 ) ),
						'hook'        => $hook,
						'owner'       => 'my-plugin',
						'started_at'  => $started,
						'duration_ms' => 12,
						'peak_mem_kb' => 2048,
						'status'      => 'ok',
						'error'       => null,
						'context'     => 'cron',
					),
					$extra
				)
			)
		);
	}

	public function test_lists_newest_first_with_times_durations_and_memory(): void {
		$this->store( 'older_hook', '2026-12-01 10:00:00' );
		$this->store(
			'newer_hook',
			'2026-12-02 10:00:00',
			array(
				'duration_ms' => 1500,
				'peak_mem_kb' => 4096,
				'status'      => 'failed',
				'error'       => 'boom in a.php:3',
			)
		);

		$response = $this->get();
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( 1, $data['page'] );
		$this->assertSame( 50, $data['per_page'] );
		$this->assertSame( 1, $data['pages'] );

		$rows = $data['rows'];
		$this->assertSame( array( 'newer_hook', 'older_hook' ), array_column( $rows, 'hook' ) );
		$this->assertSame( strtotime( '2026-12-02 10:00:00 UTC' ), $rows[0]['started'] );
		$this->assertNotEmpty( $rows[0]['started_local'] );
		$this->assertSame( 1500, $rows[0]['duration_ms'] );
		$this->assertSame( 4096, $rows[0]['peak_mem_kb'] );
		$this->assertSame( 'failed', $rows[0]['status'] );
		$this->assertSame( 'boom in a.php:3', $rows[0]['error'] );
		$this->assertSame( 'my-plugin', $rows[0]['owner'] );
		$this->assertSame( 'cron', $rows[0]['context'] );
		$this->assertNull( $rows[1]['error'] );
	}

	public function test_local_time_follows_the_site_timezone(): void {
		update_option( 'timezone_string', 'Europe/Paris' );
		$this->store( 'tz_hook', '2026-07-01 12:00:00' );

		$row = $this->get()->get_data()['rows'][0];
		$this->assertSame( '2026-07-01 14:00:00 CEST', $row['started_local'] );
		update_option( 'timezone_string', '' );
	}

	public function test_filters_by_hook_and_status(): void {
		$this->store( 'alpha', '2026-12-01 10:00:00' );
		$this->store(
			'alpha',
			'2026-12-01 11:00:00',
			array(
				'status' => 'failed',
				'error'  => 'x',
			)
		);
		$this->store(
			'beta',
			'2026-12-01 12:00:00',
			array(
				'status' => 'failed',
				'error'  => 'y',
			)
		);

		$this->assertSame( 2, $this->get( array( 'hook' => 'alpha' ) )->get_data()['total'] );
		$this->assertSame( 2, $this->get( array( 'status' => 'failed' ) )->get_data()['total'] );

		$both = $this->get(
			array(
				'hook'   => 'alpha',
				'status' => 'failed',
			)
		)->get_data();
		$this->assertSame( 1, $both['total'] );
		$this->assertSame( 'x', $both['rows'][0]['error'] );

		// The hook filter is an exact match, so a fragment matches nothing.
		$this->assertSame( 0, $this->get( array( 'hook' => 'alp' ) )->get_data()['total'] );
	}

	public function test_paginates_and_keeps_the_filtered_total(): void {
		for ( $i = 0; $i < 7; $i++ ) {
			$this->store( 'paged', sprintf( '2026-12-01 10:%02d:00', $i ) );
		}
		$this->store( 'other', '2026-12-01 11:00:00' );

		$first = $this->get(
			array(
				'hook'     => 'paged',
				'per_page' => '3',
			)
		)->get_data();
		$this->assertSame( 7, $first['total'] );
		$this->assertSame( 3, $first['pages'] );
		$this->assertCount( 3, $first['rows'] );
		$this->assertSame( strtotime( '2026-12-01 10:06:00 UTC' ), $first['rows'][0]['started'], 'Newest first.' );

		$last = $this->get(
			array(
				'hook'     => 'paged',
				'per_page' => '3',
				'page'     => '3',
			)
		)->get_data();
		$this->assertCount( 1, $last['rows'] );
		$this->assertSame( strtotime( '2026-12-01 10:00:00 UTC' ), $last['rows'][0]['started'] );

		$this->assertSame( array(), $this->get( array( 'page' => '9' ) )->get_data()['rows'] );
	}

	public function test_per_page_defaults_and_is_capped(): void {
		$this->assertSame( 50, $this->get()->get_data()['per_page'] );
		$this->assertSame( 400, $this->get( array( 'per_page' => '101' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'per_page' => '0' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'page' => '0' ) )->get_status() );
	}

	public function test_bad_parameters_are_rejected(): void {
		$this->assertSame( 400, $this->get( array( 'status' => 'nonsense' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'hook' => str_repeat( 'a', 192 ) ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'page' => 'two' ) )->get_status() );
	}

	public function test_requires_manage_options_and_the_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get()->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get()->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 403, $this->get( array(), false )->get_status() );
	}

	public function test_says_so_when_the_table_is_missing(): void {
		$this->log->drop_table();
		$response = $this->get();
		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'perfcron_log_unavailable', $response->get_data()['code'] );
	}
}
