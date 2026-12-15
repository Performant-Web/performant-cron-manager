<?php
/**
 * Test-only: set up tests/e2e/delete-event.spec.ts on the tests site.
 * Run with `wp eval-file <this file> add|remove|list|drop`. A must-use plugin handles every hook, so
 * each event is owned and has Delete. Each argument shape of SPEC §12 P12 (none, a scalar, a nested
 * array, keyed args) has a target, an hour ahead, and a sibling on the same hook with other args, two
 * hours ahead. `list` prints what is left as JSON (hook, args, schedule); `drop` unschedules the
 * scalar target behind the screen's back.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file copy on the tests site.

$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_mu     = WPMU_PLUGIN_DIR . '/perfcron-e2e-delete.php';
$perfcron_e2e_shapes = array(
	'perfcron_e2e_delete_none'   => array( array(), array( 'sibling' ) ),
	'perfcron_e2e_delete_scalar' => array( array( 'target' ), array( 'sibling' ) ),
	'perfcron_e2e_delete_nested' => array( array( array( 'target', array( 'ids' => array( 1, 2 ) ) ) ), array( array( 'sibling', array( 'ids' => array( 1, 2 ) ) ) ) ),
	'perfcron_e2e_delete_keyed'  => array(
		array(
			'site'  => 'target',
			'batch' => 7,
		),
		array(
			'site'  => 'sibling',
			'batch' => 7,
		),
	),
);

if ( 'list' === $perfcron_e2e_action ) {
	$perfcron_e2e_found = array();
	foreach ( _get_cron_array() as $perfcron_e2e_hooks_at ) {
		foreach ( $perfcron_e2e_hooks_at as $perfcron_e2e_hook => $perfcron_e2e_events ) {
			if ( ! str_starts_with( $perfcron_e2e_hook, 'perfcron_e2e_delete_' ) ) {
				continue;
			}
			foreach ( $perfcron_e2e_events as $perfcron_e2e_event ) {
				$perfcron_e2e_found[] = array(
					'hook'     => $perfcron_e2e_hook,
					'args'     => $perfcron_e2e_event['args'],
					'schedule' => $perfcron_e2e_event['schedule'],
				);
			}
		}
	}
	echo wp_json_encode( $perfcron_e2e_found );
	return;
}
if ( 'drop' === $perfcron_e2e_action ) {
	wp_unschedule_hook( 'perfcron_e2e_delete_scalar' );
	return;
}

foreach ( array_keys( $perfcron_e2e_shapes ) as $perfcron_e2e_hook ) {
	wp_unschedule_hook( $perfcron_e2e_hook );
}
wp_unschedule_hook( 'perfcron_e2e_delete_daily' );
if ( 'remove' === $perfcron_e2e_action ) {
	wp_delete_file( $perfcron_e2e_mu );
	return;
}
if ( 'add' === $perfcron_e2e_action ) {
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	copy( __DIR__ . '/delete-loader.php', $perfcron_e2e_mu );
	foreach ( $perfcron_e2e_shapes as $perfcron_e2e_hook => $perfcron_e2e_pair ) {
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, $perfcron_e2e_hook, $perfcron_e2e_pair[0] );
		wp_schedule_single_event( time() + 2 * HOUR_IN_SECONDS, $perfcron_e2e_hook, $perfcron_e2e_pair[1] );
	}
	wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'perfcron_e2e_delete_daily' );
}
