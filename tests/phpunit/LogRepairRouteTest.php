<?php
/**
 * SPEC §8 F6, §6.7: POST /log/repair recreates a missing run-log table.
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
 * Covers POST performant-cron/v1/log/repair.
 */
class LogRepairRouteTest extends WP_UnitTestCase {

	/**
	 * Run log the route repairs.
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
	 * Send POST /log/repair.
	 *
	 * @param bool $nonce Whether to send a valid nonce.
	 * @return \WP_REST_Response
	 */
	private function repair( bool $nonce = true ) {
		$request = new WP_REST_Request( 'POST', '/performant-cron/v1/log/repair' );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		return rest_do_request( $request );
	}

	public function test_recreates_a_missing_table(): void {
		$this->assertFalse( $this->log->table_exists() );

		$response = $this->repair();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'available' => true ), $response->get_data() );
		$this->assertTrue( $this->log->table_exists() );
		$this->assertSame( PERFCRON_DB_VERSION, get_option( 'perfcron_db_version' ) );
	}

	public function test_keeps_the_rows_of_an_existing_table(): void {
		$this->log->create_table();
		$this->log->record(
			array(
				'hook'       => 'a_hook',
				'started_at' => gmdate( 'Y-m-d H:i:s' ),
				'status'     => 'ok',
			)
		);

		$this->assertSame( 200, $this->repair()->get_status() );

		$this->assertSame( array( 'a_hook' ), array_column( $this->log->recent(), 'hook' ) );
	}

	public function test_a_failed_repair_is_an_error(): void {
		$break    = static fn( string $sql ): string => str_starts_with( $sql, 'CREATE TABLE' ) ? 'SELECT 1' : $sql;
		add_filter( 'query', $break );
		$response = $this->repair();
		remove_filter( 'query', $break );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'perfcron_log_repair_failed', $response->get_data()['code'] );
		$this->assertFalse( $this->log->table_exists() );
	}

	public function test_needs_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->repair()->get_status() );
		$this->assertFalse( $this->log->table_exists() );
	}

	public function test_needs_a_nonce(): void {
		$this->assertSame( 403, $this->repair( false )->get_status() );
		$this->assertFalse( $this->log->table_exists() );
	}
}
