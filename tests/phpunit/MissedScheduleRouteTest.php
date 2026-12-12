<?php
/**
 * SPEC §9 (RestController): GET /missed and POST /missed/publish need manage_options, a nonce, and valid ids.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Sends real requests to the routes through rest_do_request().
 */
class MissedScheduleRouteTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * A post scheduled 10 minutes ago, moved to `future` (the same way MissedScheduleTest does).
	 */
	private function make_missed(): int {
		global $wpdb;
		$id  = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Missed',
			)
		);
		$gmt = gmdate( 'Y-m-d H:i:s', time() - 600 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_status'   => 'future',
				'post_date'     => get_date_from_gmt( $gmt ),
				'post_date_gmt' => $gmt,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * Send a request to a missed-schedule route.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path under the namespace.
	 * @param array<string, mixed> $body   JSON body (POST only).
	 * @param bool                 $nonce  Whether to send a valid REST nonce.
	 * @return \WP_REST_Response
	 */
	private function send( string $method, string $path, array $body = array(), bool $nonce = true ) {
		$request = new WP_REST_Request( $method, '/performant-cron/v1' . $path );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	public function test_get_missed_lists_the_missed_posts(): void {
		$id = $this->make_missed();

		$response = $this->send( 'GET', '/missed' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $id ), array_column( $response->get_data(), 'id' ) );
	}

	public function test_get_missed_needs_manage_options(): void {
		$this->make_missed();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$response = $this->send( 'GET', '/missed' );

		$this->assertSame( 403, $response->get_status() );
	}

	public function test_get_missed_needs_a_nonce(): void {
		$this->make_missed();

		$response = $this->send( 'GET', '/missed', array(), false );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'perfcron_bad_nonce', $response->as_error()->get_error_code() );
	}

	public function test_publish_publishes_and_returns_a_result_per_id(): void {
		$id = $this->make_missed();

		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				array(
					'id'     => $id,
					'status' => 'published',
				),
			),
			$response->get_data()
		);
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_publish_needs_manage_options(): void {
		$id = $this->make_missed();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_publish_needs_a_nonce(): void {
		$id = $this->make_missed();

		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ), false );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	/**
	 * Bodies the schema must refuse.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function bad_bodies(): array {
		return array(
			'no ids'        => array( array() ),
			'empty list'    => array( array( 'ids' => array() ) ),
			'zero'          => array( array( 'ids' => array( 0 ) ) ),
			'negative'      => array( array( 'ids' => array( -3 ) ) ),
			'a string'      => array( array( 'ids' => array( 'abc' ) ) ),
			'more than 100' => array( array( 'ids' => range( 1, 101 ) ) ),
		);
	}

	/**
	 * Each bad body is a 400 with the one error shape.
	 *
	 * @dataProvider bad_bodies
	 * @param array<string, mixed> $body Body.
	 */
	public function test_publish_rejects_bad_ids_with_400( array $body ): void {
		$response = $this->send( 'POST', '/missed/publish', $body );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_param', $response->as_error()->get_error_code() );
	}

	public function test_publish_accepts_exactly_100_ids(): void {
		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => range( 1, 100 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 100, $response->get_data() );
	}
}
