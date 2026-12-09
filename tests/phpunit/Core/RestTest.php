<?php
/**
 * C4 REST base (factory CORE.md): capability + nonce on every route, schema validation, one error shape.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests\Core;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\Rest\SettingsRoutes;
use Performant\CronManager\Core\Settings\Field;
use Performant\CronManager\Core\Settings\Settings;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers Core\Rest\Rest and Core\Rest\SettingsRoutes.
 */
class RestTest extends WP_UnitTestCase {

	private const NS     = 'performant-cron-test/v1';
	private const OPTION = 'perfcron_test_rest_settings';

	/**
	 * Settings behind the settings routes.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Times the test handler ran.
	 *
	 * @var int
	 */
	private int $calls = 0;

	public function set_up() {
		parent::set_up();
		delete_option( self::OPTION );
		$this->calls    = 0;
		$this->settings = new Settings(
			self::OPTION,
			Field::boolean( 'alerts', true, 'Alerts' ),
			Field::integer( 'after_hours', 2, 1, 24, 'Hours' )
		);

		$rest = new Rest( self::NS );
		$rest->route(
			'/ping',
			'POST',
			'manage_options',
			function ( WP_REST_Request $request ) {
				++$this->calls;
				return array( 'count' => $request->get_param( 'count' ) );
			},
			array(
				'count' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 5,
				),
			)
		);
		$rest->route(
			'/needs',
			'POST',
			'manage_options',
			function ( WP_REST_Request $request ) {
				++$this->calls;
				return array( 'name' => $request->get_param( 'name' ) );
			},
			array(
				'name' => array(
					'type'     => 'string',
					'required' => true,
				),
			)
		);
		$rest->route( '/fail', 'GET', 'manage_options', fn() => new WP_Error( 'perfcron_custom', 'Nope', array( 'status' => 409 ) ) );
		( new SettingsRoutes( $this->settings ) )->add_to( $rest );
		$rest->hook();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global.
		rest_get_server();
	}

	/**
	 * Pretend core just authenticated the current user with an Application Password.
	 */
	private function authenticate_with_application_password(): void {
		do_action( 'application_password_did_authenticate', wp_get_current_user(), array( 'uuid' => wp_generate_uuid4() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
	}

	public function tear_down() {
		// Core keeps the authenticated Application Password in a global; don't leak it into other tests.
		$GLOBALS['wp_rest_application_password_uuid']   = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global.
		$GLOBALS['wp_rest_application_password_status'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global.
		$GLOBALS['wp_rest_server']                      = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global.
		parent::tear_down();
	}

	/**
	 * Dispatch a request, optionally as a role and with the REST nonce.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path under the namespace.
	 * @param array<string, mixed> $body   JSON body.
	 * @param string|null          $role   Role to act as, or null for logged out.
	 * @param bool                 $nonce  Whether to send X-WP-Nonce.
	 */
	private function call( string $method, string $path, array $body = array(), ?string $role = 'administrator', bool $nonce = true ) {
		wp_set_current_user( $role ? self::factory()->user->create( array( 'role' => $role ) ) : 0 );
		$request = new WP_REST_Request( $method, '/' . self::NS . $path );
		if ( $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		if ( $nonce && $role ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		return rest_do_request( $request );
	}

	/**
	 * Dispatch a POST with a raw body as an administrator with the nonce.
	 *
	 * @param string $path Path under the namespace.
	 * @param string $raw  Raw request body.
	 */
	private function call_raw( string $path, string $raw ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'POST', '/' . self::NS . $path );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body( $raw );
		return rest_do_request( $request );
	}

	public function test_application_password_request_needs_no_nonce() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->authenticate_with_application_password();
		$request = new WP_REST_Request( 'POST', '/' . self::NS . '/ping' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'count' => 2 ) ) );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $this->calls );
	}

	public function test_application_password_still_needs_the_capability() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->authenticate_with_application_password();

		$response = rest_do_request( new WP_REST_Request( 'POST', '/' . self::NS . '/ping' ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 0, $this->calls );
	}

	public function test_missing_required_argument_is_rejected() {
		$response = $this->call( 'POST', '/needs', array() );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_param', $response->get_data()['code'] );
		$this->assertSame( 'name', $response->get_data()['data']['field'] );
		$this->assertSame( 0, $this->calls );
	}

	public function test_present_required_argument_is_accepted() {
		$this->assertSame( 200, $this->call( 'POST', '/needs', array( 'name' => 'x' ) )->get_status() );
	}

	/**
	 * A body that isn't a JSON object is refused before it reaches Settings.
	 *
	 * @dataProvider non_object_bodies
	 *
	 * @param string $raw Raw body.
	 */
	public function test_non_object_json_body_is_rejected( string $raw ) {
		$response = $this->call_raw( '/settings', $raw );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_body', $response->get_data()['code'] );
		$this->assertFalse( get_option( self::OPTION ) );
	}

	/**
	 * Bodies that are not objects.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function non_object_bodies(): array {
		return array(
			'number' => array( '5' ),
			'string' => array( '"x"' ),
			'list'   => array( '[1,2]' ),
			'null'   => array( 'null' ),
		);
	}

	public function test_empty_body_is_an_empty_object() {
		$this->assertSame( 200, $this->call_raw( '/settings', '' )->get_status() );
	}

	public function test_logged_out_is_rejected() {
		$this->assertSame( 401, $this->call( 'POST', '/ping', array(), null )->get_status() );
		$this->assertSame( 0, $this->calls );
	}

	public function test_user_without_the_capability_is_rejected() {
		$response = $this->call( 'POST', '/ping', array(), 'subscriber' );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 0, $this->calls );
	}

	public function test_missing_nonce_is_rejected_even_for_an_admin() {
		$response = $this->call( 'POST', '/ping', array(), 'administrator', false );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'perfcron_bad_nonce', $response->get_data()['code'] );
		$this->assertSame( 0, $this->calls );
	}

	public function test_admin_with_nonce_reaches_the_handler() {
		$response = $this->call( 'POST', '/ping', array( 'count' => 3 ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'count' => 3 ), $response->get_data() );
	}

	public function test_invalid_argument_returns_the_plugin_error_shape_and_skips_the_handler() {
		$response = $this->call( 'POST', '/ping', array( 'count' => 9 ) );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_param', $data['code'] );
		$this->assertSame( 'count', $data['data']['field'] );
		$this->assertSame( 0, $this->calls );
	}

	public function test_wrong_type_argument_is_rejected() {
		$this->assertSame( 400, $this->call( 'POST', '/ping', array( 'count' => 'many' ) )->get_status() );
	}

	public function test_handler_errors_pass_through() {
		$response = $this->call( 'GET', '/fail' );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfcron_custom', $response->get_data()['code'] );
	}

	public function test_unregistered_route_is_404() {
		$this->assertSame( 404, $this->call( 'GET', '/nothing' )->get_status() );
	}

	public function test_get_settings_returns_values_with_defaults() {
		$response = $this->call( 'GET', '/settings' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'alerts'      => true,
				'after_hours' => 2,
			),
			$response->get_data()
		);
	}

	public function test_post_settings_saves_and_returns_all_values() {
		$response = $this->call( 'POST', '/settings', array( 'after_hours' => 6 ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 6, $response->get_data()['after_hours'] );
		$this->assertSame( 6, $this->settings->get( 'after_hours' ) );
	}

	/**
	 * Invalid settings are rejected with one error shape and nothing is saved.
	 *
	 * @dataProvider invalid_settings
	 *
	 * @param array<string, mixed> $body  Body.
	 * @param string               $field Field named in the error.
	 */
	public function test_invalid_settings_return_perfcron_invalid_setting_and_save_nothing( array $body, string $field ) {
		$response = $this->call( 'POST', '/settings', $body );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_setting', $data['code'] );
		$this->assertSame( $field, $data['data']['field'] );
		$this->assertFalse( get_option( self::OPTION ) );
	}

	/**
	 * Bodies that must be refused.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function invalid_settings(): array {
		return array(
			'out of range' => array( array( 'after_hours' => 25 ), 'after_hours' ),
			'unknown key'  => array( array( 'surprise' => 1 ), 'surprise' ),
			'wrong type'   => array( array( 'alerts' => 'maybe' ), 'alerts' ),
			'valid + bad'  => array(
				array(
					'alerts'      => false,
					'after_hours' => 0,
				),
				'after_hours',
			),
		);
	}

	public function test_settings_require_the_capability_and_nonce() {
		$this->assertSame( 403, $this->call( 'GET', '/settings', array(), 'editor' )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', '/settings', array( 'alerts' => false ), 'administrator', false )->get_status() );
		$this->assertTrue( $this->settings->get( 'alerts' ) );
	}

	public function test_schema_route_matches_settings_schema() {
		$response = $this->call( 'GET', '/settings/schema' );

		$this->assertSame( $this->settings->schema(), $response->get_data() );
	}
}
