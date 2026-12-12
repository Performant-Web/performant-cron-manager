<?php
/**
 * SPEC §8 F7, §9 (MissedSchedule): GET /missed and POST /missed/publish.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Covers the missed-schedule routes: capability, nonce and argument rules.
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
	 * A missed post, scheduled 10 minutes ago.
	 */
	private function missed_post(): int {
		$gmt = gmdate( 'Y-m-d H:i:s', time() - 600 );
		$id  = self::factory()->post->create(
			array(
				'post_status'   => 'draft',
				'post_date_gmt' => $gmt,
				'post_date'     => get_date_from_gmt( $gmt ),
			)
		);
		// Past-dated future posts are published on insert; cron leaves them as future, so write that directly.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'future' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- cron leaves this state; wp_insert_post can't.
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * Send a request to a missed-schedule route.
	 *
	 * @param string               $method GET or POST.
	 * @param string               $path   Route path after the namespace.
	 * @param array<string, mixed> $body   JSON body.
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

	public function test_get_missed_lists_the_missed_posts(): void {
		$id       = $this->missed_post();
		$response = $this->send( 'GET', '/missed' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $id ), array_column( $response->get_data(), 'id' ) );
	}

	public function test_get_missed_needs_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( 403, $this->send( 'GET', '/missed' )->get_status() );
	}

	public function test_publish_publishes_and_returns_a_result_per_id(): void {
		$id       = $this->missed_post();
		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id, 999999 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'published', $response->get_data()[0]['status'] );
		$this->assertSame( 'not_found', $response->get_data()[1]['reason'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_publish_needs_manage_options(): void {
		$id = $this->missed_post();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( 403, $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) )->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_publish_needs_the_rest_nonce(): void {
		$id = $this->missed_post();

		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ), false );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	/**
	 * Bad ids are rejected before anything is published.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function provide_bad_ids(): array {
		return array(
			'missing'        => array( array() ),
			'empty list'     => array( array( 'ids' => array() ) ),
			'101 items'      => array( array( 'ids' => range( 1, 101 ) ) ),
			'zero'           => array( array( 'ids' => array( 0 ) ) ),
			'negative'       => array( array( 'ids' => array( -4 ) ) ),
			'not an integer' => array( array( 'ids' => array( 'abc' ) ) ),
			'fraction'       => array( array( 'ids' => array( 1.5 ) ) ),
		);
	}

	/**
	 * Bad ids are rejected with 400.
	 *
	 * @dataProvider provide_bad_ids
	 *
	 * @param array<string, mixed> $body Request body.
	 */
	public function test_publish_rejects_bad_ids_with_400( array $body ): void {
		$response = $this->send( 'POST', '/missed/publish', $body );

		$this->assertSame( 400, $response->get_status() );
	}

	public function test_publish_accepts_exactly_100_ids(): void {
		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => range( 1, 100 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 100, $response->get_data() );
	}
}
