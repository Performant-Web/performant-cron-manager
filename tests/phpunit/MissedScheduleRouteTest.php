<?php
/**
 * SPEC §8 F7, §9 REST: GET /missed and POST /missed/publish need manage_options and a nonce, and validate `ids`.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\MissedSchedule;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Sends real requests to the routes through rest_do_request().
 */
class MissedScheduleRouteTest extends WP_UnitTestCase {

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

		// Our own route registry, so the test doesn't depend on Plugin::boot() having run.
		$wp_rest_server = new WP_REST_Server();
		$rest           = new Rest( 'perfcron-test/v1' );
		( new MissedSchedule( $this->log ) )->add_to( $rest );
		$rest->hook();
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
	 * A `future` post 10 minutes past its time (status set directly, see MissedScheduleTest::missed_post()).
	 */
	private function missed_post(): int {
		global $wpdb;
		$gmt = gmdate( 'Y-m-d H:i:s', time() - 600 );
		$id  = self::factory()->post->create(
			array(
				'post_status'   => 'draft',
				'post_date'     => get_date_from_gmt( $gmt ),
				'post_date_gmt' => $gmt,
			)
		);
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'future' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * Send a request with a valid nonce.
	 *
	 * @param string                    $method Method.
	 * @param string                    $path   Path after the namespace.
	 * @param array<string, mixed>|null $body   JSON body.
	 * @return \WP_REST_Response
	 */
	private function send( string $method, string $path, ?array $body = null ) {
		$request = new WP_REST_Request( $method, '/perfcron-test/v1' . $path );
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

	public function test_post_publish_publishes_and_returns_a_result_per_id(): void {
		$id = $this->missed_post();

		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'published', $response->get_data()[0]['status'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_user_without_manage_options_is_refused_on_both_routes(): void {
		$id = $this->missed_post();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$list    = $this->send( 'GET', '/missed' );
		$publish = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );

		$this->assertSame( 403, $list->get_status() );
		$this->assertSame( 'perfcron_forbidden', $publish->as_error()->get_error_code() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	/**
	 * Bad `ids` values.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function bad_ids(): array {
		return array(
			'missing'  => array( null ),
			'empty'    => array( array() ),
			'zero'     => array( array( 0 ) ),
			'negative' => array( array( -3 ) ),
			'string'   => array( array( 'abc' ) ),
			'not list' => array( 'abc' ),
			'101 ids'  => array( range( 1, 101 ) ),
		);
	}

	/**
	 * Bad ids are refused before anything is published.
	 *
	 * @dataProvider bad_ids
	 *
	 * @param mixed $ids The `ids` value sent.
	 */
	public function test_bad_ids_are_refused( $ids ): void {
		$id = $this->missed_post();

		$response = $this->send( 'POST', '/missed/publish', null === $ids ? array() : array( 'ids' => $ids ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_param', $response->as_error()->get_error_code() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_100_ids_are_accepted(): void {
		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => range( 1000001, 1000100 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 100, $response->get_data() );
	}
}
