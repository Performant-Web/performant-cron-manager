<?php
/**
 * SPEC §8 F7, §9 REST: GET /missed and POST /missed/publish, manage_options + nonce, ids validated.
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
		// A real table, not the test suite's temporary one (see RunLogTest).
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
	 * A future post scheduled $late seconds ago (real time: the routes use the real clock).
	 *
	 * @param int $late Seconds late.
	 */
	private function missed_post( int $late ): int {
		global $wpdb;
		$id   = self::factory()->post->create(
			array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$date = gmdate( 'Y-m-d H:i:s', time() - $late );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->posts,
			array(
				'post_date'     => $date,
				'post_date_gmt' => $date,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * Send a request.
	 *
	 * @param string                    $method HTTP method.
	 * @param string                    $path   Path under the namespace.
	 * @param array<string, mixed>|null $body   JSON body.
	 * @param bool                      $nonce  Whether to send a valid REST nonce.
	 * @return \WP_REST_Response
	 */
	private function send( string $method, string $path, ?array $body = null, bool $nonce = true ) {
		$request = new WP_REST_Request( $method, '/performant-cron/v1' . $path );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		if ( null !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	public function test_get_missed_lists_the_missed_posts(): void {
		$id = $this->missed_post( 3600 );
		$this->missed_post( 60 );

		$response = $this->send( 'GET', '/missed' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $id ), array_column( $response->get_data(), 'id' ) );
	}

	public function test_post_publish_publishes_and_reports_per_id(): void {
		$id    = $this->missed_post( 3600 );
		$early = $this->missed_post( 60 );

		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id, $early ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'published', 'skipped' ), array_column( $response->get_data(), 'result' ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( 'missed_schedule', $this->log->recent( 1 )[0]['context'] );
	}

	/**
	 * Bad ids bodies.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function data_bad_ids(): array {
		return array(
			'missing'  => array( array() ),
			'empty'    => array( array( 'ids' => array() ) ),
			'zero'     => array( array( 'ids' => array( 0 ) ) ),
			'negative' => array( array( 'ids' => array( -3 ) ) ),
			'word'     => array( array( 'ids' => array( 'abc' ) ) ),
			'object'   => array( array( 'ids' => array( 'a' => 1 ) ) ),
			'101 ids'  => array( array( 'ids' => range( 1, 101 ) ) ),
			'repeated' => array( array( 'ids' => array( 7, 7 ) ) ),
		);
	}

	/**
	 * Bad ids are refused before anything is published.
	 *
	 * @dataProvider data_bad_ids
	 *
	 * @param array<string, mixed> $body JSON body.
	 */
	public function test_bad_ids_are_refused( array $body ): void {
		$id = $this->missed_post( 3600 );

		$response = $this->send( 'POST', '/missed/publish', $body );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_param', $response->as_error()->get_error_code() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_100_ids_are_accepted(): void {
		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => range( 1, 100 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 100, $response->get_data() );
	}

	public function test_a_user_without_manage_options_is_refused(): void {
		$id = $this->missed_post( 3600 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->send( 'GET', '/missed' )->get_status() );
		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'perfcron_forbidden', $response->as_error()->get_error_code() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_a_missing_nonce_is_refused(): void {
		$id = $this->missed_post( 3600 );

		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ), false );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'perfcron_bad_nonce', $response->as_error()->get_error_code() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}
}
