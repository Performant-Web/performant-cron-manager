<?php
/**
 * Settings over REST: read, update, schema.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Core\Rest;

use Performant\CronManager\Core\Settings\Settings;
use WP_Error;
use WP_REST_Request;

/**
 * Adds /settings (GET, POST) and /settings/schema to a Rest base. Validation lives in Settings.
 */
final class SettingsRoutes {

	/**
	 * Create the routes for these settings.
	 *
	 * @param Settings $settings The settings.
	 */
	public function __construct( private Settings $settings ) {}

	/**
	 * Add the routes.
	 *
	 * @param Rest   $rest       REST base.
	 * @param string $capability Capability needed (network: manage_network_options).
	 */
	public function add_to( Rest $rest, string $capability = 'manage_options' ): void {
		$rest->route( '/settings', 'GET', $capability, fn() => $this->settings->all() );
		$rest->route( '/settings', 'POST', $capability, fn( WP_REST_Request $request ) => $this->update( $request ) );
		$rest->route( '/settings/schema', 'GET', $capability, fn() => $this->settings->schema() );
	}

	/**
	 * Save the posted settings and return all of them.
	 *
	 * @param WP_REST_Request $request Request with a JSON object body.
	 * @return array<string, mixed>|WP_Error
	 */
	private function update( WP_REST_Request $request ): array|WP_Error {
		// A JSON body such as "5" or "[1]" decodes to a scalar or a list; only an object (or no body) is valid.
		$body = '' === $request->get_body() ? array() : $request->get_json_params();
		if ( ! is_array( $body ) || ( array() !== $body && array_keys( $body ) === range( 0, count( $body ) - 1 ) ) ) { // @phpstan-ignore function.alreadyNarrowedType
			return new WP_Error( 'perfcron_invalid_body', __( 'The request body must be a JSON object.', 'performant-cron-manager' ), array( 'status' => 400 ) );
		}
		$done = $this->settings->update( $body );
		return is_wp_error( $done ) ? $done : $this->settings->all();
	}
}
