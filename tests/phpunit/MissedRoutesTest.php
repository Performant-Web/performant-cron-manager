<?php
/**
 * SPEC §8 F7, §9 REST: GET /missed and POST /missed/publish, manage_options, a nonce and a valid `ids`.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

require_once __DIR__ . '/MissedPosts.php';

/**
 * Sends real requests to the routes the plugin registers.
 */
class MissedRoutesTest extends WP_UnitTestCase {
	use MissedPosts;

	/**
	 * Run log.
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
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * Send a request with a valid nonce.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path under the namespace.
	 * @param array|null $body   JSON body.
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

	public function test_get_lists_missed_posts(): void {
		$id = $this->make_missed_post( 900, 'post', time() );

		$response = $this->send( 'GET', '/missed' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $id ), array_column( $response->get_data(), 'id' ) );
	}

	public function test_post_publishes_and_reports_each_id(): void {
		$id = $this->make_missed_post( 900, 'post', time() );

		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'published', $response->get_data()[0]['status'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_user_without_the_capability_is_forbidden(): void {
		$id = $this->make_missed_post( 900, 'post', time() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->send( 'GET', '/missed' )->get_status() );
		$this->assertSame( 403, $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) )->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_missing_nonce_is_rejected(): void {
		$request  = new WP_REST_Request( 'POST', '/performant-cron/v1/missed/publish' );
		$response = rest_do_request( $request );
		$this->assertSame( 'perfcron_bad_nonce', $response->get_data()['code'] );
	}

	/**
	 * Bad `ids` values.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function bad_ids(): array {
		return array(
			'missing'       => array( null ),
			'empty'         => array( array() ),
			'101 items'     => array( range( 1, 101 ) ),
			'zero'          => array( array( 0 ) ),
			'negative'      => array( array( -3 ) ),
			'not a number'  => array( array( 'abc' ) ),
			'not an array'  => array( 'all' ),
			'fractional id' => array( array( 1.5 ) ),
		);
	}

	/**
	 * Each bad `ids` is refused with the one error shape, before anything is published.
	 *
	 * @dataProvider bad_ids
	 *
	 * @param mixed $ids Value sent as `ids`.
	 */
	public function test_bad_ids_are_rejected( $ids ): void {
		$response = $this->send( 'POST', '/missed/publish', null === $ids ? array() : array( 'ids' => $ids ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_param', $response->get_data()['code'] );
		$this->assertSame( array(), $this->log->recent() );
	}

	public function test_100_ids_are_accepted(): void {
		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => range( 1000001, 1000100 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 100, $response->get_data() );
	}
}
