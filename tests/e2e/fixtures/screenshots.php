<?php
/**
 * Test-only: the wordpress.org screenshots' scene (tests/e2e/screenshots.spec.ts, #160) on the tests site.
 * Run with `wp eval-file <this file> add|loopback-blocked|remove`.
 *
 * - add: four stand-in plugins with real-looking names (never a real product), their cron events
 *   (one overdue, one orphaned), a run log with one failed run and its error at file:line, Action
 *   Scheduler actions past due and failed, the site name "Example Store", and a must-use loader
 *   (screenshots-loader.php) that keeps cron, the queue runner and other plugins' notices off screen.
 * - loopback-blocked: the site's call to its own wp-cron.php fails, for the Diagnosis screenshot.
 * - remove: put everything back.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only files on the tests site.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Test-only fixture on a throwaway site.

use Performant\CronManager\Core\RunLog\RunLog;

global $wpdb;
$perfcron_e2e_action  = $args[0] ?? '';
$perfcron_e2e_mu      = WPMU_PLUGIN_DIR . '/perfcron-e2e-screenshots.php';
$perfcron_e2e_saved   = 'perfcron_e2e_screenshots_saved';
$perfcron_e2e_plugins = array(
	'shop-inventory-sync' => array( 'Shop Inventory Sync', array( 'shop_inventory_sync' => 'hourly' ) ),
	'nightly-backups'     => array( 'Nightly Backups', array( 'nightly_backups_run' => 'daily' ) ),
	'sitemap-builder'     => array( 'Sitemap Builder', array( 'sitemap_builder_rebuild' => 'twicedaily' ) ),
	'newsletter-digest'   => array( 'Newsletter Digest', array( 'newsletter_digest_send' => 'weekly' ) ),
);
// Left behind by a gallery plugin that was deleted: nothing handles it.
$perfcron_e2e_orphan = 'gallery_regenerate_thumbnails';
$perfcron_e2e_hooks  = array( $perfcron_e2e_orphan );
foreach ( $perfcron_e2e_plugins as $perfcron_e2e_plugin ) {
	$perfcron_e2e_hooks = array_merge( $perfcron_e2e_hooks, array_keys( $perfcron_e2e_plugin[1] ) );
}
$perfcron_e2e_as_hooks = array( 'shop_inventory_import_batch', 'newsletter_digest_deliver' );

if ( 'loopback-blocked' === $perfcron_e2e_action ) {
	update_option( 'perfcron_e2e_screenshots', 'loopback-blocked', false );
	return;
}

// Start from nothing every time, so a killed run leaves nothing that changes the next one.
foreach ( $perfcron_e2e_hooks as $perfcron_e2e_hook ) {
	wp_unschedule_hook( $perfcron_e2e_hook );
}
foreach ( array_keys( $perfcron_e2e_plugins ) as $perfcron_e2e_slug ) {
	wp_delete_file( WP_PLUGIN_DIR . "/{$perfcron_e2e_slug}/{$perfcron_e2e_slug}.php" );
	if ( is_dir( WP_PLUGIN_DIR . "/{$perfcron_e2e_slug}" ) ) {
		rmdir( WP_PLUGIN_DIR . "/{$perfcron_e2e_slug}" );
	}
}
wp_delete_file( $perfcron_e2e_mu );
delete_option( 'perfcron_e2e_screenshots' );
if ( class_exists( 'ActionScheduler' ) ) {
	$perfcron_e2e_in = implode( ', ', array_fill( 0, count( $perfcron_e2e_as_hooks ), '%s' ) );
	$wpdb->query( $wpdb->prepare( "DELETE l FROM {$wpdb->prefix}actionscheduler_logs l JOIN {$wpdb->prefix}actionscheduler_actions a ON a.action_id = l.action_id WHERE a.hook IN ( {$perfcron_e2e_in} )", $perfcron_e2e_as_hooks ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE hook IN ( {$perfcron_e2e_in} )", $perfcron_e2e_as_hooks ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
}
$perfcron_e2e_log = new RunLog( $wpdb );
$perfcron_e2e_log->drop_table();
$perfcron_e2e_log->create_table();
delete_transient( 'doing_cron' );

$perfcron_e2e_old = get_option( $perfcron_e2e_saved );
if ( is_array( $perfcron_e2e_old ) ) {
	update_option( 'blogname', $perfcron_e2e_old['blogname'] );
	null === $perfcron_e2e_old['tick'] ? delete_option( 'perfcron_last_tick' ) : update_option( 'perfcron_last_tick', $perfcron_e2e_old['tick'], true );
	delete_option( $perfcron_e2e_saved );
}
if ( 'add' !== $perfcron_e2e_action ) {
	return;
}

update_option(
	$perfcron_e2e_saved,
	array(
		'blogname' => get_option( 'blogname' ),
		'tick'     => get_option( 'perfcron_last_tick', null ),
	),
	false
);
update_option( 'blogname', 'Example Store' );
update_option( 'perfcron_last_tick', time() - 4 * MINUTE_IN_SECONDS, true );
update_option( 'perfcron_e2e_screenshots', 'on', false );

// The stand-in plugins: a header and the callbacks for their hooks. The loader includes them, so
// Cron Manager names each event's owner from the file, as it does for a real plugin.
foreach ( $perfcron_e2e_plugins as $perfcron_e2e_slug => list( $perfcron_e2e_name, $perfcron_e2e_events ) ) {
	wp_mkdir_p( WP_PLUGIN_DIR . "/{$perfcron_e2e_slug}" );
	$perfcron_e2e_code = "<?php\n/**\n * Plugin Name: {$perfcron_e2e_name}\n * Description: Test-only stand-in for the Cron Manager screenshots.\n */\n";
	foreach ( array_keys( $perfcron_e2e_events ) as $perfcron_e2e_hook ) {
		$perfcron_e2e_code .= "add_action( '{$perfcron_e2e_hook}', static function (): void {} );\n";
	}
	file_put_contents( WP_PLUGIN_DIR . "/{$perfcron_e2e_slug}/{$perfcron_e2e_slug}.php", $perfcron_e2e_code );
	foreach ( $perfcron_e2e_events as $perfcron_e2e_hook => $perfcron_e2e_recurrence ) {
		wp_schedule_event( time() + 20 * MINUTE_IN_SECONDS, $perfcron_e2e_recurrence, $perfcron_e2e_hook );
	}
}
// Overdue: the inventory sync should have run 2 hours ago.
wp_unschedule_hook( 'shop_inventory_sync' );
wp_schedule_event( time() - 2 * HOUR_IN_SECONDS, 'hourly', 'shop_inventory_sync' );
wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'daily', $perfcron_e2e_orphan );
wp_mkdir_p( WPMU_PLUGIN_DIR );
copy( __DIR__ . '/screenshots-loader.php', $perfcron_e2e_mu );

