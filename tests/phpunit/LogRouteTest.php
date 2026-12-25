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
	 * @return int The started_at timestamp written, so a test compares against it, not a second time() read.
	 */
	private function add( string $hook, string $status, int $ago ): int {
		$started_at = time() - $ago;
		$this->log->record(
			array(
				'run_id'      => 'abcdef0123456789',
				'hook'        => $hook,
				'owner'       => 'my-plugin',
				'started_at'  => gmdate( 'Y-m-d H:i:s', $started_at ),
				'duration_ms' => 15,
				'peak_mem_kb' => 4096,
				'status'      => $status,
				'error'       => 'failed' === $status ? 'RuntimeException: boom (file.php:12)' : null,
				'context'     => 'cron',
			)
		);
		return $started_at;
	}

	public function test_lists_newest_runs_first_with_paging(): void {
		$this->add( 'old_hook', 'ok', 600 );
		$written = $this->add( 'new_hook', 'failed', 60 );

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
		$this->assertSame( $written, $run['started_at'] );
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

	/**
	 * #230: the Log shows the owner as Events does, and what ran each row.
	 */
	public function test_rows_have_owner_and_context_labels(): void {
		// get_plugins() reads this cache first: WooCommerce "installed" without its files.
		wp_cache_set( 'plugins', array( '' => array( 'woocommerce/woocommerce.php' => array( 'Name' => 'WooCommerce' ) ) ), 'plugins' );
		$rows = array(
			'woo_hook'  => array( 'woocommerce', 'cron' ),
			'core_hook' => array( 'core', 'run_now_inline' ),
			'gone_hook' => array( 'removed-plugin', 'some_future_context' ),
		);
		foreach ( $rows as $hook => list( $owner, $context ) ) {
			$this->log->record(
				array(
					'hook'       => $hook,
					'owner'      => $owner,
					'started_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ),
					'status'     => 'ok',
					'context'    => $context,
				)
			);
		}

		$runs = array_column( $this->get()->get_data()['runs'], null, 'hook' );
		wp_cache_delete( 'plugins', 'plugins' );

		$this->assertSame( 'woocommerce', $runs['woo_hook']['owner'], 'The stored owner stays as stored.' );
		$this->assertSame( 'Plugin: WooCommerce', $runs['woo_hook']['owner_label'] );
		$this->assertSame( 'WordPress core', $runs['core_hook']['owner_label'] );
		$this->assertSame( 'removed-plugin', $runs['gone_hook']['owner_label'] );
		$this->assertSame( 'Cron', $runs['woo_hook']['context_label'] );
		$this->assertSame( 'Run now', $runs['core_hook']['context_label'] );
		$this->assertSame( 'some_future_context', $runs['gone_hook']['context_label'] );
	}

	public function test_a_row_without_owner_has_an_empty_owner_label(): void {
		$this->log->record(
			array(
				'hook'       => 'a_hook',
				'started_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ),
				'status'     => 'ok',
			)
		);
		$run = $this->get()->get_data()['runs'][0];
		$this->assertSame( '', $run['owner_label'] );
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

	/**
	 * #232: a no-handler run can be filtered for, and is not counted as a failure.
	 */
	public function test_filters_by_no_handler_which_is_not_a_failure(): void {
		$this->add( 'orphan_hook', 'no_handler', 60 );
		$this->add( 'a_hook', 'ok', 120 );

		$data = $this->get( array( 'status' => 'no_handler' ) )->get_data();

		$this->assertSame( 1, $data['total'] );
		$this->assertSame( array( 'orphan_hook' ), array_column( $data['runs'], 'hook' ) );
		$this->assertSame( 0, $this->log->failures_since( time() - HOUR_IN_SECONDS ) );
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

	public function test_a_failed_query_is_an_error_not_an_empty_log(): void {
		$this->add( 'a_hook', 'ok', 60 );
		$break    = static fn( string $sql ): string => str_replace( 'perfcron_log WHERE', 'perfcron_log_gone WHERE', $sql );
		add_filter( 'query', $break );
		$response = $this->get();
		remove_filter( 'query', $break );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'perfcron_log_query_failed', $response->get_data()['code'] );
	}

	public function test_runs_in_the_same_second_are_newest_first(): void {
		$second = gmdate( 'Y-m-d H:i:s', time() - 30 );
		foreach ( array( 'first_hook', 'second_hook', 'third_hook' ) as $hook ) {
			$this->log->record(
				array(
					'hook'       => $hook,
					'started_at' => $second,
					'status'     => 'ok',
				)
			);
		}

		$hooks = array_column( $this->get()->get_data()['runs'], 'hook' );

		$this->assertSame( array( 'third_hook', 'second_hook', 'first_hook' ), $hooks );
	}

	public function test_a_page_past_the_last_is_empty_with_the_real_total(): void {
		$this->add( 'a_hook', 'ok', 60 );
		$this->add( 'b_hook', 'ok', 120 );

		$data = $this->get(
			array(
				'per_page' => 1,
				'page'     => 5,
			)
		)->get_data();

		$this->assertSame( array(), $data['runs'] );
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( 2, $data['pages'] );
		$this->assertSame( 5, $data['page'] );
	}

	public function test_local_start_time_uses_the_site_timezone(): void {
		update_option( 'timezone_string', 'America/Toronto' );
		$this->log->record(
			array(
				'hook'       => 'a_hook',
				'started_at' => '2026-07-01 16:30:00',
				'status'     => 'ok',
			)
		);

		$run = $this->get()->get_data()['runs'][0];
		update_option( 'timezone_string', '' );

		$this->assertSame( strtotime( '2026-07-01 16:30:00 UTC' ), $run['started_at'] );
		$this->assertSame( '2026-07-01 12:30:00 EDT', $run['started_at_local'] );
	}

	/**
	 * Store one row with its five activity counts and read it back through the route.
	 *
	 * @param array<int, int|null> $counts http, http failed, mail, mail failed, queries.
	 * @return array<string, mixed>
	 */
	private function run_with_counts( array $counts ): array {
		$names = array( 'http_count', 'http_failed', 'mail_count', 'mail_failed', 'query_count' );
		$this->log->record(
			array(
				'hook'       => 'counted',
				'started_at' => gmdate( 'Y-m-d H:i:s', time() - 5 ),
				'status'     => 'ok',
			) + array_combine( $names, $counts )
		);
		return $this->get()->get_data()['runs'][0];
	}

	public function test_a_row_carries_its_counts_and_the_activity_sentence(): void {
		$run = $this->run_with_counts( array( 3, 1, 2, 0, 41 ) );
		$this->assertSame( 3, $run['http_count'] );
		$this->assertSame( 1, $run['http_failed'] );
		$this->assertSame( 2, $run['mail_count'] );
		$this->assertSame( 0, $run['mail_failed'] );
		$this->assertSame( 41, $run['query_count'] );
		$this->assertSame( '3 HTTP requests (1 failed), 2 emails, 41 queries', $run['activity'] );
	}

	public function test_activity_sentence_is_singular_and_marks_failed_mail(): void {
		$run = $this->run_with_counts( array( 1, 0, 1, 1, 1 ) );
		$this->assertSame( '1 HTTP request, 1 email (1 failed), 1 query', $run['activity'] );
	}

	public function test_activity_of_five_zeros_says_nothing_was_counted(): void {
		$run = $this->run_with_counts( array( 0, 0, 0, 0, 0 ) );
		$this->assertSame( 'No HTTP requests, emails or queries counted', $run['activity'] );
	}

	public function test_an_old_row_has_null_counts_and_no_activity(): void {
		$run = $this->run_with_counts( array( null, null, null, null, null ) );
		foreach ( array( 'http_count', 'http_failed', 'mail_count', 'mail_failed', 'query_count', 'activity' ) as $key ) {
			$this->assertNull( $run[ $key ], $key );
		}
	}

	public function test_duration_and_memory_are_localised(): void {
		global $wp_locale;
		$this->log->record(
			array(
				'hook'        => 'slow_hook',
				'started_at'  => gmdate( 'Y-m-d H:i:s', time() - 60 ),
				'duration_ms' => 1234567,
				'peak_mem_kb' => 20480,
				'status'      => 'ok',
			)
		);
		$this->log->record(
			array(
				'hook'        => 'fast_hook',
				'started_at'  => gmdate( 'Y-m-d H:i:s', time() - 30 ),
				'duration_ms' => 250,
				'peak_mem_kb' => 512,
				'status'      => 'ok',
			)
		);
		$point                                     = $wp_locale->number_format['decimal_point'];
		$thousands                                 = $wp_locale->number_format['thousands_sep'];
		$wp_locale->number_format['decimal_point'] = ',';
		$wp_locale->number_format['thousands_sep'] = '.';

		$runs                                      = $this->get()->get_data()['runs'];
		$wp_locale->number_format['decimal_point'] = $point;
		$wp_locale->number_format['thousands_sep'] = $thousands;

		// Under a second in milliseconds, then seconds with one decimal; sizes through size_format().
		$this->assertSame( '250 ms', $runs[0]['duration'] );
		$this->assertSame( '512 KB', $runs[0]['peak_mem'] );
		$this->assertSame( '1.234,6 s', $runs[1]['duration'] );
		$this->assertSame( '20 MB', $runs[1]['peak_mem'] );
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
