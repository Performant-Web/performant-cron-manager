<?php
/**
 * The opt-in "Cron status" Dashboard widget (SPEC §7, §9 component 12).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Cli\StatusReport;
use Performant\CronManager\Core\Settings\Settings;

/**
 * A few lines of what `wp performant-cron status` reports, for administrators, only when the
 * `dashboard_widget` setting is on (off by default: no dashboard clutter, SPEC §9 Admin UI).
 */
final class DashboardWidget {

	public const ID = 'perfcron_dashboard_widget';

	// An autoloaded copy of the `dashboard_widget` setting (`1` or `0`), so the Dashboard reads no query (SPEC §10).
	public const COPY_OPTION = 'perfcron_dashboard_widget';

	// Problems listed before "and <n> more".
	private const MAX_PROBLEMS = 3;

	// Status => Dashicon. The status word is always shown next to it: never colour or icon alone.
	private const ICONS = array(
		'pass'  => 'yes-alt',
		'warn'  => 'warning',
		'error' => 'warning',
		'fail'  => 'dismiss',
	);

	/**
	 * Create the widget.
	 *
	 * @param Settings               $settings Plugin settings.
	 * @param StatusReport           $report   The CLI status record (no spawn test, no HTTP).
	 * @param ActionSchedulerAdapter $queue    Action Scheduler adapter.
	 */
	public function __construct( private Settings $settings, private StatusReport $report, private ActionSchedulerAdapter $queue ) {}

	/**
	 * Register on the Dashboard only. The setting is read inside the callback, so no other admin
	 * page reads `perfcron_settings` (SPEC §10).
	 */
	public function hook(): void {
		add_action( 'wp_dashboard_setup', array( $this, 'register' ) );
	}

	/**
	 * Keep the autoloaded copy in step with the setting. Registered on every request, not only in
	 * admin, because the REST settings save runs outside admin (as StoppedAlert's sync does).
	 */
	public function hook_sync(): void {
		add_action( 'add_option_perfcron_settings', array( $this, 'sync' ) );
		add_action( 'update_option_perfcron_settings', array( $this, 'sync' ) );
	}

	/**
	 * Write the copy from the saved setting.
	 */
	public function sync(): void {
		update_option( self::COPY_OPTION, $this->settings->get( 'dashboard_widget' ) ? '1' : '0', true );
	}

	/**
	 * Add the widget when the user may see it and the setting is on. The capability is checked
	 * first, so other users' Dashboards don't read anything.
	 */
	public function register(): void {
		if ( ! current_user_can( 'manage_options' ) || ! $this->is_on() ) {
			return;
		}
		wp_add_dashboard_widget( self::ID, __( 'Cron status', 'performant-cron-manager' ), array( $this, 'render' ) );
	}

	/**
	 * Whether the setting is on, read from the autoloaded copy. A site saved before the copy existed
	 * has none: the first load makes it from the setting, and no later load reads the setting again.
	 */
	private function is_on(): bool {
		$copy = get_option( self::COPY_OPTION, null );
		if ( null === $copy ) {
			$this->sync();
			return (bool) $this->settings->get( 'dashboard_widget' );
		}
		return (bool) $copy;
	}

	/**
	 * Print the widget's content.
	 */
	public function render(): void {
		$report = $this->report->build();
		$fields = $report['fields'];
		$status = (string) $fields['status'];

		echo '<div class="perfcron-dashboard-widget">';
		printf(
			'<p><span class="dashicons dashicons-%1$s" aria-hidden="true"></span> <strong>%2$s</strong> %3$s</p>',
			esc_attr( self::ICONS[ $status ] ?? 'warning' ),
			esc_html( $this->status_word( $status ) ),
			esc_html( $this->last_tick( $fields['last_tick_age'] ) )
		);
		$this->print_list( 'pass' === $status ? array() : $this->problem_lines( $report['problems'] ) );
		$this->print_list( $this->count_lines( $fields ) );
		printf(
			'<p><a href="%1$s">%2$s</a></p></div>',
			esc_url( admin_url( 'tools.php?page=' . AdminScreens::SLUG ) ),
			esc_html__( 'Open Cron Manager', 'performant-cron-manager' )
		);
	}

	/**
	 * The status in a word or two.
	 *
	 * @param string $status pass, warn, fail or error.
	 */
	private function status_word( string $status ): string {
		switch ( $status ) {
			case 'pass':
				return __( 'Healthy.', 'performant-cron-manager' );
			case 'fail':
				return __( 'Not working.', 'performant-cron-manager' );
			default:
				return __( 'Needs attention.', 'performant-cron-manager' );
		}
	}

	/**
	 * The last tick, worded as the Overview header words it (F1).
	 *
	 * @param mixed $age Seconds since the last tick, null when cron never ran.
	 */
	private function last_tick( $age ): string {
		if ( null === $age ) {
			return __( "Cron hasn't run yet", 'performant-cron-manager' );
		}
		/* translators: %s: time span such as "3 minutes". */
		return sprintf( __( 'Cron ran %s ago', 'performant-cron-manager' ), human_time_diff( 0, max( 0, (int) $age ) ) );
	}

	/**
	 * Each problem's cause, at most three, then how many more.
	 *
	 * @param array<int, array<string, mixed>> $problems Checks that didn't pass.
	 * @return string[]
	 */
	private function problem_lines( array $problems ): array {
		$lines = array_map( static fn( array $problem ): string => (string) $problem['cause'], array_slice( $problems, 0, self::MAX_PROBLEMS ) );
		$more  = count( $problems ) - self::MAX_PROBLEMS;
		if ( $more > 0 ) {
			/* translators: %d: number of further problems. */
			$lines[] = sprintf( _n( 'and %d more', 'and %d more', $more, 'performant-cron-manager' ), $more );
		}
		return $lines;
	}

	/**
	 * The counts that aren't zero, then Action Scheduler's past-due actions when it is loaded.
	 *
	 * @param array<string, mixed> $fields The status record.
	 * @return string[]
	 */
	private function count_lines( array $fields ): array {
		$overdue  = (int) $fields['overdue'];
		$paused   = (int) $fields['paused'];
		$orphaned = (int) $fields['orphaned'];
		$past_due = $this->queue->is_available() ? $this->queue->past_due_count() : 0;

		$lines = array(
			/* translators: %d: number of overdue events. */
			$overdue > 0 ? sprintf( _n( '%d overdue', '%d overdue', $overdue, 'performant-cron-manager' ), $overdue ) : '',
			/* translators: %d: number of paused events. */
			$paused > 0 ? sprintf( _n( '%d paused', '%d paused', $paused, 'performant-cron-manager' ), $paused ) : '',
			/* translators: %d: number of orphaned events. */
			$orphaned > 0 ? sprintf( _n( '%d orphaned', '%d orphaned', $orphaned, 'performant-cron-manager' ), $orphaned ) : '',
			/* translators: %d: number of past-due Action Scheduler actions. */
			$past_due > 0 ? sprintf( _n( '%d past-due action', '%d past-due actions', $past_due, 'performant-cron-manager' ), $past_due ) : '',
		);
		return array_values( array_filter( $lines ) );
	}

	/**
	 * A plain list, or nothing when there are no lines.
	 *
	 * @param string[] $lines Lines, not yet escaped.
	 */
	private function print_list( array $lines ): void {
		if ( array() === $lines ) {
			return;
		}
		echo '<ul>';
		foreach ( $lines as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul>';
	}
}
