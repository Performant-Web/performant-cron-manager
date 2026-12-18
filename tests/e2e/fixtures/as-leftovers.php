<?php
/**
 * Test-only: the Action Scheduler actions scheduled by a plugin a spec installs and then deletes
 * (WooCommerce in cli-status.spec.ts, WP Mail SMTP in conflict.spec.ts). Run with
 * `wp eval-file <this file> mark|clean`. mark records the newest action's ID; clean deletes the
 * actions added since, with their logs. Left behind, they fail once due, for want of the deleted
 * plugin's callbacks, and a later spec's Overview turns amber with "1 Action Scheduler action
 * failed in the last 24 hours" (#369).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test-only fixture on a throwaway site.

global $wpdb;
$perfcron_e2e_action  = $args[0] ?? '';
$perfcron_e2e_option  = 'perfcron_e2e_as_mark';
$perfcron_e2e_actions = $wpdb->prefix . 'actionscheduler_actions';
// No table until a plugin with Action Scheduler first runs: then every action is the spec's.
$perfcron_e2e_exists = $perfcron_e2e_actions === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfcron_e2e_actions ) ) );

if ( 'mark' === $perfcron_e2e_action ) {
	$perfcron_e2e_newest = $perfcron_e2e_exists ? (int) $wpdb->get_var( "SELECT COALESCE( MAX( action_id ), 0 ) FROM {$perfcron_e2e_actions}" ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
	update_option( $perfcron_e2e_option, $perfcron_e2e_newest, false );
	return;
}

if ( 'clean' === $perfcron_e2e_action ) {
	$perfcron_e2e_mark = (int) get_option( $perfcron_e2e_option, 0 );
	if ( $perfcron_e2e_exists ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_logs WHERE action_id > %d", $perfcron_e2e_mark ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$perfcron_e2e_actions} WHERE action_id > %d", $perfcron_e2e_mark ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name.
	}
	delete_option( $perfcron_e2e_option );
	return;
}

WP_CLI::error( 'Unknown action.' );
