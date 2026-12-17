<?php
/**
 * Per-site setup: the run log table and our scheduled events, on every path that needs them (SPEC §11, §14; STANDARDS §5.5).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Core\Lifecycle;

use Performant\CronManager\Core\RunLog\RunLog;
use WP_Site;
use wpdb;

/**
 * One idempotent setup for a site: create and verify the table, set `perfcron_db_version`, create the autoloaded `perfcron_schedules`, schedule
 * our events. Used by activation (each site of a network unless it is large), by `wp_initialize_site`
 * for sites created later, and by the first cron request or load of our screen on a site that missed it.
 * Never on other admin or front-end loads (SPEC §10).
 */
final class SiteSetup {

	/**
	 * Create the setup.
	 *
	 * @param wpdb     $db         Database; its prefix follows switch_to_blog().
	 * @param string   $plugin     The plugin's basename, to tell whether it is network-active.
	 * @param callable $schedule   Schedules our events on the current site: fn( RunLog $log ): void.
	 * @param callable $each_site  Runs a callback on every site of the network: fn( callable $callback ): void.
	 */
	public function __construct(
		private wpdb $db,
		private string $plugin,
		private $schedule,
		private $each_site
	) {}

	/**
	 * Hook the paths after activation: new sites (after core's own setup at 10) and our screen's load.
	 *
	 * @param string $screen_hook The `load-…` action of our admin screen.
	 */
	public function hook( string $screen_hook ): void {
		if ( is_multisite() ) {
			add_action( 'wp_initialize_site', array( $this, 'initialize_site' ), 11 );
		}
		add_action( $screen_hook, array( $this, 'maybe_run' ) );
	}

	/**
	 * Activation: the current site, or every site on a network activation unless the network is large.
	 * A large network's sites are set up on their first cron request or load of our screen.
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public function activate( bool $network_wide ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			$this->run();
			return;
		}
		if ( wp_is_large_network( 'sites' ) ) {
			return;
		}
		call_user_func( $this->each_site, array( $this, 'run' ) );
	}

	/**
	 * Set up the current site. A table that can't be created is stored for the Overview (SPEC §6.7); the events are scheduled anyway.
	 */
	public function run(): void {
		$log = new RunLog( $this->db );
		$log->create_table();
		// Autoloaded: `cron_schedules` reads it on any request, so a missing option would cost a query (SPEC §10).
		add_option( 'perfcron_schedules', array(), '', true );
		call_user_func( $this->schedule, $log );
	}

	/**
	 * Set up the current site when its schema version is missing or old. One option read.
	 */
	public function maybe_run(): void {
		if ( get_option( 'perfcron_db_version' ) !== PERFCRON_DB_VERSION ) {
			$this->run();
		}
	}

	/**
	 * `wp_initialize_site`: set up a new site when the plugin is network-active.
	 *
	 * @param WP_Site $site The new site.
	 */
	public function initialize_site( WP_Site $site ): void {
		if ( ! $this->network_active() ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		try {
			$this->run();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Whether the plugin is network-active (the site option core keeps; no wp-admin include needed).
	 */
	private function network_active(): bool {
		$active = get_site_option( 'active_sitewide_plugins', array() );
		return is_array( $active ) && isset( $active[ $this->plugin ] );
	}
}
