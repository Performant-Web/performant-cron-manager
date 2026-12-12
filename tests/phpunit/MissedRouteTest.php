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
 * Sends real requests to the plugin's routes through rest_do_request().
 */
class MissedRouteTest extends WP_UnitTestCase {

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
		// A real table, not the test suite's temporary one (see SafeRunnerRouteTest).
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
		// After the rollback: DROP TABLE commits, which would keep the test's writes.
		$this->log->drop_table();
	}

	/**
	 * A post that should have been published an hour ago.
	 */
	private function missed_post(): int {
		$id  = self::factory()->post->create();
		$gmt = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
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
	 * Send a request to the plugin's namespace.
	 *
	 * @param string                    $method HTTP method.
	 * @param string                    $path   Route path.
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

	public function test_get_missed_lists_missed_posts(): void {
		$id = $this->missed_post();

		$response = $this->send( 'GET', '/missed' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $id ), array_column( $response->get_data(), 'id' ) );
	}

	public function test_publish_publishes_and_reports_each_id(): void {
		$id = $this->missed_post();

		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'published', $response->get_data()[0]['result'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( 'missed_schedule', $this->log->recent( 1 )[0]['context'] );
	}

	public function test_editor_is_forbidden_on_both_routes(): void {
		$id = $this->missed_post();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->send( 'GET', '/missed' )->get_status() );
		$this->assertSame( 403, $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) )->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_missing_nonce_is_rejected(): void {
		$request = new WP_REST_Request( 'GET', '/performant-cron/v1/missed' );

		$response = rest_do_request( $request );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'perfcron_bad_nonce', $response->get_data()['code'] );
	}

	/**
	 * Bodies whose `ids` the schema must refuse.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function bad_ids(): array {
		return array(
			'missing'      => array( array() ),
			'empty'        => array( array( 'ids' => array() ) ),
			'zero'         => array( array( 'ids' => array( 0 ) ) ),
			'negative'     => array( array( 'ids' => array( -3 ) ) ),
			'not a number' => array( array( 'ids' => array( 'abc' ) ) ),
			'a float'      => array( array( 'ids' => array( 1.5 ) ) ),
			'an object'    => array( array( 'ids' => array( 'a' => array( 1 ) ) ) ),
			'101 items'    => array( array( 'ids' => range( 1, 101 ) ) ),
		);
	}

	/**
	 * A bad `ids` is a 400 in the one error shape, and nothing is published.
	 *
	 * @dataProvider bad_ids
	 *
	 * @param array<string, mixed> $body JSON body.
	 */
	public function test_bad_ids_are_rejected( array $body ): void {
		$id = $this->missed_post();

		$response = $this->send( 'POST', '/missed/publish', $body );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_param', $response->get_data()['code'] );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_100_ids_are_accepted(): void {
		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => range( 1000001, 1000100 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 100, $response->get_data() );
	}
}
