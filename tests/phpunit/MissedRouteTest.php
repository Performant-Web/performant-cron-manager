<?php
/**
 * SPEC §8 F7, §9 REST: GET /missed and POST /missed/publish.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

require_once __DIR__ . '/MissedScheduleTest.php';

use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Sends real requests to the plugin's registered routes.
 */
class MissedRouteTest extends WP_UnitTestCase {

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
	 * Send a request to one of the routes.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path after the namespace.
	 * @param array<string, mixed> $params Params.
	 * @param bool                 $nonce  Whether to send a valid nonce.
	 * @return \WP_REST_Response
	 */
	private function send( string $method, string $path, array $params = array(), bool $nonce = true ) {
		$request = new WP_REST_Request( $method, '/performant-cron/v1' . $path );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body_params( $params );
		}
		return rest_do_request( $request );
	}

	public function test_lists_missed_posts_with_the_total(): void {
		$id       = MissedScheduleTest::stuck_post( 'post', HOUR_IN_SECONDS, 'Late post' );
		$response = $this->send( 'GET', '/missed' );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( $id, $data['posts'][0]['id'] );
		$this->assertSame( 'Late post', $data['posts'][0]['title'] );
	}

	public function test_publishes_and_reports_skipped(): void {
		$id        = MissedScheduleTest::stuck_post( 'post', HOUR_IN_SECONDS );
		$published = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$response  = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id, $published ) ) );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( array( $id ), wp_list_pluck( $data['published'], 'id' ) );
		$this->assertSame( array( $published ), wp_list_pluck( $data['skipped'], 'id' ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	/**
	 * Bad ids: missing, empty, not numbers, or more than 50.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function bad_ids(): array {
		return array(
			'missing'      => array( array() ),
			'empty'        => array( array( 'ids' => array() ) ),
			'not numbers'  => array( array( 'ids' => array( 'abc' ) ) ),
			'zero'         => array( array( 'ids' => array( 0 ) ) ),
			'more than 50' => array( array( 'ids' => range( 1, 51 ) ) ),
		);
	}

	/**
	 * Bad ids are a 400, and nothing is published.
	 *
	 * @dataProvider bad_ids
	 *
	 * @param array<string, mixed> $params Body params.
	 */
	public function test_bad_ids_are_a_400( array $params ): void {
		$id       = MissedScheduleTest::stuck_post( 'post', HOUR_IN_SECONDS );
		$response = $this->send( 'POST', '/missed/publish', $params );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_editors_get_a_403(): void {
		$id = MissedScheduleTest::stuck_post( 'post', HOUR_IN_SECONDS );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->send( 'GET', '/missed' )->get_status() );
		$this->assertSame( 403, $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) )->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_a_missing_nonce_is_a_403(): void {
		$id       = MissedScheduleTest::stuck_post( 'post', HOUR_IN_SECONDS );
		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ), false );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}
}
