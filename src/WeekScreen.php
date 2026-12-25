<?php
/**
 * The Week tab of the admin screens (SPEC §8 F13, §9 component 12 `AdminScreens`).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Tools → Cron Manager → Week. AdminScreens owns the menu and the tabs; this prints the tab's
 * two sections, and assets/week.js fills them from GET /week. The server render reads nothing.
 */
final class WeekScreen {

	public const SCRIPT = 'perfcron-week';

	/**
	 * What the script needs: the route, link bases, date formats and translated text.
	 *
	 * @return array<string, mixed>
	 */
	public function screen_data(): array {
		$base = add_query_arg( 'page', AdminScreens::SLUG, admin_url( 'tools.php' ) );
		return array(
			'path'           => '/performant-cron/v1/week',
			'repairPath'     => '/performant-cron/v1/log/repair',
			'eventsUrl'      => add_query_arg( 'tab', 'events', $base ),
			'logUrl'         => add_query_arg( 'tab', 'log', $base ),
			'diagnosticsUrl' => AdminScreens::diagnostics_url(),
			'dateFormat'     => get_option( 'date_format' ),
			'timeFormat'     => get_option( 'time_format' ),
			'text'           => $this->text(),
		);
	}

	/**
	 * Print the Week tab: the two sections, each with its loading state.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$sections = array(
			'upcoming' => __( 'Coming up', 'performant-cron-manager' ),
			'failures' => __( 'Last 7 days', 'performant-cron-manager' ),
		);
		?>
		<h2 class="screen-reader-text"><?php esc_html_e( 'Week', 'performant-cron-manager' ); ?></h2>
		<div class="perfcron-week">
		<?php foreach ( $sections as $key => $heading ) : ?>
			<section id="perfcron-week-<?php echo esc_attr( $key ); ?>" class="perfcron-week-section" aria-busy="true" aria-labelledby="perfcron-week-<?php echo esc_attr( $key ); ?>-heading">
				<h2 id="perfcron-week-<?php echo esc_attr( $key ); ?>-heading"><?php echo esc_html( $heading ); ?></h2>
				<div class="perfcron-week-body" role="status" aria-live="polite"><span class="spinner is-active perfcron-week-spinner"></span> <?php esc_html_e( 'Loading', 'performant-cron-manager' ); ?></div>
			</section>
		<?php endforeach; ?>
		</div>
		<noscript><p><?php esc_html_e( 'This screen needs JavaScript to show the week.', 'performant-cron-manager' ); ?></p></noscript>
		<?php
	}

	/**
	 * Sentences the script shows. %d and %s are filled in by the script.
	 *
	 * @return array<string, string>
	 */
	private function text(): array {
		return array(
			'today'           => __( 'Today', 'performant-cron-manager' ),
			'tomorrow'        => __( 'Tomorrow', 'performant-cron-manager' ),
			'overdue'         => __( 'Overdue', 'performant-cron-manager' ),
			'paused'          => __( 'Paused', 'performant-cron-manager' ),
			'failed'          => __( 'Failed', 'performant-cron-manager' ),
			'failedOnce'      => __( 'Failed 1 time', 'performant-cron-manager' ),
			/* translators: %s: number of failed runs, 2 or more. */
			'failedTimes'     => __( 'Failed %s times', 'performant-cron-manager' ),
			/* translators: 1: number of runs, 2: hook name. */
			'more'            => __( 'and %1$s more %2$s', 'performant-cron-manager' ),
			'viewInLog'       => __( 'View in Log', 'performant-cron-manager' ),
			'emptyUpcoming'   => __( 'No events are due in the next 7 days.', 'performant-cron-manager' ),
			'emptyFailures'   => __( 'No runs failed in the last 7 days.', 'performant-cron-manager' ),
			'repair'          => __( 'Repair', 'performant-cron-manager' ),
			'repairing'       => __( 'Repairing the run log table…', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'repairFailed'    => __( 'Could not repair the run log: %s', 'performant-cron-manager' ),
			'error'           => __( "Couldn't load the week. Reload the page.", 'performant-cron-manager' ),
			/* translators: %s: HTTP status code. */
			'status'          => __( '(HTTP %s)', 'performant-cron-manager' ),
			'copyDiagnostics' => AdminScreens::diagnostics_text(),
		);
	}
}
