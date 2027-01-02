<?php
/**
 * Plugin entry point.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Cli\Cli;
use Performant\CronManager\Cli\DiagnosisRows;
use Performant\CronManager\Cli\EventRows;
use Performant\CronManager\Cli\LogRows;
use Performant\CronManager\Cli\StatusReport;
use Performant\CronManager\Core\Lifecycle\Lifecycle;
use Performant\CronManager\Core\Lifecycle\SiteSetup;
use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\Rest\SettingsRoutes;
use Performant\CronManager\Core\RunLog\LastFailure;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Core\Settings\Field;
use Performant\CronManager\Core\Settings\Settings;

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
			Field::boolean( 'stopped_alert', false, static fn() => __( 'Email the site admin when cron stops running', 'performant-cron-manager' ) ),
			// F12: off until the owner switches it on (SPEC §8 F12), beside F8's switch.
			Field::boolean( 'failure_summary', false, static fn() => __( 'Email a daily summary of failed events', 'performant-cron-manager' ) ),
			Field::integer( 'stopped_after_hours', 2, 1, 24, static fn() => __( 'Hours without a cron run before the email is sent', 'performant-cron-manager' ) ),
			Field::email( 'alert_email', '', static fn() => __( 'Send the email to (empty: the site admin email)', 'performant-cron-manager' ) ),
			Field::boolean( 'dashboard_widget', false, static fn() => __( 'Show the cron status widget on the Dashboard', 'performant-cron-manager' ) ),
			Field::boolean( 'keep_data_on_uninstall', false, static fn() => __( 'Keep the run log and settings when the plugin is deleted', 'performant-cron-manager' ) )
		);
		return self::$settings;
	}

	/**
	 * The Copy diagnostics block builder (SPEC §9 component 16). Building it costs nothing: the
	 * block is read only when text() is called.
	 */
	public static function diagnostics(): Diagnostics {
		global $wpdb;
		$log = new RunLog( $wpdb );
		return new Diagnostics( new StatusReport( new CronReader(), new OwnerResolver(), $log ), new ActionSchedulerAdapter(), $log, self::settings() );
	}

	/**
	 * Activation: create and verify the run log table (SPEC §12 P7), schedule its daily prune and the
	 * hourly stopped check; on a network activation, on every site unless the network is large (#173).
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public static function activate( $network_wide = false ): void {
		self::site_setup()->activate( (bool) $network_wide );
	}

	/**
	 * The per-site setup: table, schema version and our two events (SPEC §11, §14).
	 */
	public static function site_setup(): SiteSetup {
		global $wpdb;
		return new SiteSetup(
			$wpdb,
			plugin_basename( PERFCRON_FILE ),
			static function ( RunLog $log ): void {
				$log->schedule_prune();
				( new StoppedAlert( $log ) )->schedule();
				( new FailureSummary( $log, new OwnerResolver() ) )->schedule();
			},
			array( self::lifecycle(), 'for_each_site' )
		);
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
		$log    = new RunLog( $wpdb );
		$queue  = new ActionSchedulerAdapter();
		$alert  = new StoppedAlert( $log );
		( new RestController( new CronReader(), $owners, $log, $queue, $alert ) )->add_to( $rest );
		( new SafeRunner( $log, $owners ) )->add_to( $rest );
		( new EventActions( $log, $owners ) )->add_to( $rest );
		( new MissedSchedule( $log ) )->add_to( $rest );
		( new WeekView( new CronReader(), $owners, $log ) )->add_to( $rest );
		$schedules = new CustomSchedules();
		$schedules->add_to( $rest );
		$schedules->hook();
		$rest->hook();

		// Before TickRecorder: it records the tick (and so ends an outage) as soon as it is hooked.
		$alert->hook();
		( new FailureSummary( $log, $owners ) )->hook();
		$setup = self::site_setup();
		$setup->hook( 'load-tools_page_' . AdminScreens::SLUG );
		( new TickRecorder( $log, $owners, null, $setup ) )->hook();
		$log->hook();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Cli::register( new StatusReport( new CronReader(), $owners, new RunLog( $wpdb ) ), new EventRows( new CronReader(), $owners ), new LogRows( new RunLog( $wpdb ), $owners ), new DiagnosisRows() );
		}

		$dashboard = new DashboardWidget( self::settings(), new StatusReport( new CronReader(), $owners, $log ), $queue );
		$dashboard->hook_sync();

		if ( is_admin() ) {
			$offer = new AlertOffer( self::settings() );
			$offer->hook();
			$overview = new OverviewScreen( new CronReader(), $owners, $log, $queue, $offer );
			$settings = new SettingsScreen( self::settings(), $alert );
			( new AdminScreens( new LogScreen( $log ), new ActionSchedulerScreen( $queue ), $overview, $settings, new DiagnosisScreen( new CopyDiagnosticsSection( self::diagnostics() ) ), new MissedScreen(), new SchedulesScreen( $schedules ) ) )->hook();
			( new CsvExport( new LogRows( $log, $owners ), new EventRows( new CronReader(), $owners ), $log ) )->hook();
			( new SiteHealthTests( new ActionSchedulerAdapter() ) )->hook();
			( new SiteHealthInfo( self::diagnostics() ) )->hook();
			$dashboard->hook();
		}

		add_filter( 'wpmu_drop_tables', array( self::lifecycle(), 'drop_with_site' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( PERFCRON_FILE ), array( self::class, 'action_links' ) );

		/**
		 * Fires once the plugin has loaded its components.
		 */
		do_action( 'perfcron_loaded' );
	}

	/**
	 * The Plugins list row: a "Cron Manager" link to our screen, first, for users who can open it (#235).
	 *
	 * @param array<int|string, string> $links The row's action links.
	 * @return array<int|string, string>
	 */
	public static function action_links( array $links ): array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $links;
		}
		$link = sprintf( '<a href="%1$s">%2$s</a>', esc_url( admin_url( 'tools.php?page=' . AdminScreens::SLUG ) ), esc_html__( 'Cron Manager', 'performant-cron-manager' ) );
		return array_merge( array( 'perfcron' => $link ), $links );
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
			array( 'perfcron_settings', 'perfcron_db_version', CustomSchedules::OPTION ),
			static fn(): bool => (bool) self::settings()->get( 'keep_data_on_uninstall' ),
			array( LastFailure::TRANSIENT )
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
