<?php
/**
 * Plugin entry point.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Start the plugin. Safe to call more than once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		/**
		 * Fires once the plugin has loaded its components.
		 */
		do_action( 'perfcron_loaded' );
	}
}
