<?php
/**
 * SPEC §8 F5, §9 REST: GET /as/summary, manage_options and a nonce.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Covers GET performant-cron/v1/as/summary.
 */
class AsSummaryRouteTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Send GET /as/summary.
	 *
	 * @param bool $nonce Whether to send a valid nonce.
	 * @return \WP_REST_Response
	 */
	private function get( bool $nonce = true ) {
		$request = new WP_REST_Request( 'GET', '/performant-cron/v1/as/summary' );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		return rest_do_request( $request );
	}

	public function test_admin_gets_counts_and_past_due(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		as_schedule_single_action( time() - HOUR_IN_SECONDS, 'perfcron_test_as_route', array(), 'perfcron-test' );

		$response = $this->get();

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( array( 'available', 'counts', 'past_due', 'past_due_after' ), array_keys( $data ) );
		$this->assertTrue( $data['available'] );
		$this->assertSame( array( 'pending', 'in-progress', 'complete', 'failed', 'canceled' ), array_keys( $data['counts'] ) );
		$this->assertGreaterThanOrEqual( 1, $data['counts']['pending'] );
		$this->assertGreaterThanOrEqual( 1, $data['past_due'] );
	}

	public function test_editor_is_forbidden(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get()->get_status() );
	}

	public function test_missing_nonce_is_rejected(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = $this->get( false );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'perfcron_bad_nonce', $response->get_data()['code'] );
	}
}
