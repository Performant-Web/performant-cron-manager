<?php
/**
 * Test-only: set up tests/e2e/remove.spec.ts on the tests site.
 * Run with `wp eval-file <this file> add|remove|list|drop-once`. Nothing handles these hooks, so
 * every event shows as orphaned. `list` prints what is left of them as JSON (hook, args, schedule);
 * `drop-once` unschedules the single event behind the screen's back.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.

$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_hooks  = array( 'perfcron_e2e_remove_once', 'perfcron_e2e_remove_daily' );

if ( 'list' === $perfcron_e2e_action ) {
	$perfcron_e2e_found = array();
	foreach ( _get_cron_array() as $perfcron_e2e_hooks_at ) {
		foreach ( $perfcron_e2e_hooks as $perfcron_e2e_hook ) {
			foreach ( $perfcron_e2e_hooks_at[ $perfcron_e2e_hook ] ?? array() as $perfcron_e2e_event ) {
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
if ( 'drop-once' === $perfcron_e2e_action ) {
	wp_unschedule_hook( 'perfcron_e2e_remove_once' );
	return;
}

foreach ( $perfcron_e2e_hooks as $perfcron_e2e_hook ) {
	wp_unschedule_hook( $perfcron_e2e_hook );
}
if ( 'add' === $perfcron_e2e_action ) {
	// Two events share a hook with different args: Remove must take exactly one of them.
	wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'perfcron_e2e_remove_once', array( 'site-a', array( 'batch' => 7 ) ) );
	wp_schedule_single_event( time() + 2 * HOUR_IN_SECONDS, 'perfcron_e2e_remove_once', array( 'site-b' ) );
	wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'perfcron_e2e_remove_daily' );
}
