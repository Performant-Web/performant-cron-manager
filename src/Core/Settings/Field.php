<?php
/**
 * One typed setting: its key, default and JSON schema.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Core\Settings;

/**
 * A setting definition. Validation and sanitising use WordPress's REST schema functions, so settings
 * and REST routes share one set of rules and one error shape.
 */
final class Field {

	/**
	 * Label, or a callable returning it (so translations load after init, not when the field is declared).
	 *
	 * @var string|callable(): string
	 */
	private $label;

	/**
	 * Create a field. Use the named constructors.
	 *
	 * @param string                    $key           Key in the settings array.
	 * @param mixed                     $default_value Default value.
	 * @param array<string, mixed>      $schema        JSON schema (without default and description).
	 * @param string|callable(): string $label         Label shown in the UI and the schema description.
	 * @param bool                      $allow_empty   Whether '' is accepted regardless of format.
	 */
	private function __construct(
		private string $key,
		private mixed $default_value,
		private array $schema,
		string|callable $label,
		private bool $allow_empty = false
	) {
		$this->label = $label;
	}

	/**
	 * A true/false setting.
	 *
	 * @param string                    $key           Key.
	 * @param bool                      $default_value Default.
	 * @param string|callable(): string $label         Label.
	 */
	public static function boolean( string $key, bool $default_value, string|callable $label ): self {
		return new self( $key, $default_value, array( 'type' => 'boolean' ), $label );
	}

	/**
	 * A whole number within a range.
	 *
	 * @param string                    $key           Key.
	 * @param int                       $default_value Default.
	 * @param int                       $min           Minimum (inclusive).
	 * @param int                       $max           Maximum (inclusive).
	 * @param string|callable(): string $label         Label.
	 */
	public static function integer( string $key, int $default_value, int $min, int $max, string|callable $label ): self {
		return new self(
			$key,
			$default_value,
			array(
				'type'    => 'integer',
				'minimum' => $min,
				'maximum' => $max,
			),
			$label
		);
	}

	/**
	 * One of a fixed list of strings.
	 *
	 * @param string                    $key           Key.
	 * @param string                    $default_value Default.
	 * @param string[]                  $choices       Allowed values.
	 * @param string|callable(): string $label         Label.
	 */
	public static function enum( string $key, string $default_value, array $choices, string|callable $label ): self {
		return new self(
			$key,
			$default_value,
			array(
				'type' => 'string',
				'enum' => array_values( $choices ),
			),
			$label
		);
	}

	/**
	 * An email address, or empty.
	 *
	 * @param string                    $key           Key.
	 * @param string                    $default_value Default.
	 * @param string|callable(): string $label         Label.
	 */
	public static function email( string $key, string $default_value, string|callable $label ): self {
		return new self(
			$key,
			$default_value,
			array(
				'type'   => 'string',
				'format' => 'email',
			),
			$label,
			true
		);
	}

	/**
	 * The setting's key.
	 */
	public function key(): string {
		return $this->key;
	}

	/**
	 * The default value.
	 */
	public function default_value(): mixed {
		return $this->default_value;
	}

	/**
	 * The label (translated, when declared with a callable).
	 */
	public function label(): string {
		return is_callable( $this->label ) ? (string) call_user_func( $this->label ) : $this->label;
	}

	/**
	 * Full JSON schema, with default and description.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		return $this->schema + array(
			'default'     => $this->default_value,
			'description' => $this->label(),
		);
	}

	/**
	 * Validate and sanitise a value.
	 *
	 * @param mixed $value Raw value.
	 * @return mixed|\WP_Error The sanitised value, or the validation error.
	 */
	public function sanitize( mixed $value ): mixed {
		if ( $this->allow_empty && '' === $value ) {
			return '';
		}
		$valid = rest_validate_value_from_schema( $value, $this->schema, $this->key );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		return rest_sanitize_value_from_schema( $value, $this->schema, $this->key );
	}
}
