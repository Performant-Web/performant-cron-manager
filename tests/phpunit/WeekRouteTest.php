<?php
/**
 * F13 GET /week (SPEC §8 F13, §10).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.DB.DirectDatabaseQuery -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Tests\Fixtures\Builder;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/Builder.php';

/**
 * The route: permission, the missing-table state, and the budget on the large fixture.
 */
class WeekRouteTest extends WP_UnitTestCase {

	/**
	 * Run log.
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
	 * Send GET /week.
	 *
	 * @return \WP_REST_Response
	 */
	private function get() {
		$request = new WP_REST_Request( 'GET', '/performant-cron/v1/week' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		return rest_do_request( $request );
	}

	/**
	 * Store a failed run.
	 *
	 * @param string $hook Hook.
	 * @param int    $ago  Seconds ago.
	 */
	private function add_failure( string $hook, int $ago ): void {
		$this->log->record(
			array(
				'run_id'     => 'abcdef0123456789',
				'hook'       => $hook,
				'owner'      => 'my-plugin',
				'started_at' => gmdate( 'Y-m-d H:i:s', time() - $ago ),
				'status'     => 'failed',
				'error'      => "RuntimeException: boom\nstack",
				'context'    => 'cron',
			)
		);
	}

	public function test_an_administrator_gets_the_three_keys(): void {
		$this->add_failure( 'my_hook', 60 );
		$response = $this->get();
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertArrayHasKey( 'upcoming', $data );
		$this->assertArrayHasKey( 'failures', $data );
		$this->assertNull( $data['log_error'] );
		$this->assertSame( 'RuntimeException: boom', $data['failures'][0]['hooks'][0]['last_error'] );
	}

	public function test_a_subscriber_gets_403_and_no_data(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$response = $this->get();
		$this->assertSame( 403, $response->get_status() );
		$data = $response->get_data();
		$this->assertArrayNotHasKey( 'upcoming', $data );
		$this->assertArrayNotHasKey( 'failures', $data );
	}

	public function test_a_missing_table_keeps_the_events_half(): void {
		$this->log->drop_table();
		$data = $this->get()->get_data();
		$this->assertIsArray( $data['upcoming'] );
		$this->assertSame( array(), $data['failures'] );
		$this->assertSame( 'perfcron_log_missing', $data['log_error']['code'] );
	}

	public function test_the_large_fixture_stays_within_budget_and_writes_nothing(): void {
		global $wpdb;
		$builder = new Builder();
		$builder->reset();
		$builder->cron_events( 10000 );
		for ( $day = 0; $day < 7; $day++ ) {
			$this->add_failure( "week_hook_$day", $day * DAY_IN_SECONDS + 60 );
		}
		$cron    = _get_cron_array();
		$options = $wpdb->get_var( "SELECT MD5(GROUP_CONCAT(option_name, option_value ORDER BY option_name)) FROM {$wpdb->options}" );
		$table   = $this->log->table();
		$rows    = $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$queries = array();
		$count   = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $count );
		$start = hrtime( true );
		$data  = $this->get()->get_data();
		$ms    = ( hrtime( true ) - $start ) / 1e6;
		remove_filter( 'query', $count );

		$this->assertNotEmpty( $data['failures'] );
		$this->assertLessThanOrEqual( 5, count( $queries ), "GET /week ran:\n" . implode( "\n", $queries ) );
		$this->assertLessThanOrEqual( 1500, $ms, sprintf( 'GET /week took %.0f ms.', $ms ) );
		$this->assertSame( $cron, _get_cron_array() );
		$this->assertSame( $options, $wpdb->get_var( "SELECT MD5(GROUP_CONCAT(option_name, option_value ORDER BY option_name)) FROM {$wpdb->options}" ) );
		$this->assertSame( $rows, $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$builder->reset();
	}
}
