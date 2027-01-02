<?php
/**
 * C12 Lifecycle: deactivation and uninstall from a declaration of what the plugin creates (factory CORE.md).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Core\Lifecycle;

use wpdb;

/**
 * Everything is found by our prefix, so nothing created later is forgotten ("leave nothing") and
 * nothing without the prefix is touched ("touch nothing else"). SPEC §8 F9, §14.
 */
final class Lifecycle {

	private const SITE_BATCH = 100;

	/**
	 * Build the lifecycle for one plugin.
	 *
	 * @param wpdb     $db           Database.
	 * @param string   $prefix       Our prefix for options, transients and cron hooks, e.g. `perfcron_`.
	 * @param string[] $tables       Our tables, without the site prefix.
	 * @param string[] $kept_options Options kept with the tables when "keep data" is ticked.
	 * @param callable $keep_data    Reads the current site's "keep data on uninstall" setting: fn(): bool.
	 * @param string[] $transients   Transients we know by name, without the WordPress prefix. With a persistent object
	 *                               cache they are not in the options table, so the prefix search cannot find them.
	 */
	public function __construct(
		private wpdb $db,
		private string $prefix,
		private array $tables,
		private array $kept_options,
		private $keep_data,
		private array $transients = array()
	) {}

	/**
	 * Deactivate: stop our scheduled work; keep all data.
	 *
	 * @param bool $network_wide Whether the plugin is being network-deactivated.
	 */
	public function deactivate( bool $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			$this->for_each_site( array( $this, 'unschedule_events' ) );
			return;
		}
		$this->unschedule_events();
	}

	/**
	 * Uninstall: on every site, remove our events, transients and options, and drop our tables
	 * unless that site ticked "keep data". The plugin can be active on any site of a network, so all are checked.
	 */
	public function uninstall(): void {
		$this->for_each_site( array( $this, 'uninstall_site' ) );
		if ( is_multisite() ) {
			$this->delete_network_transients();
		}
	}

	/**
	 * Add our tables to the ones WordPress drops when a site is deleted (filter `wpmu_drop_tables`).
	 *
	 * @param string[] $tables  Tables WordPress will drop.
	 * @param int      $site_id The site being deleted.
	 * @return string[]
	 */
	public function drop_with_site( array $tables, $site_id ): array {
		$site_prefix = $this->db->get_blog_prefix( (int) $site_id );
		foreach ( $this->tables as $table ) {
			$tables[ $table ] = $site_prefix . $table;
		}
		return $tables;
	}

	/**
	 * Uninstall on the current site.
	 */
	public function uninstall_site(): void {
		$keep = (bool) call_user_func( $this->keep_data );
		$this->unschedule_events();
		$this->delete_transients();
		foreach ( $this->option_names( '' ) as $name ) {
			if ( ! $keep || ! in_array( $name, $this->kept_options, true ) ) {
				delete_option( $name );
			}
		}
		if ( ! $keep ) {
			$this->drop_tables();
		}
	}

	/**
	 * Remove every scheduled event whose hook has our prefix, whatever its arguments.
	 */
	public function unschedule_events(): void {
		$hooks = array();
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				if ( str_starts_with( (string) $hook, $this->prefix ) ) {
					$hooks[ $hook ] = true;
				}
			}
		}
		foreach ( array_keys( $hooks ) as $hook ) {
			wp_unschedule_hook( (string) $hook );
		}
	}

	/**
	 * Run a callback on every site of the network (in batches), or once on a single site. SiteSetup uses it for a network activation.
	 *
	 * @param callable $callback Called with no arguments while switched to each site.
	 */
	public function for_each_site( callable $callback ): void {
		if ( ! is_multisite() ) {
			$callback();
			return;
		}
		$offset = 0;
		do {
			$site_ids = get_sites(
				array(
					'fields'                 => 'ids',
					'number'                 => self::SITE_BATCH,
					'offset'                 => $offset,
					'orderby'                => 'id',
					'update_site_meta_cache' => false,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				try {
					$callback();
				} finally {
					// A throwing callback must not leave the rest of the request on another site.
					restore_current_blog();
				}
			}
			$offset += self::SITE_BATCH;
			$full    = self::SITE_BATCH === count( $site_ids );
		} while ( $full );
	}

	/**
	 * Delete our transients through WordPress, so a persistent object cache is cleaned too. The rows found by
	 * prefix (and their timeout rows) go as well, which also catches a timeout whose value is already gone.
	 */
	private function delete_transients(): void {
		foreach ( $this->option_names( '_transient_' ) as $name ) {
			$key = substr( $name, strlen( '_transient_' ) );
			if ( ! str_starts_with( $key, 'timeout_' ) ) {
				delete_transient( $key );
			}
			delete_option( $name );
		}
		foreach ( $this->option_names( '_site_transient_' ) as $name ) {
			$key = substr( $name, strlen( '_site_transient_' ) );
			if ( ! str_starts_with( $key, 'timeout_' ) ) {
				delete_site_transient( $key );
			}
			delete_option( $name );
		}
		foreach ( $this->transients as $key ) {
			delete_transient( $key );
			delete_site_transient( $key );
		}
	}

	/**
	 * Option names on the current site that start with a WordPress prefix followed by ours.
	 * Transients include their `_timeout_` rows, so an orphaned timeout goes too.
	 *
	 * @param string $wp_prefix '' for plain options, or `_transient_` / `_site_transient_`.
	 * @return string[]
	 */
	private function option_names( string $wp_prefix ): array {
		$like = array( $this->db->esc_like( $wp_prefix . $this->prefix ) . '%' );
		if ( '' !== $wp_prefix ) {
			$like[] = $this->db->esc_like( $wp_prefix . 'timeout_' . $this->prefix ) . '%';
		}
		$names = array();
		foreach ( $like as $pattern ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$found = $this->db->get_col( $this->db->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $this->db->options, $pattern ) );
			$names = array_merge( $names, array_map( 'strval', (array) $found ) );
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * Delete our network-wide transients (multisite keeps them in sitemeta).
	 */
	private function delete_network_transients(): void {
		$network_id = get_current_network_id();
		foreach ( array( '_site_transient_', '_site_transient_timeout_' ) as $wp_prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$keys = $this->db->get_col( $this->db->prepare( 'SELECT meta_key FROM %i WHERE site_id = %d AND meta_key LIKE %s', $this->db->sitemeta, $network_id, $this->db->esc_like( $wp_prefix . $this->prefix ) . '%' ) );
			foreach ( (array) $keys as $key ) {
				$key = (string) $key;
				if ( str_starts_with( $key, $wp_prefix ) && ! str_starts_with( $key, $wp_prefix . 'timeout_' ) ) {
					delete_site_transient( substr( $key, strlen( $wp_prefix ) ) );
				}
				delete_network_option( $network_id, (string) $key );
			}
		}
	}

	/**
	 * Drop our tables on the current site.
	 */
	private function drop_tables(): void {
		foreach ( $this->tables as $table ) {
			$this->db->query( "DROP TABLE IF EXISTS {$this->db->prefix}{$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}
}
