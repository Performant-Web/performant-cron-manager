<?php
/**
 * SPEC §8 F2, §9 (RestController): GET /events with owner, status, filters and search.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\Tests\Fixtures\Builder;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/Builder.php';

/**
 * Covers GET performant-cron/v1/events.
 */
class EventsRouteTest extends WP_UnitTestCase {

	// Either side of Europe/Berlin's 2027 spring change at 01:00 UTC, as in CronReaderEdgeCasesTest.
	private const BEFORE_DST = 1806193800; // 2027-03-28 00:30 UTC.
	private const AFTER_DST  = 1806197400; // 2027-03-28 01:30 UTC.

	public function set_up() {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		_set_cron_array( array() );
		remove_all_actions( 'perfcron_test_handled' );
		add_action( 'perfcron_test_handled', static function (): void {} );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Send GET /events.
	 *
	 * @param array<string, string> $params Query params.
	 * @return \WP_REST_Response
	 */
	private function get( array $params = array() ) {
		$request = new WP_REST_Request( 'GET', '/performant-cron/v1/events' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_query_params( $params );
		return rest_do_request( $request );
	}

	public function test_lists_events_with_owner_status_and_times(): void {
		wp_schedule_event( time() + 3600, 'hourly', 'perfcron_test_handled', array( 'x' ) );
		wp_schedule_single_event( time() - 600, 'perfcron_test_nobody' );

		$response = $this->get();
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 2, $data['total'] );

		$by_hook = array_column( $data['events'], null, 'hook' );
		$this->assertSame( 'scheduled', $by_hook['perfcron_test_handled']['status'] );
		$this->assertSame( 'plugin', $by_hook['perfcron_test_handled']['owner']['type'] );
		$this->assertSame( 'hourly', $by_hook['perfcron_test_handled']['schedule'] );
		$this->assertSame( array( 'x' ), $by_hook['perfcron_test_handled']['args'] );
		$this->assertNotEmpty( $by_hook['perfcron_test_handled']['next_run_local'] );
		$this->assertNotEmpty( $by_hook['perfcron_test_handled']['next_run_relative'] );

		$this->assertSame( 'orphaned', $by_hook['perfcron_test_nobody']['status'] );
		$this->assertSame( 'Orphaned: nothing handles this event', $by_hook['perfcron_test_nobody']['owner']['label'] );
	}

	public function test_overdue_and_paused_statuses(): void {
		wp_schedule_single_event( time() - 3600, 'perfcron_test_handled', array( 'late' ) );
		wp_schedule_single_event( time() + 3600, 'perfcron_test_handled', array( 'held' ) );
		update_option( 'perfcron_paused_hooks', array( \Performant\CronManager\CronReader::pause_key( 'perfcron_test_handled', array( 'held' ) ) ), false );

		$by_args = array();
		foreach ( $this->get()->get_data()['events'] as $event ) {
			$by_args[ $event['args'][0] ] = $event['status'];
		}
		$this->assertSame( 'overdue', $by_args['late'] );
		$this->assertSame( 'paused', $by_args['held'] );
	}

	/**
	 * Overdue means more than 10 minutes past due, as in WP Crontrol (Mike's decision on #39).
	 */
	public function test_overdue_waits_ten_minutes_past_due(): void {
		wp_schedule_single_event( time() - 9 * MINUTE_IN_SECONDS, 'perfcron_test_handled', array( 'nine' ) );
		wp_schedule_single_event( time() - 11 * MINUTE_IN_SECONDS, 'perfcron_test_handled', array( 'eleven' ) );

		$by_args = $this->statuses_by_first_arg();
		$this->assertSame( 'scheduled', $by_args['nine'] );
		$this->assertSame( 'overdue', $by_args['eleven'] );
		$this->assertSame( 1, $this->get( array( 'status' => 'overdue' ) )->get_data()['total'] );
	}

	public function test_overdue_grace_is_filterable(): void {
		wp_schedule_single_event( time() - 2 * MINUTE_IN_SECONDS, 'perfcron_test_handled', array( 'two' ) );
		wp_schedule_single_event( time() - 30, 'perfcron_test_handled', array( 'half' ) );
		$grace = static fn (): int => MINUTE_IN_SECONDS;
		add_filter( 'perfcron_overdue_grace', $grace );

		$by_args = $this->statuses_by_first_arg();
		remove_filter( 'perfcron_overdue_grace', $grace );
		$this->assertSame( 'overdue', $by_args['two'] );
		$this->assertSame( 'scheduled', $by_args['half'] );
	}

	public function test_negative_overdue_grace_counts_as_zero(): void {
		wp_schedule_single_event( time() - 5, 'perfcron_test_handled', array( 'just' ) );
		$grace = static fn (): int => -600;
		add_filter( 'perfcron_overdue_grace', $grace );

		$by_args = $this->statuses_by_first_arg();
		remove_filter( 'perfcron_overdue_grace', $grace );
		$this->assertSame( 'overdue', $by_args['just'] );
	}

	/**
	 * Status of each listed event, keyed by its first argument.
	 *
	 * @return array<string, string>
	 */
	private function statuses_by_first_arg(): array {
		$by_args = array();
		foreach ( $this->get()->get_data()['events'] as $event ) {
			$by_args[ $event['args'][0] ] = $event['status'];
		}
		return $by_args;
	}

	public function test_filters_by_status_owner_and_search(): void {
		wp_schedule_single_event( time() + 60, 'perfcron_test_handled' );
		wp_schedule_single_event( time() + 61, 'perfcron_test_nobody' );
		wp_schedule_single_event( time() + 62, 'wp_version_check' );

		$this->assertSame( 1, $this->get( array( 'status' => 'orphaned' ) )->get_data()['total'] );
		$this->assertSame( 1, $this->get( array( 'owner' => 'core' ) )->get_data()['total'] );
		$this->assertSame( 1, $this->get( array( 'owner' => 'orphaned' ) )->get_data()['total'] );
		$this->assertSame( 1, $this->get( array( 'search' => 'NOBODY' ) )->get_data()['total'] );
		$this->assertSame( 3, $this->get()->get_data()['total'] );
	}

	public function test_paginates_and_keeps_the_filtered_total(): void {
		for ( $i = 0; $i < 7; $i++ ) {
			wp_schedule_single_event( time() + 60 + $i, 'perfcron_test_handled', array( $i ) );
		}
		wp_schedule_single_event( time() + 30, 'perfcron_test_nobody' );

		$first = $this->get( array( 'per_page' => '3' ) )->get_data();
		$this->assertSame( 8, $first['total'] );
		$this->assertSame( 1, $first['page'] );
		$this->assertSame( 3, $first['per_page'] );
		$this->assertSame( 3, $first['pages'] );
		$this->assertCount( 3, $first['events'] );
		$this->assertSame( 'perfcron_test_nobody', $first['events'][0]['hook'], 'Soonest first, across pages.' );

		$last = $this->get(
			array(
				'per_page' => '3',
				'page'     => '3',
			)
		)->get_data();
		$this->assertSame( array( array( 5 ), array( 6 ) ), array_column( $last['events'], 'args' ) );

		$filtered = $this->get(
			array(
				'status'   => 'scheduled',
				'per_page' => '5',
				'page'     => '2',
			)
		)->get_data();
		$this->assertSame( 7, $filtered['total'] );
		$this->assertCount( 2, $filtered['events'] );

		$this->assertSame( array(), $this->get( array( 'page' => '9' ) )->get_data()['events'] );
	}

	public function test_per_page_defaults_and_is_capped(): void {
		$data = $this->get()->get_data();
		$this->assertSame( 50, $data['per_page'] );
		$this->assertSame( 1, $data['page'] );
		$this->assertSame( 0, $data['pages'] );
		$this->assertSame( 400, $this->get( array( 'per_page' => '101' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'per_page' => '0' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'page' => '0' ) )->get_status() );
	}

	public function test_a_bad_filter_value_is_rejected(): void {
		$this->assertSame( 400, $this->get( array( 'status' => 'nonsense' ) )->get_status() );
	}

	public function test_owner_filter_takes_one_plugin_and_lists_owners_with_counts(): void {
		wp_schedule_single_event( time() + 60, 'perfcron_test_handled', array( 1 ) );
		wp_schedule_single_event( time() + 61, 'perfcron_test_handled', array( 2 ) );
		wp_schedule_single_event( time() + 62, 'perfcron_test_nobody' );
		wp_schedule_single_event( time() + 63, 'wp_version_check' );

		$data = $this->get( array( 'owner' => 'plugin:performant-cron-manager' ) )->get_data();
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( array( 'perfcron_test_handled', 'perfcron_test_handled' ), array_column( $data['events'], 'hook' ) );
		$this->assertSame(
			array(
				array(
					'value' => 'plugin:performant-cron-manager',
					'label' => 'Plugin: Performant Cron Manager',
					'count' => 2,
				),
			),
			$data['owners'],
			'The owner list ignores the filters, so the select keeps every choice.'
		);
		$this->assertSame( 0, $this->get( array( 'owner' => 'plugin:not-installed' ) )->get_data()['total'] );
		$this->assertSame( 2, $this->get( array( 'search' => 'Performant Cron' ) )->get_data()['total'] );
	}

	public function test_an_invalid_owner_is_rejected(): void {
		foreach ( array( 'nonsense', 'core:wordpress', 'plugin:', 'plugin:a:b', 'orphaned:x' ) as $owner ) {
			$response = $this->get( array( 'owner' => $owner ) );
			$this->assertSame( 400, $response->get_status(), $owner );
			$this->assertSame( 'perfcron_invalid_param', $response->as_error()->get_error_code(), $owner ); // Core\Rest's code for every bad param.
		}
	}

	/**
	 * Europe/Berlin moves from CET to CEST at 01:00 UTC on 2027-03-28 (#171, SPEC §12).
	 */
	public function test_local_times_follow_the_site_timezone_across_a_dst_change(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		wp_schedule_single_event( self::BEFORE_DST, 'perfcron_test_handled', array( 'before' ) );
		wp_schedule_single_event( self::AFTER_DST, 'perfcron_test_handled', array( 'after' ) );

		$events = $this->get()->get_data()['events'];
		$this->assertSame( '2027-03-28 01:30:00 CET', $events[0]['next_run_local'] );
		$this->assertSame( '2027-03-28 03:30:00 CEST', $events[1]['next_run_local'] );
		$this->assertSame( self::AFTER_DST - self::BEFORE_DST, $events[1]['next_run'] - $events[0]['next_run'] );

		update_option( 'timezone_string', 'UTC' );
		$utc = $this->get()->get_data()['events'];
		$this->assertSame( array_column( $utc, 'next_run_relative' ), array_column( $events, 'next_run_relative' ), 'Relative phrases come from UTC timestamps.' );
	}

	/**
	 * #226: a core hook a plugin also hooks is core's, under the core filter, with the plugin in `also`.
	 */
	public function test_a_core_hook_a_plugin_also_hooks_is_listed_under_core_with_also(): void {
		$plugin = static function (): void {};
		add_action( 'wp_scheduled_delete', $plugin );
		wp_schedule_event( time() + 60, 'daily', 'wp_scheduled_delete' );
		wp_schedule_single_event( time() + 61, 'perfcron_test_handled' );

		$core = $this->get( array( 'owner' => 'core' ) )->get_data();
		remove_action( 'wp_scheduled_delete', $plugin );

		$this->assertSame( 1, $core['total'] );
		$this->assertSame( 'wp_scheduled_delete', $core['events'][0]['hook'] );
		$this->assertSame( 'WordPress core', $core['events'][0]['owner']['label'] );
		$this->assertSame( array( 'Plugin: Performant Cron Manager' ), $core['events'][0]['owner']['also'] );
	}

	public function test_a_deactivated_plugins_past_event_is_found_only_under_orphaned(): void {
		// Its plugin is gone, so nothing handles the hook; it was due an hour ago.
		wp_schedule_event( time() - HOUR_IN_SECONDS, 'hourly', 'perfcron_test_deactivated' );

		$event = $this->get()->get_data()['events'][0];
		$this->assertSame( 'orphaned', $event['status'] );
		$this->assertSame( 'orphaned', $event['owner']['type'] );
		$this->assertSame( 1, $this->get( array( 'status' => 'orphaned' ) )->get_data()['total'] );
		$this->assertSame( 0, $this->get( array( 'status' => 'overdue' ) )->get_data()['total'] );
		$this->assertSame( 0, $this->get( array( 'status' => 'scheduled' ) )->get_data()['total'] );
	}

	/**
	 * SPEC §10, §12: 10,000 events page correctly, well inside the 256 MB admin memory limit.
	 */
	public function test_ten_thousand_events_page_correctly_within_memory(): void {
		$builder = new Builder();
		$this->assertSame( 10000, $builder->cron_events( 10000 ) );
		$expected = array_slice( array_column( ( new CronReader() )->events(), 'key' ), 150, 50 );
		gc_collect_cycles();

		$before = memory_get_usage();
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage(); // PHP 8.2+; on 8.0 and 8.1 the peak so far is counted too, which only overstates.
		}
		$start    = hrtime( true );
		$response = $this->get(
			array(
				'per_page' => '50',
				'page'     => '4',
			)
		);
		$ms       = ( hrtime( true ) - $start ) / 1e6;
		$added    = memory_get_peak_usage() - $before;
		$builder->reset();
		fwrite( STDERR, sprintf( "\n[#171] GET /events?per_page=50 on 10,000 events: %.0f ms, %.1f MB peak added\n", $ms, $added / MB_IN_BYTES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the PR reports the measurement.

		$data = $response->get_data();
		$this->assertSame( 10000, $data['total'] );
		$this->assertSame( '10000', (string) $response->get_headers()['X-WP-Total'] );
		$this->assertSame( '200', (string) $response->get_headers()['X-WP-TotalPages'] );
		$this->assertSame( 4, $data['page'] );
		$this->assertSame( 200, $data['pages'] );
		$this->assertSame( $expected, array_column( $data['events'], 'key' ) );
		$this->assertLessThan( 64 * MB_IN_BYTES, $added, sprintf( 'The route added %.1f MB.', $added / MB_IN_BYTES ) );
	}

	public function test_requires_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get()->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get()->get_status() );
	}

