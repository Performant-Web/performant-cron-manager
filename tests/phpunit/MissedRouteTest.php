<?php
/**
 * SPEC §8 F7, §9 (RestController): GET /missed and POST /missed/publish.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Sends real requests to the plugin's routes through rest_do_request().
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
	 * A post stuck in `future` an hour after its time.
	 */
	private function missed_post(): int {
		global $wpdb;
		$id   = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$date = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the only way to leave a past-dated post in `future`.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_status'   => 'future',
				'post_date'     => get_date_from_gmt( $date ),
				'post_date_gmt' => $date,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * Send a request with a valid nonce.
	 *
	 * @param string                    $method HTTP method.
	 * @param string                    $path   Path under the namespace.
	 * @param array<string, mixed>|null $body   JSON body.
	 * @return \WP_REST_Response
	 */
	private function send( string $method, string $path, ?array $body = null ) {
		$request = new WP_REST_Request( $method, '/performant-cron/v1' . $path );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		if ( null !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	public function test_get_missed_lists_the_missed_posts(): void {
		$id = $this->missed_post();

		$response = $this->send( 'GET', '/missed' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $id ), array_column( $response->get_data(), 'id' ) );
	}

	public function test_post_publish_publishes_and_answers_per_id(): void {
		$id = $this->missed_post();

		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'published', $response->get_data()[0]['result'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_user_without_manage_options_is_refused(): void {
		$id = $this->missed_post();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$get  = $this->send( 'GET', '/missed' );
		$post = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );

		$this->assertSame( 403, $get->get_status() );
		$this->assertSame( 'perfcron_forbidden', $get->as_error()->get_error_code() );
		$this->assertSame( 403, $post->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	/**
	 * Bad `ids` values.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function bad_ids(): array {
		return array(
			'missing'   => array( array() ),
			'empty'     => array( array( 'ids' => array() ) ),
			// A scalar is accepted: WordPress reads it as a one-item list (rest_is_array()).
			'an object' => array( array( 'ids' => array( 'id' => 5 ) ) ),
			'zero'      => array( array( 'ids' => array( 0 ) ) ),
			'negative'  => array( array( 'ids' => array( -3 ) ) ),
			'text'      => array( array( 'ids' => array( 'abc' ) ) ),
			'101 items' => array( array( 'ids' => range( 1, 101 ) ) ),
		);
	}

	/**
	 * Each bad `ids` is a 400 in the one error shape, and nothing is published.
	 *
	 * @dataProvider bad_ids
	 *
	 * @param array<string, mixed> $body JSON body.
	 */
	public function test_bad_ids_are_refused( array $body ): void {
		$id = $this->missed_post();

		$response = $this->send( 'POST', '/missed/publish', $body );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_param', $response->as_error()->get_error_code() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_100_ids_are_accepted(): void {
		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => range( 900001, 900100 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 100, $response->get_data() );
	}
}
