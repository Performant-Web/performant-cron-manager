<?php
/**
 * Uninstall: removes the plugin's data unless "keep data on uninstall" is ticked (SPEC §14).
 *
 * Nothing is stored yet; ROADMAP item F9 fills this in with the table, options, transients and events.
 *
 * @package Performant\CronManager
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
