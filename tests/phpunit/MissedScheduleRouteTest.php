<?php
/**
 * SPEC §8 F7, §9 REST: GET performant-cron/v1/missed and POST performant-cron/v1/missed/publish.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Covers the two missed-schedule routes: manage_options, a nonce, and validated ids.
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
	 * A future post that is an hour past its time, set the way a missed one looks in the database.
	 */
	private function missed_post(): int {
		$gmt = gmdate( 'Y-m-d H:i:s', time() - 3600 );
		$id  = self::factory()->post->create(
			array(
				'post_status'   => 'draft',
				'post_date'     => get_date_from_gmt( $gmt ),
				'post_date_gmt' => $gmt,
			)
		);
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'future' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * Send a request to the missed routes.
	 *
	 * @param string     $method GET or POST.
	 * @param array|null $body   Body params for POST.
	 * @param bool       $nonce  Whether to send a valid nonce.
	 * @return \WP_REST_Response
	 */
	private function send( string $method, ?array $body = null, bool $nonce = true ) {
		$path    = 'POST' === $method ? '/performant-cron/v1/missed/publish' : '/performant-cron/v1/missed';
		$request = new WP_REST_Request( $method, $path );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		if ( null !== $body ) {
			$request->set_body_params( $body );
		}
		return rest_do_request( $request );
	}

	public function test_get_lists_missed_posts(): void {
		$id       = $this->missed_post();
		$response = $this->send( 'GET' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $id ), array_column( $response->get_data(), 'id' ) );
	}

	public function test_post_publishes_and_returns_the_results(): void {
		$id       = $this->missed_post();
		$response = $this->send( 'POST', array( 'ids' => array( $id ) ) );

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

	public function test_an_editor_is_forbidden_on_both_routes(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$id = $this->missed_post();

		$this->assertSame( 403, $this->send( 'GET' )->get_status() );
		$this->assertSame( 403, $this->send( 'POST', array( 'ids' => array( $id ) ) )->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_a_missing_nonce_is_rejected(): void {
		$response = $this->send( 'POST', array( 'ids' => array( $this->missed_post() ) ), false );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'perfcron_bad_nonce', $response->get_data()['code'] );
	}

	/**
	 * Request bodies that must be refused.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function bad_id_bodies(): array {
		return array(
			'missing'      => array( array() ),
			'empty list'   => array(
				array(
					'ids' => array(),
				),
			),
			'zero'         => array(
				array(
					'ids' => array( 0 ),
				),
			),
			'negative'     => array(
				array(
					'ids' => array( -3 ),
				),
			),
			'not a number' => array(
				array(
					'ids' => array( 'abc' ),
				),
			),
			'over the cap' => array(
				array(
					'ids' => range( 1, 101 ),
				),
			),
		);
	}

	/**
	 * A body that fails the ids schema gets a 400 that names the field.
	 *
	 * @dataProvider bad_id_bodies
	 *
	 * @param array<string, mixed> $body Body.
	 */
	public function test_bad_ids_are_rejected( array $body ): void {
		$response = $this->send( 'POST', $body );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_param', $response->get_data()['code'] );
		$this->assertSame( 'ids', $response->get_data()['data']['field'] );
	}

	public function test_a_hundred_ids_are_accepted(): void {
		$response = $this->send( 'POST', array( 'ids' => range( 900001, 900100 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 100, $response->get_data() );
	}
}