	/**
	 * #234: each row carries its hook's latest run, from one query for the page; null with no row.
	 */
	public function test_rows_carry_the_last_run_of_their_hook(): void {
		$log  = $this->real_log();
		$runs = array(
			array( 120, 'ok', null ),
			array( 60, 'failed', "Fatal: boom\nStack trace" ),
		);
		foreach ( $runs as list( $ago, $status, $error ) ) {
			$log->record(
				array(
					'hook'       => 'perfcron_test_handled',
					'started_at' => gmdate( 'Y-m-d H:i:s', time() - $ago ),
					'status'     => $status,
					'error'      => $error,
				)
			);
		}
		wp_schedule_event( time() + 3600, 'hourly', 'perfcron_test_handled' );
		wp_schedule_single_event( time() + 60, 'perfcron_test_nobody' );

		$queries = array();
		$watch   = static function ( string $sql ) use ( &$queries ): string {
			if ( str_contains( $sql, 'perfcron_log' ) ) {
				$queries[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $watch );
		$events = $this->get()->get_data()['events'];
		remove_filter( 'query', $watch );
		$log->drop_table();

		$this->assertCount( 1, $queries, 'One run-log query for the page.' );
		$by_hook = array_column( $events, 'last_run', 'hook' );
		$this->assertSame( 'failed', $by_hook['perfcron_test_handled']['status'] );
		$this->assertSame( 'Fatal: boom', $by_hook['perfcron_test_handled']['error_first_line'] );
		$this->assertArrayHasKey( 'perfcron_test_nobody', $by_hook );
		$this->assertNull( $by_hook['perfcron_test_nobody'] );
	}

	/**
	 * #234: a missing run-log table gives null everywhere, not an error.
	 */
	public function test_last_run_is_null_when_the_log_table_is_missing(): void {
		$this->real_log()->drop_table();
		wp_schedule_event( time() + 3600, 'hourly', 'perfcron_test_handled' );

		$response = $this->get();
		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( $response->get_data()['events'][0]['last_run'] );
	}

	/**
	 * A real run-log table (not the suite's temporary one), fresh and empty. The caller drops it.
	 */
	private function real_log(): RunLog {
		global $wpdb;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$log = new RunLog( $wpdb );
		$log->drop_table();
		$log->create_table();
		return $log;
	}
}
