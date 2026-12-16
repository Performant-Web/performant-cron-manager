<?php
/**
 * SPEC §8 F4, §9 REST: POST /diagnose, manage_options and a nonce.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Covers POST performant-cron/v1/diagnose.
 */
class DiagnoseRouteTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		add_filter(
			'pre_http_request',
			static fn() => array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
			)
		);
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	/**
	 * Send POST /diagnose.
	 *
	 * @param bool $nonce Whether to send a valid nonce.
	 * @return \WP_REST_Response
	 */
	private function post( bool $nonce = true ) {
		$request = new WP_REST_Request( 'POST', '/performant-cron/v1/diagnose' );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		return rest_do_request( $request );
	}

	public function test_admin_gets_every_check_and_an_overall_status(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'perfcron_last_tick', time() - 60 );

		$response = $this->post();

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertContains( $data['status'], array( 'pass', 'warn', 'fail', 'error' ) );
		$this->assertSame( array( 'disable_wp_cron', 'alternate_wp_cron', 'lock_timeout', 'event_count', 'stuck_lock', 'last_tick', 'traffic', 'spawn' ), array_column( $data['checks'], 'id' ) );
		foreach ( $data['checks'] as $check ) {
			$this->assertSame( array( 'id', 'label', 'status', 'cause', 'fix', 'command', 'details', 'learn_more' ), array_keys( $check ) );
			$this->assertTrue( null === $check['learn_more'] || is_string( $check['learn_more'] ) );
		}
	}

	public function test_a_failing_spawn_check_links_the_wp_cron_not_running_guide(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		remove_all_filters( 'pre_http_request' );
		add_filter( 'pre_http_request', static fn() => new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' ) );

		$checks = array_column( $this->post()->get_data()['checks'], null, 'id' );

		$this->assertSame( 'fail', $checks['spawn']['status'] );
		$this->assertSame( 'https://performantweb.com/guides/wp-cron-not-running', $checks['spawn']['learn_more'] );
	}

	public function test_editor_is_forbidden(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->post()->get_status() );
	}

	public function test_missing_nonce_is_rejected(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = $this->post( false );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'perfcron_bad_nonce', $response->get_data()['code'] );
	}
}
