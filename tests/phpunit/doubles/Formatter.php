<?php
/**
 * Test double for WP-CLI's WP_CLI\Formatter: keeps what would be printed, and how.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI's own namespace and signature.

namespace WP_CLI;

/**
 * Takes format, fields and field out of the arguments like the real one, then records the output.
 */
class Formatter {

	/**
	 * The last formatter created.
	 *
	 * @var Formatter|null
	 */
	public static ?Formatter $last = null;

	/**
	 * Format, fields and field.
	 *
	 * @var array{format: string, fields: array<int, string>, field: string|null}
	 */
	public array $args;

	/**
	 * What display_items() got.
	 *
	 * @var array<int, mixed>|null
	 */
	public ?array $items = null;

	/**
	 * What display_item() got.
	 *
	 * @var array<string, mixed>|null
	 */
	public ?array $item = null;

	/**
	 * Create a formatter.
	 *
	 * @param array<string, mixed> $assoc_args Command arguments; format, fields and field are removed.
	 * @param array<int, string>   $fields     Default fields.
	 * @param string|false         $prefix     Field prefix (unused).
	 */
	public function __construct( &$assoc_args, $fields = null, $prefix = false ) {
		$requested  = $assoc_args['fields'] ?? $fields;
		$this->args = array(
			'format' => (string) ( $assoc_args['format'] ?? 'table' ),
			'fields' => is_string( $requested ) ? array_map( 'trim', explode( ',', $requested ) ) : (array) $requested,
			'field'  => isset( $assoc_args['field'] ) ? (string) $assoc_args['field'] : null,
		);
		unset( $assoc_args['format'], $assoc_args['fields'], $assoc_args['field'] );
		self::$last = $this;
	}

	/**
	 * Print a list.
	 *
	 * @param iterable<mixed> $items Rows.
	 * @return void
	 */
	public function display_items( $items ) {
		$this->items = is_array( $items ) ? array_values( $items ) : iterator_to_array( $items, false );
	}

	/**
	 * Print one item.
	 *
	 * @param array<string, mixed> $item Item.
	 * @return void
	 */
	public function display_item( $item ) {
		$this->item = $item;
	}
}
