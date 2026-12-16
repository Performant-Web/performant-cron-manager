<?php
/**
 * SPEC §8 F8, §9 REST: POST /alerts/test sends a test email and returns the delivery result.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\StoppedAlert;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Covers POST performant-cron/v1/alerts/test.
 */
class AlertsTestRouteTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		delete_option( StoppedAlert::STATE_OPTION );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		remove_all_filters( 'pre_wp_mail' );
		parent::tear_down();
	}

	/**
	 * Send POST /alerts/test with a valid nonce.
	 *
	 * @return \WP_REST_Response
	 */
	private function post() {
		$request = new WP_REST_Request( 'POST', '/performant-cron/v1/alerts/test' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		return rest_do_request( $request );
	}

	public function test_sent_when_wp_mail_succeeds(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$sent_to = '';
		add_filter(
			'pre_wp_mail',
			static function ( $short, array $atts ) use ( &$sent_to ) {
				$sent_to = (string) $atts['to'];
				return true;
			},
			10,
			2
		);

		$response = $this->post();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'sent'  => true,
				'to'    => get_option( 'admin_email' ),
				'error' => null,
			),
			$response->get_data()
		);
		$this->assertSame( get_option( 'admin_email' ), $sent_to );
		$last = get_option( StoppedAlert::STATE_OPTION )['last']['test'];
		$this->assertTrue( $last['sent'] );
		$this->assertGreaterThan( 0, $last['time'] );
	}

	/**
	 * #295: the test send's result is stored in one write, the same as any other send.
	 */
	public function test_the_test_send_writes_the_state_once(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter( 'pre_wp_mail', '__return_true' );
		$writes = 0;
		$count  = static function () use ( &$writes ): void {
			++$writes;
		};
		add_action( 'add_option_' . StoppedAlert::STATE_OPTION, $count );
		add_action( 'update_option_' . StoppedAlert::STATE_OPTION, $count );

		$response = $this->post();

		remove_action( 'add_option_' . StoppedAlert::STATE_OPTION, $count );
		remove_action( 'update_option_' . StoppedAlert::STATE_OPTION, $count );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $writes );
	}

	public function test_failure_is_a_200_with_the_wp_mail_failed_message(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter(
			'pre_wp_mail',
			static function () {
				do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'Could not instantiate mail function.' ) );
				return false;
			}
		);

		$response = $this->post();

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['sent'] );
		$this->assertSame( 'Could not instantiate mail function.', $response->get_data()['error'] );
		$last = get_option( StoppedAlert::STATE_OPTION )['last']['test'];
		$this->assertFalse( $last['sent'] );
		$this->assertSame( 'Could not instantiate mail function.', $last['error'] );
	}

	public function test_editor_is_forbidden_and_nothing_is_sent(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$calls = 0;
		add_filter(
			'pre_wp_mail',
			static function () use ( &$calls ) {
				++$calls;
				return true;
			}
		);

		$this->assertSame( 403, $this->post()->get_status() );
		$this->assertSame( 0, $calls );
	}
}
