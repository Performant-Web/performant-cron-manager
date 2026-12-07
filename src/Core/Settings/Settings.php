<?php
/**
 * Typed settings stored in one option, autoload off (factory CORE.md C2).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Core\Settings;

use InvalidArgumentException;
use WP_Error;

/**
 * A plugin's settings: declared fields, defaults until saved, all-or-nothing validated updates.
 */
final class Settings {

	/**
	 * Fields by key, in declaration order.
	 *
	 * @var array<string, Field>
	 */
	private array $fields = array();

	/**
	 * Declare the settings.
	 *
	 * @param string $option    Option name (prefixed).
	 * @param Field  ...$fields The fields.
	 * @throws InvalidArgumentException When two fields share a key.
	 */
	public function __construct( private string $option, Field ...$fields ) {
		foreach ( $fields as $field ) {
			if ( isset( $this->fields[ $field->key() ] ) ) {
				throw new InvalidArgumentException( esc_html( "Duplicate setting key: {$field->key()}" ) );
			}
			$this->fields[ $field->key() ] = $field;
		}
	}

	/**
	 * One setting's value.
	 *
	 * @param string $key Setting key.
	 * @throws InvalidArgumentException For an undeclared key.
	 */
	public function get( string $key ): mixed {
		if ( ! isset( $this->fields[ $key ] ) ) {
			throw new InvalidArgumentException( esc_html( "Unknown setting: {$key}" ) );
		}
		return $this->all()[ $key ];
	}

	/**
	 * Every setting: stored values that are still valid, defaults for the rest. Undeclared keys are dropped.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$stored = get_option( $this->option, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$values = array();
		foreach ( $this->fields as $key => $field ) {
			$value          = array_key_exists( $key, $stored ) ? $field->sanitize( $stored[ $key ] ) : $field->default_value();
			$values[ $key ] = is_wp_error( $value ) ? $field->default_value() : $value;
		}
		return $values;
	}

	/**
	 * Validate and save some settings. Nothing is saved if any value is invalid.
	 *
	 * @param array<string, mixed> $changes Key => new value.
	 * @return bool|WP_Error True when saved; a 400 error naming the field otherwise.
	 */
	public function update( array $changes ): bool|WP_Error {
		$clean = array();
		foreach ( $changes as $key => $value ) {
			$key = (string) $key;
			if ( ! isset( $this->fields[ $key ] ) ) {
				/* translators: %s: setting key. */
				return $this->invalid( $key, sprintf( __( 'Unknown setting: %s', 'performant-cron-manager' ), $key ) );
			}
			$value = $this->fields[ $key ]->sanitize( $value );
			if ( is_wp_error( $value ) ) {
				return $this->invalid( $key, $value->get_error_message() );
			}
			$clean[ $key ] = $value;
		}
		update_option( $this->option, array_merge( $this->all(), $clean ), false );
		return true;
	}

	/**
	 * Remove the stored settings (uninstall).
	 */
	public function delete(): void {
		delete_option( $this->option );
	}

	/**
	 * JSON schema of the whole settings object, for REST routes.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		$properties = array();
		foreach ( $this->fields as $key => $field ) {
			$properties[ $key ] = $field->schema();
		}
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'additionalProperties' => false,
		);
	}

	/**
	 * The error every invalid change returns.
	 *
	 * @param string $field   Field key.
	 * @param string $message Message.
	 */
	private function invalid( string $field, string $message ): WP_Error {
		return new WP_Error(
			'perfcron_invalid_setting',
			$message,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}
}