// The run log: a day of ordinary runs, then the backup that failed, with its error and file:line.
$perfcron_e2e_row = static function ( string $hook, string $owner, int $ago, array $fields = array() ) use ( $perfcron_e2e_log ): void {
	$perfcron_e2e_log->record(
		array_merge(
			array(
				'run_id'      => substr( md5( $hook . $ago ), 0, 16 ),
				'hook'        => $hook,
				'owner'       => $owner,
				'started_at'  => gmdate( 'Y-m-d H:i:s', time() - $ago ),
				'duration_ms' => 90 + crc32( $hook . $ago ) % 800,
				'peak_mem_kb' => 24576,
				'status'      => 'ok',
				'context'     => 'cron',
			),
			$fields
		)
	);
};
for ( $perfcron_e2e_i = 12; $perfcron_e2e_i >= 1; $perfcron_e2e_i-- ) {
	$perfcron_e2e_row( 'shop_inventory_sync', 'shop-inventory-sync', $perfcron_e2e_i * HOUR_IN_SECONDS + 180 );
}
$perfcron_e2e_row( 'sitemap_builder_rebuild', 'sitemap-builder', 5 * HOUR_IN_SECONDS + 40 );
$perfcron_e2e_row( 'wp_version_check', '', 7 * HOUR_IN_SECONDS + 95 );
$perfcron_e2e_row(
	'nightly_backups_run',
	'nightly-backups',
	3 * HOUR_IN_SECONDS + 12,
	array(
		'duration_ms' => 30215,
		'peak_mem_kb' => 262144,
		'status'      => 'failed',
		'error'       => 'Uncaught RuntimeException: Could not write archive: disk quota exceeded (wp-content/plugins/nightly-backups/includes/class-archive.php:214)',
	)
);
// No real cron run adds rows while the screenshots are taken.
set_transient( 'doing_cron', sprintf( '%.22F', microtime( true ) + 10 * MINUTE_IN_SECONDS ) );

if ( ! class_exists( 'ActionScheduler' ) ) {
	return;
}
ActionScheduler_DataController::mark_migration_complete();
$perfcron_e2e_store = ActionScheduler::store();
$perfcron_e2e_add   = static function ( string $hook, int $offset, int $id ): int {
	return (int) as_schedule_single_action( time() + $offset, $hook, array( 'batch' => $id ), str_replace( '_', '-', strtok( $hook, '_' ) ) );
};
foreach ( array( 2 * HOUR_IN_SECONDS, 90 * MINUTE_IN_SECONDS, 45 * MINUTE_IN_SECONDS ) as $perfcron_e2e_i => $perfcron_e2e_late ) {
	$perfcron_e2e_add( 'shop_inventory_import_batch', -$perfcron_e2e_late, 100 + $perfcron_e2e_i );
}
for ( $perfcron_e2e_i = 0; $perfcron_e2e_i < 4; $perfcron_e2e_i++ ) {
	$perfcron_e2e_add( 'newsletter_digest_deliver', ( $perfcron_e2e_i + 1 ) * HOUR_IN_SECONDS, 200 + $perfcron_e2e_i );
	$perfcron_e2e_store->mark_complete( $perfcron_e2e_add( 'shop_inventory_import_batch', -( $perfcron_e2e_i + 5 ) * HOUR_IN_SECONDS, 300 + $perfcron_e2e_i ) );
}
foreach ( array( 'shop_inventory_import_batch', 'newsletter_digest_deliver' ) as $perfcron_e2e_i => $perfcron_e2e_hook ) {
	$perfcron_e2e_failed = $perfcron_e2e_add( $perfcron_e2e_hook, -( $perfcron_e2e_i + 2 ) * HOUR_IN_SECONDS, 400 + $perfcron_e2e_i );
	$perfcron_e2e_store->mark_failure( $perfcron_e2e_failed );
	ActionScheduler::logger()->log( $perfcron_e2e_failed, 'action failed via WP Cron: remote API returned 503 Service Unavailable', as_get_datetime_object( time() + 1 ) );
}
