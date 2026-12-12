<?php
/**
 * The Log tab of Tools → Cron Manager (SPEC §8 F6, §9 component 12, AdminScreens).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\RunLog\RunLog;

/**
 * Recent runs from the run log, newest first. The table is filled by assets/log.js from GET /log,
 * so it has loading, empty and error states, like the Events tab.
 */
final class LogScreen {

	public const SCRIPT = 'perfcron-log';

	/**
	 * Create the tab.
	 *
	 * @param RunLog $log Run log, for the hook filter's choices.
	 */
	public function __construct( private RunLog $log ) {}

	/**
	 * Load the tab's script. AdminScreens has already checked it is our screen and loaded the style.
	 *
	 * @param string $base URL of the assets folder, with a trailing slash.
	 */
	public function enqueue( string $base ): void {
		wp_enqueue_script( self::SCRIPT, $base . 'log.js', array( 'wp-api-fetch' ), PERFCRON_VERSION, true );
		wp_add_inline_script( self::SCRIPT, 'window.perfcronLog = ' . wp_json_encode( $this->screen_data() ) . ';', 'before' );
	}

	/**
	 * What the script needs: the route, page size and translated labels.
	 *
	 * @return array<string, mixed>
	 */
	public function screen_data(): array {
		return array(
			'path'     => '/performant-cron/v1/log',
			'perPage'  => 50,
			'statuses' => $this->statuses(),
			'text'     => $this->text(),
		);
	}

	/**
	 * Print the Log tab: filters, the table shell and a live region for its states.
	 */
	public function render(): void {
		$columns = array(
			__( 'Time', 'performant-cron-manager' ),
			__( 'Hook', 'performant-cron-manager' ),
			__( 'Owner', 'performant-cron-manager' ),
			__( 'Duration', 'performant-cron-manager' ),
			__( 'Peak memory', 'performant-cron-manager' ),
			__( 'Status', 'performant-cron-manager' ),
			__( 'Error', 'performant-cron-manager' ),
		);
		$hooks   = $this->log->hooks();
		?>
			<h2><?php esc_html_e( 'Log', 'performant-cron-manager' ); ?></h2>
			<form id="perfcron-log-filters" class="perfcron-filters" role="search">
				<?php AdminScreens::select( 'perfcron-log-hook', 'hook', __( 'Hook', 'performant-cron-manager' ), array_combine( $hooks, $hooks ) ); ?>
				<?php AdminScreens::select( 'perfcron-log-status', 'status', __( 'Status', 'performant-cron-manager' ), $this->statuses() ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Refresh', 'performant-cron-manager' ); ?></button>
			</form>
			<p id="perfcron-log-state" class="perfcron-state" role="status" aria-live="polite"></p>
			<table id="perfcron-log" class="widefat striped perfcron-events">
				<thead><tr>
				<?php foreach ( $columns as $column ) : ?>
					<th scope="col"><?php echo esc_html( $column ); ?></th>
				<?php endforeach; ?>
				</tr></thead>
				<tbody></tbody>
			</table>
			<nav id="perfcron-log-pager" class="perfcron-pager" aria-label="<?php esc_attr_e( 'Log pages', 'performant-cron-manager' ); ?>" hidden></nav>
			<noscript><p><?php esc_html_e( 'This screen needs JavaScript to list runs.', 'performant-cron-manager' ); ?></p></noscript>
		<?php
	}

	/**
	 * Status labels, keyed as GET /log returns them.
	 *
	 * @return array<string, string>
	 */
	private function statuses(): array {
		return array(
			'ok'      => __( 'Succeeded', 'performant-cron-manager' ),
			'failed'  => __( 'Failed', 'performant-cron-manager' ),
			'skipped' => __( 'Skipped (paused)', 'performant-cron-manager' ),
		);
	}

	/**
	 * Sentences the script shows. %d and %s are filled in by the script.
	 *
	 * @return array<string, string>
	 */
	private function text(): array {
		return array(
			'loading'  => __( 'Loading the log…', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'error'    => __( 'Could not load the log: %s', 'performant-cron-manager' ),
			'retry'    => __( 'Try again', 'performant-cron-manager' ),
			'empty'    => __( 'No runs logged yet. Runs appear here after the next cron request.', 'performant-cron-manager' ),
			'noMatch'  => __( 'No runs match these filters.', 'performant-cron-manager' ),
			'oneRun'   => __( '1 run', 'performant-cron-manager' ),
			/* translators: %d: number of runs, 2 or more. */
			'count'    => __( '%d runs', 'performant-cron-manager' ),
			'noError'  => __( 'None', 'performant-cron-manager' ),
			'previous' => __( 'Previous page', 'performant-cron-manager' ),
			'next'     => __( 'Next page', 'performant-cron-manager' ),
			/* translators: 1: current page, 2: number of pages. */
			'pageOf'   => __( 'Page %1$d of %2$d', 'performant-cron-manager' ),
		);
	}
}
