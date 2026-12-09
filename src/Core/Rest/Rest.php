<?php
/**
 * REST base: every route has a capability and a nonce, validated arguments and one error shape (factory CORE.md C4).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Core\Rest;

use WP_Error;
use WP_REST_Request;

/**
 * Collects routes and registers them on rest_api_init. A route can't be added without a capability.
 */
final class Rest {

	/**
	 * Routes waiting to be registered.
	 *
	 * @var array<int, array{path: string, method: string, capability: string, handler: callable, args: array<string, array<string, mixed>>}>
	 */
	private array $routes = array();

	/**
	 * Create the REST base.
	 *
	 * @param string $rest_namespace REST namespace, such as performant-cron/v1.
	 */
	public function __construct( private string $rest_namespace ) {}

	/**
	 * Add a route.
	 *
	 * @param string                              $path       Path, starting with a slash.
	 * @param string                              $method     HTTP method.
	 * @param string                              $capability Capability the user needs (network: manage_network_options).
	 * @param callable                            $handler    Receives the WP_REST_Request; returns data or WP_Error.
	 * @param array<string, array<string, mixed>> $args       Argument name => JSON schema.
	 */
	public function route( string $path, string $method, string $capability, callable $handler, array $args = array() ): void {
		$this->routes[] = array(
			'path'       => $path,
			'method'     => $method,
			'capability' => $capability,
			'handler'    => $handler,
			'args'       => $args,
		);
	}

	/**
	 * Register the routes when WordPress builds the REST server.
	 */
	public function hook(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register every route with WordPress.
	 */
	public function register_routes(): void {
		foreach ( $this->routes as $route ) {
			register_rest_route(
				$this->rest_namespace, // @phpstan-ignore argument.type
				$route['path'], // @phpstan-ignore argument.type
				array(
					'methods'             => $route['method'],
					'permission_callback' => fn( WP_REST_Request $request ) => $this->authorize( $request, $route['capability'] ),
					'callback'            => fn( WP_REST_Request $request ) => $this->handle( $request, $route['handler'], $route['args'] ),
				)
			);
		}
	}

	/**
	 * Check the capability, then the REST nonce. Cookie auth already drops the user without a nonce;
	 * checking it here too means a route never depends on that.
	 *
	 * @param WP_REST_Request $request    Request.
	 * @param string          $capability Required capability.
	 * @return true|WP_Error
	 */
	private function authorize( WP_REST_Request $request, string $capability ): bool|WP_Error {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'perfcron_unauthorized', __( 'You need to log in.', 'performant-cron-manager' ), array( 'status' => 401 ) );
		}
		if ( ! current_user_can( $capability ) ) {
			return new WP_Error( 'perfcron_forbidden', __( 'You are not allowed to do that.', 'performant-cron-manager' ), array( 'status' => 403 ) );
		}
		// Application Passwords authenticate with credentials, not a cookie, so there is no nonce to send.
		if ( null === rest_get_authenticated_app_password() && ! wp_verify_nonce( (string) $request->get_header( 'X-WP-Nonce' ), 'wp_rest' ) ) {
			return new WP_Error( 'perfcron_bad_nonce', __( 'Your session has expired. Reload the page and try again.', 'performant-cron-manager' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Validate arguments against their schemas, then run the handler.
	 *
	 * @param WP_REST_Request                     $request Request.
	 * @param callable                            $handler Route handler.
	 * @param array<string, array<string, mixed>> $args    Argument schemas.
	 */
	private function handle( WP_REST_Request $request, callable $handler, array $args ): mixed {
		foreach ( $args as $name => $schema ) {
			$value = $request->get_param( $name );
			if ( null === $value ) {
				if ( ! empty( $schema['required'] ) ) {
					return $this->invalid_param( $name, __( 'This field is required.', 'performant-cron-manager' ) );
				}
				continue;
			}
			$valid = rest_validate_value_from_schema( $value, $schema, $name );
			if ( is_wp_error( $valid ) ) {
				return $this->invalid_param( $name, $valid->get_error_message() );
			}
			$request->set_param( $name, rest_sanitize_value_from_schema( $value, $schema, $name ) );
		}
		return call_user_func( $handler, $request );
	}

	/**
	 * The one error shape for a bad argument.
	 *
	 * @param string $name    Argument name.
	 * @param string $message Message.
	 */
	private function invalid_param( string $name, string $message ): WP_Error {
		return new WP_Error(
			'perfcron_invalid_param',
			$message,
			array(
				'status' => 400,
				'field'  => $name,
			)
		);
	}
}
