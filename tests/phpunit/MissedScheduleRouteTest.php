<?php
/**
 * SPEC §9 (RestController, MissedSchedule): GET /missed and POST /missed/publish.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Covers the missed-schedule routes: capability, nonce, argument schema.
 */
class MissedScheduleRouteTest extends WP_UnitTestCase {

	/**
	 * Admin user for the requests.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up() {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * A post that is still `future` and $seconds_past late.
	 *
	 * @param int $seconds_past Seconds late.
	 */
	private function missed_post( int $seconds_past ): int {
		global $wpdb;
		$id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- wp_insert_post() would turn a past `future` date into `publish`.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_status'   => 'future',
				'post_date'     => gmdate( 'Y-m-d H:i:s', time() - $seconds_past ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - $seconds_past ),
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * Send a request to the missed-schedule routes.
	 *
	 * @param string      $method GET or POST.
	 * @param string      $path   Path under the namespace.
	 * @param array|null  $body   JSON body, for POST.
	 * @param string|null $nonce  Nonce to send; null sends a valid one.
	 * @return \WP_REST_Response
	 */
	private function send( string $method, string $path, ?array $body = null, ?string $nonce = null ) {
		$request = new WP_REST_Request( $method, '/performant-cron/v1' . $path );
		$request->set_header( 'X-WP-Nonce', $nonce ?? wp_create_nonce( 'wp_rest' ) );
		if ( null !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	public function test_get_lists_missed_posts_for_an_administrator(): void {
		$id = $this->missed_post( 900 );

		$response = $this->send( 'GET', '/missed' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $id ), array_column( $response->get_data(), 'id' ) );
	}

	public function test_get_is_forbidden_without_the_capability(): void {
		$this->missed_post( 900 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->send( 'GET', '/missed' )->get_status() );
	}

	public function test_post_publishes_and_returns_a_result_per_id(): void {
		$id = $this->missed_post( 900 );

		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				array(
					'id'     => $id,
					'status' => 'published',
					'reason' => null,
				),
			),
			$response->get_data()
		);
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_post_is_forbidden_without_the_capability_and_publishes_nothing(): void {
		$id = $this->missed_post( 900 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) )->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_post_without_a_valid_nonce_is_refused(): void {
		$id = $this->missed_post( 900 );

		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ), 'bad-nonce' );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	/**
	 * Bodies the schema must refuse.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function invalid_bodies(): array {
		return array(
			'missing'        => array( array() ),
			'empty list'     => array( array( 'ids' => array() ) ),
			'zero id'        => array( array( 'ids' => array( 0 ) ) ),
			'negative id'    => array( array( 'ids' => array( -4 ) ) ),
			'not an integer' => array( array( 'ids' => array( 'abc' ) ) ),
			'over 100 items' => array( array( 'ids' => range( 1, 101 ) ) ),
		);
	}

	/**
	 * Every body in invalid_bodies() is refused with 400, and nothing is published.
	 *
	 * @dataProvider invalid_bodies
	 *
	 * @param array<string, mixed> $body Body the schema must refuse.
	 */
	public function test_post_rejects_bad_ids( array $body ): void {
		$id = $this->missed_post( 900 );

		$response = $this->send( 'POST', '/missed/publish', $body );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_hundred_ids_is_accepted(): void {
		$ids = array();
		for ( $i = 0; $i < 100; $i++ ) {
			$ids[] = $this->missed_post( 900 );
		}

		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => $ids ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 100, $response->get_data() );
	}
}
