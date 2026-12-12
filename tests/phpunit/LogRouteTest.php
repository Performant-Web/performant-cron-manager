<?php
/**
 * SPEC §8 F6, §9 REST: GET /log, the run log for the Log screen.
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
		$this->log = new RunLog( $wpdb );
		// A real table, as in RunLogTest: SHOW TABLES misses the suite's temporary tables before MariaDB 11.2.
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
		$this->log->drop_table();
		$this->log->create_table();
	}

	/**
	 * Send GET /log.
	 *
	 * @param array<string, mixed> $params Query params.
	 * @param bool                 $nonce  Whether to send a valid nonce.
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
	 * Store one row.
	 *
	 * @param string $hook   Hook.
	 * @param string $status Status.
	 * @param int    $ago    Seconds ago.
	 */
	private function add( string $hook, string $status, int $ago ): void {
		$this->log->record(
			array(
				'run_id'      => 'abcdef0123456789',
				'hook'        => $hook,
				'owner'       => 'my-plugin',
				'started_at'  => gmdate( 'Y-m-d H:i:s', time() - $ago ),
				'duration_ms' => 15,
				'peak_mem_kb' => 4096,
				'status'      => $status,
				'error'       => 'failed' === $status ? 'RuntimeException: boom (file.php:12)' : null,
				'context'     => 'cron',
			)
		);
	}

	public function test_lists_newest_runs_first_with_paging(): void {
		$this->add( 'old_hook', 'ok', 600 );
		$this->add( 'new_hook', 'failed', 60 );

		$response = $this->get( array( 'per_page' => 1 ) );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['available'] );
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( 2, $data['pages'] );
		$this->assertSame( 1, $data['per_page'] );
		$run = $data['runs'][0];
		$this->assertSame( 'new_hook', $run['hook'] );
		$this->assertSame( 'failed', $run['status'] );
		$this->assertSame( 'RuntimeException: boom (file.php:12)', $run['error'] );
		$this->assertSame( 15, $run['duration_ms'] );
		$this->assertSame( 4096, $run['peak_mem_kb'] );
		$this->assertSame( 'cron', $run['context'] );
		$this->assertSame( 'my-plugin', $run['owner'] );
		$this->assertSame( time() - 60, $run['started_at'], '', 2 );
		$this->assertNotEmpty( $run['started_at_local'] );
		$this->assertNotEmpty( $run['started_at_relative'] );

		$page2 = $this->get(
			array(
				'per_page' => 1,
				'page'     => 2,
			)
		)->get_data();
		$this->assertSame( 'old_hook', $page2['runs'][0]['hook'] );
	}

	public function test_filters_by_hook_and_status(): void {
		$this->add( 'a_hook', 'ok', 60 );
		$this->add( 'a_hook', 'failed', 120 );
		$this->add( 'b_hook', 'failed', 180 );

		$data = $this->get(
			array(
				'hook'   => 'a_hook',
				'status' => 'failed',
			)
		)->get_data();

		$this->assertSame( 1, $data['total'] );
		$this->assertSame( array( 'a_hook' ), array_column( $data['runs'], 'hook' ) );
	}

	public function test_missing_table_says_unavailable(): void {
		$this->log->drop_table();

		$response = $this->get();

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertFalse( $data['available'] );
		$this->assertSame( 0, $data['total'] );
		$this->assertSame( array(), $data['runs'] );
	}

	public function test_rejects_a_per_page_over_the_maximum(): void {
		$response = $this->get( array( 'per_page' => 500 ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'per_page', $response->get_data()['data']['field'] );
	}

	public function test_editor_is_forbidden(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get()->get_status() );
	}

	public function test_missing_nonce_is_rejected(): void {
		$this->assertSame( 403, $this->get( array(), false )->get_status() );
	}
}
