<?php
/**
 * Plugin entry point.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Lifecycle\Lifecycle;
use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\Rest\SettingsRoutes;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Core\Settings\Field;
use Performant\CronManager\Core\Settings\Settings;
use Performant\CronManager\Diagnosis\Diagnosis;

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
	 * The plugin's settings, built on first use.
	 *
	 * @var Settings|null
	 */
	private static ?Settings $settings = null;

	/**
	 * Cron Manager's settings (SPEC §7, §8 F8, §14). Labels are translated when read, not here.
	 */
	public static function settings(): Settings {
		self::$settings ??= new Settings(
			'perfcron_settings',
			Field::boolean( 'stopped_alert', true, static fn() => __( 'Email the site admin when cron stops running', 'performant-cron-manager' ) ),
			Field::integer( 'stopped_after_hours', 2, 1, 24, static fn() => __( 'Hours without a cron run before the email is sent', 'performant-cron-manager' ) ),
			Field::boolean( 'dashboard_widget', false, static fn() => __( 'Show the cron status widget on the Dashboard', 'performant-cron-manager' ) ),
			Field::boolean( 'keep_data_on_uninstall', false, static fn() => __( 'Keep the run log and settings when the plugin is deleted', 'performant-cron-manager' ) )
		);
		return self::$settings;
	}

	/**
	 * Activation: create and verify the run log table (SPEC §12 P7). Network-wide activation is F9.
	 */
	public static function activate(): void {
		global $wpdb;
		( new RunLog( $wpdb ) )->create_table();
	}

	/**
	 * Start the plugin. Safe to call more than once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		$rest = new Rest( 'performant-cron/v1' );
		( new SettingsRoutes( self::settings() ) )->add_to( $rest );
		global $wpdb;
		$owners = new OwnerResolver();
		$events = new EventListing( new CronReader(), $owners );
		( new RestController( $events ) )->add_to( $rest );
		( new SafeRunner( new RunLog( $wpdb ), $owners ) )->add_to( $rest );
		$rest->hook();

		( new TickRecorder( new RunLog( $wpdb ), $owners ) )->hook();
		self::register_cli( $events );

		if ( is_admin() ) {
			( new AdminScreens() )->hook();
		}

		add_filter( 'wpmu_drop_tables', array( self::lifecycle(), 'drop_with_site' ), 10, 2 );

		/**
		 * Fires once the plugin has loaded its components.
		 */
		do_action( 'perfcron_loaded' );
	}

	/**
	 * `wp performant-cron status` and `events` (SPEC §7). Only WP-CLI requests get them.
	 *
	 * @param EventListing $events Event list, shared with the REST routes.
	 */
	private static function register_cli( EventListing $events ): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		\WP_CLI::add_command( 'performant-cron', new Cli( new StatusReport( Diagnosis::for_site( false ), $events ), $events ) );
	}

	/**
	 * What deactivation and uninstall remove (SPEC §8 F9, §14). Found by prefix, so later components need no change here.
	 */
	public static function lifecycle(): Lifecycle {
		global $wpdb;
		return new Lifecycle(
			$wpdb,
			'perfcron_',
			array( 'perfcron_log' ),
			array( 'perfcron_settings', 'perfcron_db_version' ),
			static fn(): bool => (bool) self::settings()->get( 'keep_data_on_uninstall' )
		);
	}

	/**
	 * Deactivation hook: unschedule our events, keep data.
	 *
	 * @param bool $network_wide Whether the plugin is being network-deactivated.
	 */
	public static function deactivate( $network_wide = false ): void {
		self::lifecycle()->deactivate( (bool) $network_wide );
	}
}
