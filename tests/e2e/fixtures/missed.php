<?php
/**
 * Test-only: add or remove the missed scheduled posts of tests/e2e/missed.spec.ts on the tests site.
 * Run with `wp eval-file <this file> add|remove`. Every action first deletes the posts it added.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.

global $wpdb;
$perfcron_e2e_posts = get_posts(
	array(
		'post_type'   => 'any',
		'post_status' => 'any',
		'meta_key'    => '_perfcron_e2e_missed', // phpcs:ignore WordPress.DB.SlowDBQuery
		'numberposts' => -1,
		'fields'      => 'ids',
	)
);
foreach ( $perfcron_e2e_posts as $perfcron_e2e_id ) {
	wp_delete_post( $perfcron_e2e_id, true );
}
// And the run-log rows an earlier Publish now wrote, so the spec counts only its own.
$perfcron_e2e_suppress = $wpdb->suppress_errors( true );
$wpdb->delete( $wpdb->prefix . 'perfcron_log', array( 'context' => 'missed_publish' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->suppress_errors( $perfcron_e2e_suppress );
if ( 'add' !== ( $args[0] ?? '' ) ) {
	return;
}

// Stuck in `future` with a past date, as on a site whose cron never ran. wp_insert_post() would
// publish a past-dated future post at once, so the status and dates are written directly.
$perfcron_e2e_stuck = static function ( string $type, string $title, int $ago ) use ( $wpdb ): void {
	$id   = wp_insert_post(
		array(
			'post_type'   => $type,
			'post_title'  => $title,
			'post_status' => 'draft',
			'meta_input'  => array( '_perfcron_e2e_missed' => 1 ),
		)
	);
	$when = time() - $ago;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->update(
		$wpdb->posts,
		array(
			'post_status'   => 'future',
			'post_date'     => wp_date( 'Y-m-d H:i:s', $when ),
			'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $when ),
		),
		array( 'ID' => $id )
	);
	clean_post_cache( $id );
};
$perfcron_e2e_stuck( 'post', 'E2E missed post', 2 * HOUR_IN_SECONDS );
$perfcron_e2e_stuck( 'page', 'E2E missed page', HOUR_IN_SECONDS );
// Within the overdue grace: not missed yet, so never listed.
$perfcron_e2e_stuck( 'post', 'E2E just late post', MINUTE_IN_SECONDS );
