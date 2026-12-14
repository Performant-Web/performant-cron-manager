<?php
/**
 * SPEC §8 F5, §9 REST: GET /as/actions, the past-due and failed lists (#125).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use ActionScheduler;
use Performant\CronManager\ActionSchedulerAdapter;
use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\RestController;
use Performant\CronManager\StoppedAlert;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Covers GET performant-cron/v1/as/actions.
 */
class AsActionsRouteTest extends WP_UnitTestCase {

	private const HOOK = 'perfcron_test_as_actions';

	public function set_up() {
		parent::set_up();
		global $wp_rest_server, $wpdb;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		// Our rows only: the counts below must not depend on what else the site has queued.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test fixture rows.
		$wpdb->query( "DELETE FROM {$wpdb->actionscheduler_actions}" );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Send GET /as/actions (or another namespace's copy).
	 *
	 * @param array<string, mixed> $params    Query parameters.
	 * @param bool                 $nonce     Whether to send a valid nonce.
	 * @param string               $route_ns  REST namespace.
	 * @return \WP_REST_Response
	 */
	private function get( array $params, bool $nonce = true, string $route_ns = 'performant-cron/v1' ) {
		$request = new WP_REST_Request( 'GET', "/{$route_ns}/as/actions" );
		$request->set_query_params( $params );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		return rest_do_request( $request );
	}

	private function admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Schedule one action and return its id.
	 *
	 * @param int    $offset Seconds from now it is due.
	 * @param string $group  Group slug.
	 * @param string $hook   Hook name.
	 */
	private function action( int $offset, string $group = 'perfcron-a', string $hook = self::HOOK ): int {
		return (int) as_schedule_single_action( time() + $offset, $hook, array( wp_rand() ), $group );
	}

	/**
	 * The ids of a response's rows, in order.
	 *
	 * @param array<string, mixed> $data Response data.
	 * @return int[]
	 */
	private static function ids( array $data ): array {
		return array_map( static fn( array $row ): int => $row['id'], $data['rows'] );
	}

	public function test_editor_is_forbidden(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$response = $this->get( array( 'status' => 'failed' ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'perfcron_forbidden', $response->get_data()['code'] );
	}

	public function test_missing_nonce_is_rejected(): void {
		$this->admin();
		$this->assertSame( 403, $this->get( array( 'status' => 'failed' ), false )->get_status() );
	}

	/**
	 * A bad argument is a 400 that names the field.
	 *
	 * @dataProvider bad_params
	 *
	 * @param array<string, mixed> $params Query parameters.
	 * @param string               $field  The field the error names.
	 */
	public function test_bad_params_are_400( array $params, string $field ): void {
		$this->admin();
		$response = $this->get( $params );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_param', $response->get_data()['code'] );
		$this->assertSame( $field, $response->get_data()['data']['field'] );
	}

	/**
	 * Arguments the schema rejects.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function bad_params(): array {
		return array(
			'no status'        => array( array(), 'status' ),
			'unknown status'   => array( array( 'status' => 'pending' ), 'status' ),
			'per_page too big' => array(
				array(
					'status'   => 'failed',
					'per_page' => 101,
				),
				'per_page',
			),
			'page zero'        => array(
				array(
					'status' => 'failed',
					'page'   => 0,
				),
				'page',
			),
		);
	}

	public function test_past_due_lists_late_pending_actions_oldest_first(): void {
		$this->admin();
		$this->action( HOUR_IN_SECONDS );
		$this->action( -5 * MINUTE_IN_SECONDS );
		$older = $this->action( -DAY_IN_SECONDS );
		$late  = $this->action( -HOUR_IN_SECONDS );

		$response = $this->get( array( 'status' => 'past-due' ) );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['available'] );
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( array( $older, $late ), self::ids( $data ) );
		$this->assertSame( 1, $data['page'] );
		$this->assertSame( 50, $data['per_page'] );
		$this->assertSame( 1, $data['pages'] );
		$row = $data['rows'][0];
		$this->assertSame( self::HOOK, $row['hook'] );
		$this->assertSame( 'perfcron-a', $row['group'] );
		$this->assertIsInt( $row['scheduled'] );
		$this->assertSame( wp_date( 'Y-m-d H:i:s T', $row['scheduled'] ), $row['scheduled_local'] );
		$this->assertSame( '1 day ago', $row['scheduled_relative'] );
		$this->assertArrayNotHasKey( 'last_log', $row );
	}

	public function test_failed_lists_failed_actions_with_last_log(): void {
		$this->admin();
		$id = $this->action( -HOUR_IN_SECONDS );
		ActionScheduler::store()->mark_failure( $id );
		ActionScheduler::logger()->log( $id, 'action failed via WP Cron: boom', as_get_datetime_object( time() + 10 ) );
		$this->action( -HOUR_IN_SECONDS );

		$data = $this->get( array( 'status' => 'failed' ) )->get_data();

		$this->assertSame( 1, $data['total'] );
		$this->assertSame( array( $id ), self::ids( $data ) );
		$this->assertSame( 'action failed via WP Cron: boom', $data['rows'][0]['last_log'] );
	}

	public function test_group_and_hook_filters_narrow_the_list_and_total(): void {
		$this->admin();
		$this->action( -HOUR_IN_SECONDS, 'perfcron-a' );
		$in_b  = $this->action( -HOUR_IN_SECONDS, 'perfcron-b' );
		$other = $this->action( -HOUR_IN_SECONDS, 'perfcron-b', 'perfcron_test_as_other' );

		$by_group = $this->get(
			array(
				'status' => 'past-due',
				'group'  => 'perfcron-b',
			)
		)->get_data();
		$both     = $this->get(
			array(
				'status' => 'past-due',
				'group'  => 'perfcron-b',
				'hook'   => 'perfcron_test_as_other',
			)
		)->get_data();

		$this->assertSame( 2, $by_group['total'] );
		$this->assertEqualsCanonicalizing( array( $in_b, $other ), self::ids( $by_group ) );
		$this->assertSame( 1, $both['total'] );
		$this->assertSame( array( $other ), self::ids( $both ) );
	}

	public function test_pages_hold_per_page_rows_and_total_counts_all(): void {
		$this->admin();
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->action( -$i * HOUR_IN_SECONDS );
		}

		$data = $this->get(
			array(
				'status'   => 'past-due',
				'page'     => 2,
				'per_page' => 2,
			)
		)->get_data();

		$this->assertSame( 3, $data['total'] );
		$this->assertCount( 1, $data['rows'] );
		$this->assertSame( 2, $data['page'] );
		$this->assertSame( 2, $data['pages'] );
	}

	public function test_without_action_scheduler_it_says_unavailable(): void {
		$this->admin();
		global $wpdb;
		$rest = new Rest( 'perfcron-test/v1' );
		$none = new ActionSchedulerAdapter( static fn(): bool => false );
		$log  = new RunLog( $wpdb );
		( new RestController( new CronReader(), new OwnerResolver(), $log, $none, new StoppedAlert( $log ) ) )->add_to( $rest );
		$rest->register_routes();

		$response = $this->get( array( 'status' => 'failed' ), true, 'perfcron-test/v1' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['available'] );
		$this->assertSame( array(), $response->get_data()['rows'] );
		$this->assertSame( 0, $response->get_data()['total'] );
	}
}
