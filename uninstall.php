<?php
/**
 * Uninstall: removes the plugin's data unless "keep data on uninstall" is ticked (SPEC §14).
 *
 * Removes the run-log table and its version option; ROADMAP item F9 adds the settings, transients and events.
 *
 * @package Performant\CronManager
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

define( 'PERFCRON_DB_VERSION', '1' );
require_once __DIR__ . '/src/Autoloader.php';
Performant\CronManager\Autoloader::register( __DIR__ . '/src' );

global $wpdb;
$perfcron_settings = get_option( 'perfcron_settings', array() );
$perfcron_keep     = is_array( $perfcron_settings ) && ! empty( $perfcron_settings['keep_data_on_uninstall'] );
( new Performant\CronManager\Core\RunLog\RunLog( $wpdb ) )->remove_data( $perfcron_keep );
