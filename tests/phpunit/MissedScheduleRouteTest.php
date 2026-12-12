<?php
/**
 * SPEC §8 F7: GET /missed and POST /missed/publish need manage_options, a nonce and valid ids.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals.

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
		// A real table, not the test suite's temporary one (see SafeRunnerRouteTest).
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
	 * A post scheduled ten minutes ago that cron never published.
	 */
	private function missed_post(): int {
		$gmt = gmdate( 'Y-m-d H:i:s', time() - 600 );
		$id  = self::factory()->post->create(
			array(
				'post_status'   => 'draft',
				'post_date'     => get_date_from_gmt( $gmt ),
				'post_date_gmt' => $gmt,
			)
		);
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'future' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * Send a request to one of the routes.
	 *
	 * @param string                    $method HTTP method.
	 * @param string                    $path   Route path.
	 * @param array<string, mixed>|null $body   JSON body.
	 * @param bool                      $nonce  Whether to send a valid REST nonce.
	 * @return \WP_REST_Response
	 */
	private function send( string $method, string $path, ?array $body = null, bool $nonce = true ) {
		$request = new WP_REST_Request( $method, '/perfcron-test/v1' . $path );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		if ( null !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	public function test_get_lists_missed_posts(): void {
		$id = $this->missed_post();

		$response = $this->send( 'GET', '/missed' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $id ), array_column( $response->get_data(), 'id' ) );
	}

	public function test_publish_returns_a_result_per_id(): void {
		$id = $this->missed_post();

		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id, 999999 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'published', 'skipped' ), array_column( $response->get_data(), 'status' ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_user_without_manage_options_is_refused(): void {
		$id = $this->missed_post();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$list    = $this->send( 'GET', '/missed' );
		$publish = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );

		$this->assertSame( 403, $list->get_status() );
		$this->assertSame( 'perfcron_forbidden', $publish->as_error()->get_error_code() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_missing_nonce_is_refused(): void {
		$id = $this->missed_post();

		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => array( $id ) ), false );

		$this->assertSame( 'perfcron_bad_nonce', $response->as_error()->get_error_code() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	/**
	 * Bodies the schema refuses.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function bad_ids(): array {
		return array(
			'missing'   => array( array() ),
			'empty'     => array( array( 'ids' => array() ) ),
			'an object' => array( array( 'ids' => array( 'a' => 1 ) ) ),
			'zero'      => array( array( 'ids' => array( 0 ) ) ),
			'negative'  => array( array( 'ids' => array( -3 ) ) ),
			'a string'  => array( array( 'ids' => array( 'abc' ) ) ),
			'101 items' => array( array( 'ids' => range( 1, 101 ) ) ),
		);
	}

	/**
	 * Bad ids are a 400 in the one error shape, and nothing is published.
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
		$response = $this->send( 'POST', '/missed/publish', array( 'ids' => range( 1000001, 1000100 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 100, $response->get_data() );
	}
}
