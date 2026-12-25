<?php
/**
 * SPEC §9 #14 (Cli), §8 F6: the rows `wp performant-cron log` prints.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests\Cli;

use Performant\CronManager\Cli\LogRows;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\OwnerResolver;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Covers Cli\LogRows.
 */
class LogRowsTest extends WP_UnitTestCase {

	/**
	 * The run log under test.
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
		// A real table, as in LogRouteTest: SHOW TABLES misses the suite's temporary tables before MariaDB 11.2.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		delete_transient( RunLog::FAILURE_TRANSIENT );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
		$this->log->drop_table();
		$this->log->create_table();
	}

	private function rows(): LogRows {
		return new LogRows( $this->log, new OwnerResolver() );
	}

	/**
	 * Store one run.
	 *
	 * @param string $hook    Hook.
	 * @param string $status  Status.
	 * @param string $started UTC start, Y-m-d H:i:s.
	 * @param array  $extra   Other columns.
	 */
	private function store( string $hook, string $status, string $started, array $extra = array() ): void {
		$this->assertTrue(
			$this->log->record(
				$extra + array(
					'run_id'      => 'abcdef0123456789',
					'hook'        => $hook,
					'owner'       => 'core',
					'started_at'  => $started,
					'duration_ms' => 12,
					'peak_mem_kb' => 2048,
					'status'      => $status,
					'error'       => null,
					'context'     => 'cron',
				)
			)
		);
	}

	public function test_rows_carry_every_field_newest_first(): void {
		$this->store( 'perfcron_test_old', 'ok', '2026-01-01 10:00:00' );
		$this->store( 'perfcron_test_new', 'failed', '2026-01-02 10:00:00', array( 'error' => "Boom\n#0 trace line" ) );

		$rows = $this->rows()->read( '', '', LogRows::DEFAULT_LIMIT, 'json' );

		$this->assertNotNull( $rows );
		$this->assertCount( 2, $rows );
		$this->assertSame( array( 'started_at', 'hook', 'owner', 'status', 'duration_ms', 'peak_mem_kb', 'context', 'error', 'http_requests', 'http_failed', 'emails', 'emails_failed', 'queries', 'id', 'run_id', 'started_at_utc' ), array_keys( $rows[0] ) );
		$this->assertSame( LogRows::DEFAULT_FIELDS, array_slice( array_keys( $rows[0] ), 0, count( LogRows::DEFAULT_FIELDS ) ) );
		$this->assertSame( 'perfcron_test_new', $rows[0]['hook'] );
		$this->assertSame( 'failed', $rows[0]['status'] );
		$this->assertSame( 'WordPress core', $rows[0]['owner'] );
		$this->assertSame( 12, $rows[0]['duration_ms'] );
		$this->assertSame( 2048, $rows[0]['peak_mem_kb'] );
		$this->assertSame( 'cron', $rows[0]['context'] );
		$this->assertSame( "Boom\n#0 trace line", $rows[0]['error'] );
		$this->assertSame( 'abcdef0123456789', $rows[0]['run_id'] );
		$this->assertIsInt( $rows[0]['id'] );
		$this->assertSame( '2026-01-02 10:00:00', $rows[0]['started_at_utc'] );
		$this->assertSame( 'perfcron_test_old', $rows[1]['hook'] );
		$this->assertSame( '', $rows[1]['error'] );
	}

	public function test_activity_counts_come_last_and_a_row_from_before_v02_gives_null(): void {
		$this->store(
			'perfcron_test_active',
			'ok',
			'2026-01-02 10:00:00',
			array(
				'http_count'  => 3,
				'http_failed' => 1,
				'mail_count'  => 2,
				'mail_failed' => 0,
				'query_count' => 41,
			)
		);
		$this->store( 'perfcron_test_old', 'ok', '2026-01-01 10:00:00' );

		$this->assertSame( array( 'http_requests', 'http_failed', 'emails', 'emails_failed', 'queries' ), array_slice( LogRows::DEFAULT_FIELDS, -5 ) );
		$rows = $this->rows()->read( '', '', 50, 'json' );
		$this->assertSame( array( 3, 1, 2, 0, 41 ), array( $rows[0]['http_requests'], $rows[0]['http_failed'], $rows[0]['emails'], $rows[0]['emails_failed'], $rows[0]['queries'] ) );
		$this->assertSame( array( null, null, null, null, null ), array( $rows[1]['http_requests'], $rows[1]['http_failed'], $rows[1]['emails'], $rows[1]['emails_failed'], $rows[1]['queries'] ) );
	}

