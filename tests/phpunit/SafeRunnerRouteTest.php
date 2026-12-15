<?php
/**
 * SPEC §8 F3: POST /events/run needs manage_options, a valid nonce, and a confirmation for core hooks.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\SafeRunner;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Sends real requests to the route through rest_do_request().
 */
class SafeRunnerRouteTest extends WP_UnitTestCase {

	private const HOOK = 'perfcron_test_route_hook';

	/**
	 * Arguments the test callback received, one entry per run.
	 *
	 * @var array<int, array<int|string, mixed>>
	 */
	private array $calls = array();

	/**
	 * Run log.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Runner under test.
	 *
	 * @var SafeRunner
	 */
	private SafeRunner $runner;

	public function set_up() {
		global $wpdb, $wp_rest_server;
		parent::set_up();
		$this->calls = array();
		$this->log   = new RunLog( $wpdb );
		// A real table, not the test suite's temporary one: SHOW TABLES (RunLog::table_exists())
		// lists temporary tables only on MariaDB 11.2+, so MySQL and older MariaDB missed it.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->runner = new SafeRunner( $this->log, new OwnerResolver() );

		// Our own route registry, so the test doesn't depend on Plugin::boot() having run.
		$wp_rest_server = new WP_REST_Server();
		$rest           = new Rest( 'perfcron-test/v1' );
		$this->runner->add_to( $rest );
		$rest->hook();
		do_action( 'rest_api_init' );

		add_action(
			self::HOOK,
			function ( ...$args ) {
				$this->calls[] = $args;
			},
			10,
			3
		);
		// The loopback is served by the runner's own handler; any other HTTP request is refused.
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( false === strpos( $url, 'admin-ajax.php' ) ) {
					return new \WP_Error( 'http_request_failed', 'No network in tests.' );
				}
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode( $this->runner->serve( (string) $args['body']['token'] ) ),
					'headers'  => array(),
				);
			},
			10,
			3
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		remove_all_actions( self::HOOK );
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
		// After the rollback: DROP TABLE commits, which would keep the test's writes.
		$this->log->drop_table();
	}

	/**
	 * Send POST /events/run.
	 *
	 * @param array<string, mixed> $body  JSON body.
	 * @param bool                 $nonce Whether to send a valid REST nonce.
	 * @return \WP_REST_Response
	 */
	private function run_route( array $body, bool $nonce = true ) {
		$request = new WP_REST_Request( 'POST', '/perfcron-test/v1/events/run' );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	public function test_core_hook_without_confirmation_is_409_and_runs_nothing(): void {
		$before = did_action( 'wp_version_check' );

		$response = $this->run_route( array( 'hook' => 'wp_version_check' ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfcron_confirm_required', $response->as_error()->get_error_code() );
		$this->assertSame( $before, did_action( 'wp_version_check' ) );
		$this->assertSame( array(), $this->log->recent( 5 ) );
	}

	public function test_core_hook_with_confirmation_runs(): void {
		// wp_scheduled_delete is core's (default-filters.php) and harmless to run in a test.
		$before = did_action( 'wp_scheduled_delete' );

		$response = $this->run_route(
			array(
				'hook'      => 'wp_scheduled_delete',
				'confirmed' => true,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'ok', $response->get_data()['status'] );
		$this->assertSame( $before + 1, did_action( 'wp_scheduled_delete' ) );
		$this->assertSame( 'wp_scheduled_delete', $this->log->recent( 1 )[0]['hook'] );
	}

	public function test_core_hook_with_a_plugin_callback_still_needs_confirming(): void {
		// #226: a hook with a core callback is core's whoever else hooks it, so Run now asks first.
		add_action( 'wp_scheduled_delete', array( $this, 'record_call' ) );

		$response = $this->run_route( array( 'hook' => 'wp_scheduled_delete' ) );

		remove_action( 'wp_scheduled_delete', array( $this, 'record_call' ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfcron_confirm_required', $response->get_data()['code'] );
		$this->assertCount( 0, $this->calls );
	}

	/**
	 * A callback that lives in this (plugin) file.
	 *
	 * @param mixed ...$args Arguments.
	 */
	public function record_call( ...$args ): void {
		$this->calls[] = $args;
	}

	public function test_custom_hook_runs_with_args_in_order_and_answers_for_the_screen(): void {
		$response = $this->run_route(
			array(
				'hook' => self::HOOK,
				'args' => array( 'a', 2, true ),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'ok', $data['status'] );
		$this->assertSame( 'run_now_loopback', $data['context'] );
		$this->assertNotSame( '', $data['message'] );
		$this->assertSame( array( array( 'a', 2, true ) ), $this->calls );
	}

	public function test_sparse_list_args_are_passed_in_order(): void {
		$request = new WP_REST_Request( 'POST', '/perfcron-test/v1/events/run' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'hook' => self::HOOK,
				'args' => array(
					0 => 'a',
					5 => 'b',
				),
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( array( 'a', 'b' ) ), $this->calls );
	}

	public function test_string_keyed_args_are_refused_and_run_nothing(): void {
		// PHP 8 would pass string keys as named parameters; the route takes a list only.
		$response = $this->run_route(
			array(
				'hook' => self::HOOK,
				'args' => array( 'post_id' => 5 ),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_param', $response->as_error()->get_error_code() );
		$this->assertSame( array(), $this->calls );
	}

	public function test_user_without_manage_options_is_refused_and_runs_nothing(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$response = $this->run_route( array( 'hook' => self::HOOK ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'perfcron_forbidden', $response->as_error()->get_error_code() );
		$this->assertSame( array(), $this->calls );
	}

	public function test_missing_nonce_is_refused_and_runs_nothing(): void {
		$response = $this->run_route( array( 'hook' => self::HOOK ), false );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'perfcron_bad_nonce', $response->as_error()->get_error_code() );
		$this->assertSame( array(), $this->calls );
	}
}
