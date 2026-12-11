<?php
/**
 * Uninstall: removes our table, options, transients and scheduled events on every site, keeping the
 * log and settings where "keep data on uninstall" is ticked (SPEC §8 F9, §14).
 *
 * @package Performant\CronManager
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\CronManager\Autoloader::register( __DIR__ . '/src' );

Performant\CronManager\Plugin::lifecycle()->uninstall();
