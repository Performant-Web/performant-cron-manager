<?php
/**
 * Test-only: autoloaded options for tests/e2e/org/autoload.spec.ts (factory QUALITY §3 autoload.spec).
 * Run with `wp eval-file <this file> measure|add-big|remove-big`.
 *
 * - measure: prints, as JSON, every autoloaded option's name and size in bytes (the stored value, as
 *   `wp_load_alloptions()` returns what core actually autoloads), and every option of ours that is
 *   stored, autoloaded or not.
 * - add-big / remove-big: the spec's self-check, a deliberate autoloaded `perfcron_e2e_big` of 3,000 bytes.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test-only read of the raw options table.

global $wpdb;
$perfcron_e2e_action = $args[0] ?? '';

if ( 'add-big' === $perfcron_e2e_action ) {
	add_option( 'perfcron_e2e_big', str_repeat( 'x', 3000 ) );
	return;
}
if ( 'remove-big' === $perfcron_e2e_action ) {
	delete_option( 'perfcron_e2e_big' );
	return;
}

$perfcron_e2e_sizes = array();
foreach ( wp_load_alloptions( true ) as $perfcron_e2e_name => $perfcron_e2e_value ) {
	$perfcron_e2e_sizes[ $perfcron_e2e_name ] = strlen( (string) $perfcron_e2e_value );
}
ksort( $perfcron_e2e_sizes );

echo wp_json_encode(
	array(
		'autoloaded' => (object) $perfcron_e2e_sizes,
		'stored'     => $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s ORDER BY option_name', $wpdb->options, $wpdb->esc_like( 'perfcron_' ) . '%' ) ),
	)
);
