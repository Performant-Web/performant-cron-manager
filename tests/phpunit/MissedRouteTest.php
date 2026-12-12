<?php
/**
 * SPEC §8 F7, §9 REST: GET /missed and POST /missed/publish, manage_options, a nonce and a validated `ids`.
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
 * Covers the two missed-schedule routes on the real clock.
 */
class MissedRouteTest extends WP_UnitTestCase {

	/**
	 * Run log the route writes to.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	public function set_up() {
		global $wpdb, $wp_rest_server;
		parent::set_up();
		$this->log = new RunLog( $wpdb );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * Send a request to one of the routes.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path under the namespace.
	 * @param array<string, mixed> $body   JSON body.
	 * @param bool                 $nonce  Whether to send a valid nonce.
	 * @return \WP_REST_Response
	 */
	private function send( string $method, string $path, array $body = array(), bool $nonce = true ) {
		$request = new WP_REST_Request( $method, '/performant-cron/v1' . $path );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		if ( $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	/**
	 * A `future` post an hour late on the real clock.
	 */
	private function late_post(): int {
		global $wpdb;
		$id   = self::factory()->post->create(
			array(
				'post_status'   => 'future',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$when = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- backdate without wp_update_post(), which would publish it.
			$wpdb->posts,
			array(
				'post_date'     => get_date_from_gmt( $when ),
				'post_date_gmt' => $when,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}

	private function as_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function test_admin_lists_then_publishes_missed_posts(): void {
		$id = $this->late_post();
		$this->as_admin();

		$listed = $this->send( 'GET', '/missed' );
		$this->assertSame( 200, $listed->get_status() );
		$this->assertSame( array( $id ), array_column( $listed->get_data(), 'id' ) );

		$published = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );
		$this->assertSame( 200, $published->get_status() );
		$this->assertSame( 'published', $published->get_data()[0]['result'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_editor_is_forbidden_on_both_routes(): void {
		$id = $this->late_post();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->send( 'GET', '/missed' )->get_status() );
		$this->assertSame( 403, $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) )->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_missing_nonce_is_rejected(): void {
		$this->as_admin();
		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( 1 ) ), false );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'perfcron_bad_nonce', $response->get_data()['code'] );
	}

	/**
	 * Bad `ids` values.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function bad_ids(): array {
		return array(
			'missing'      => array( array() ),
			'empty'        => array( array( 'ids' => array() ) ),
			'zero'         => array( array( 'ids' => array( 0 ) ) ),
			'negative'     => array( array( 'ids' => array( -3 ) ) ),
			'not a number' => array( array( 'ids' => array( 'abc' ) ) ),
			'101 ids'      => array( array( 'ids' => range( 1, 101 ) ) ),
			'not an array' => array( array( 'ids' => array( 'nested' => array( 1 ) ) ) ),
			'fraction'     => array( array( 'ids' => array( 1.5 ) ) ),
		);
	}

	/**
	 * Each bad `ids` is a 400 in the one error shape, and nothing is published.
	 *
	 * @dataProvider bad_ids
	 *
	 * @param array<string, mixed> $body Request body.
	 */
	public function test_bad_ids_are_rejected( array $body ): void {
		$this->as_admin();
		$response = $this->send( 'POST', '/missed/publish', $body );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_param', $response->get_data()['code'] );
		$this->assertSame( array(), $this->log->recent( 5 ) );
	}

	public function test_100_ids_are_accepted(): void {
		$this->as_admin();
		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => range( 1000001, 1000100 ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 100, $response->get_data() );
		$this->assertSame( array( 'not_found' ), array_values( array_unique( array_column( $response->get_data(), 'reason' ) ) ) );
	}
}
