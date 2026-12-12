<?php
/**
 * SPEC §8 F7, §9 (RestController, MissedSchedule): GET /missed and POST /missed/publish.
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
 * Sends real requests to the F7 routes through rest_do_request().
 */
class MissedScheduleRouteTest extends WP_UnitTestCase {

	/**
	 * Run log, dropped after each test.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	public function set_up() {
		global $wpdb, $wp_rest_server;
		parent::set_up();
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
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
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * A future post 600 seconds past its publish time.
	 */
	private function missed_post(): int {
		$future = gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS );
		$id     = self::factory()->post->create(
			array(
				'post_status'   => 'future',
				'post_date'     => get_date_from_gmt( $future ),
				'post_date_gmt' => $future,
			)
		);

		$late = gmdate( 'Y-m-d H:i:s', time() - 600 );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_date'     => get_date_from_gmt( $late ),
				'post_date_gmt' => $late,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * Send a request with a valid nonce unless told otherwise.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path under the namespace.
	 * @param array<string, mixed> $body   Body parameters (POST).
	 * @param bool                 $nonce  Whether to send the REST nonce.
	 * @return \WP_REST_Response
	 */
	private function send( string $method, string $path, array $body = array(), bool $nonce = true ) {
		$request = new WP_REST_Request( $method, '/performant-cron/v1' . $path );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		$request->set_body_params( $body );
		return rest_do_request( $request );
	}

	public function test_get_missed_lists_missed_posts(): void {
		$id = $this->missed_post();

		$response = $this->send( 'GET', '/missed' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $id, $response->get_data()[0]['id'] );
		$this->assertSame( 600, $response->get_data()[0]['seconds_late'] );
	}

	public function test_publish_returns_one_result_per_id(): void {
		$id = $this->missed_post();

		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id, $id + 1000000 ) ) );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( array( 'published', 'skipped' ), array_column( $data, 'status' ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_both_routes_need_manage_options(): void {
		$this->missed_post();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->send( 'GET', '/missed' )->get_status() );
		$this->assertSame( 403, $this->send( 'POST', '/missed/publish', array( 'ids' => array( 1 ) ) )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->send( 'GET', '/missed' )->get_status() );
		$this->assertSame( 401, $this->send( 'POST', '/missed/publish', array( 'ids' => array( 1 ) ) )->get_status() );
	}

	public function test_publish_needs_the_rest_nonce(): void {
		$id = $this->missed_post();

		$this->assertSame( 403, $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ), false )->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	/**
	 * Values of `ids` the route must refuse.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function bad_ids_provider(): array {
		return array(
			'missing'       => array( null ),
			'empty list'    => array( array() ),
			'not a list'    => array( 'abc' ),
			'zero'          => array( array( 0 ) ),
			'negative'      => array( array( -3 ) ),
			'string id'     => array( array( 'abc' ) ),
			'fractional id' => array( array( 1.5 ) ),
			'more than 100' => array( range( 1, 101 ) ),
		);
	}

	/**
	 * Bad `ids` values get a 400 before anything is published.
	 *
	 * @dataProvider bad_ids_provider
	 *
	 * @param mixed $ids The ids value to send.
	 */
	public function test_publish_rejects_bad_ids( $ids ): void {
		$body = null === $ids ? array() : array( 'ids' => $ids );
		$this->assertSame( 400, $this->send( 'POST', '/missed/publish', $body )->get_status() );
	}

	public function test_publish_accepts_exactly_100_ids(): void {
		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => range( 1, 100 ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 100, $response->get_data() );
	}
}
