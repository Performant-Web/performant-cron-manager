<?php
/**
 * Plugin Name:       Performant Cron Manager
 * Description:       See every scheduled task and background job, run them safely, and know when cron stops.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-cron-manager
 * Domain Path:       /languages
 *
 * @package Performant\CronManager
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFCRON_VERSION', '0.1.0' );
define( 'PERFCRON_DB_VERSION', '1' );
define( 'PERFCRON_FILE', __FILE__ );
define( 'PERFCRON_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\CronManager\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only (SPEC §6).
	add_action( 'admin_notices', array( 'Performant\\CronManager\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\CronManager\Autoloader::register( __DIR__ . '/src' );

register_activation_hook( __FILE__, array( Performant\CronManager\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Performant\CronManager\Plugin::class, 'deactivate' ) );
add_action( 'plugins_loaded', array( Performant\CronManager\Plugin::class, 'boot' ) );