	public function test_error_is_cut_to_its_first_line_for_table_and_csv_only(): void {
		$this->store( 'perfcron_test_hook', 'failed', '2026-01-02 10:00:00', array( 'error' => "Boom\r\n#0 trace line" ) );

		foreach ( array( 'table', 'csv' ) as $format ) {
			$this->assertSame( 'Boom', $this->rows()->read( '', '', 50, $format )[0]['error'], $format );
		}
		foreach ( array( 'json', 'yaml' ) as $format ) {
			$this->assertSame( "Boom\r\n#0 trace line", $this->rows()->read( '', '', 50, $format )[0]['error'], $format );
		}
	}

	public function test_started_at_is_site_time_like_events_across_a_dst_change(): void {
		update_option( 'timezone_string', 'Europe/London' );
		$this->store( 'perfcron_test_summer', 'ok', '2026-07-01 12:00:00' );
		$this->store( 'perfcron_test_winter', 'ok', '2026-01-01 12:00:00' );

		$rows = $this->rows()->read( '', '', 50, 'table' );

		$this->assertSame( '2026-07-01 13:00:00 BST', $rows[0]['started_at'] );
		$this->assertSame( wp_date( 'Y-m-d H:i:s T', (int) strtotime( '2026-07-01 12:00:00 UTC' ) ), $rows[0]['started_at'] );
		$this->assertSame( '2026-01-01 12:00:00 GMT', $rows[1]['started_at'] );
	}

	public function test_filters_match_get_log(): void {
		$this->store( 'perfcron_test_a', 'ok', '2026-01-01 10:00:00' );
		$this->store( 'perfcron_test_a', 'failed', '2026-01-01 11:00:00' );
		$this->store( 'perfcron_test_b', 'failed', '2026-01-01 12:00:00' );
		$this->store( 'perfcron_test_a_more', 'failed', '2026-01-01 13:00:00' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		foreach ( array( array( 'perfcron_test_a', '' ), array( '', 'failed' ), array( 'perfcron_test_a', 'failed' ) ) as $filters ) {
			$request = new WP_REST_Request( 'GET', '/performant-cron/v1/log' );
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
			$request->set_query_params(
				array_filter(
					array(
						'hook'   => $filters[0],
						'status' => $filters[1],
					)
				)
			);
			$expected = array_column( rest_do_request( $request )->get_data()['runs'], 'id' );

			$this->assertNotEmpty( $expected );
			$this->assertSame( $expected, array_column( $this->rows()->read( $filters[0], $filters[1], 50, 'json' ), 'id' ) );
			$this->assertSame( count( $expected ), $this->rows()->count( $filters[0], $filters[1] ) );
		}
	}

	public function test_limit_defaults_to_50_and_0_means_all(): void {
		$rows = array();
		for ( $i = 0; $i < 60; $i++ ) {
			$rows[] = array(
				'hook'       => 'perfcron_test_many',
				'started_at' => gmdate( 'Y-m-d H:i:s', 1767225600 + $i ),
				'status'     => 'ok',
			);
		}
		$this->assertSame( 60, $this->log->record_many( $rows ) );

		$this->assertSame( 50, LogRows::DEFAULT_LIMIT );
		$this->assertCount( 50, $this->rows()->read( '', '', LogRows::DEFAULT_LIMIT, 'table' ) );
		$this->assertCount( 3, $this->rows()->read( '', '', 3, 'table' ) );
		$this->assertCount( 60, $this->rows()->read( '', '', 0, 'table' ) );
		$this->assertSame( 60, $this->rows()->count( '', '' ) );
	}

	public function test_empty_log_is_no_rows_and_a_count_of_0(): void {
		$this->assertSame( array(), $this->rows()->read( '', '', 50, 'table' ) );
		$this->assertSame( 0, $this->rows()->count( '', '' ) );
	}

	public function test_missing_table_is_a_failure_with_the_fix_and_writes_nothing(): void {
		$this->log->drop_table();

		$this->assertNull( $this->rows()->read( '', '', 50, 'table' ) );
		$this->assertNull( $this->rows()->count( '', '' ) );

		$message = $this->rows()->failure();
		$this->assertStringStartsWith( 'Run log unavailable: table missing.', $message );
		$this->assertStringContainsString( 'Repair', $message );
		$this->assertFalse( $this->log->table_exists() );
		$this->assertFalse( get_transient( RunLog::FAILURE_TRANSIENT ) );
		$this->assertFalse( get_option( 'perfcron_db_version' ) );
	}

	public function test_a_failed_read_on_an_existing_table_says_so(): void {
		$this->assertStringStartsWith( "Couldn't read the run log.", $this->rows()->failure() );
	}

	public function test_makes_no_http_request(): void {
		$calls = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$calls ) {
				++$calls;
				return $pre;
			}
		);
		$this->store( 'perfcron_test_hook', 'ok', '2026-01-01 10:00:00' );

		$this->rows()->read( '', '', 0, 'json' );
		$this->rows()->count( '', '' );
		$this->log->drop_table();
		$this->rows()->read( '', '', 50, 'table' );
		$this->rows()->failure();

		$this->assertSame( 0, $calls );
	}
}
