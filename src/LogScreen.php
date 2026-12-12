<?php
/**
 * The Log screen (SPEC §8 F6, §9 component 12 AdminScreens): the run log, filled from GET /log.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\RunLog\RunLog;

/**
 * Tools → Cron Manager → Log. AdminScreens owns the menu, tabs and assets; this prints the Log
 * tab's filters and table shell, and gives assets/log.js its route and translated text.
 */
final class LogScreen {

	public const PER_PAGE = 50;

	/**
	 * Create the screen.
	 *
	 * @param RunLog $log Run log, for the hooks in the filter.
	 */
	public function __construct( private RunLog $log ) {}

	/**
	 * What the script needs: the route, page size and translated labels.
	 *
	 * @return array<string, mixed>
	 */
	public function screen_data(): array {
		return array(
			'path'     => '/performant-cron/v1/log',
			'perPage'  => self::PER_PAGE,
			'statuses' => $this->statuses(),
			'owners'   => array(
				'core'     => __( 'WordPress core', 'performant-cron-manager' ),
				'unknown'  => __( 'Unknown', 'performant-cron-manager' ),
				'orphaned' => __( 'Orphaned', 'performant-cron-manager' ),
			),
			'text'     => $this->text(),
		);
	}

	/**
	 * Print the Log screen: filters, the table shell and a live region for its states.
	 * One query (the logged hooks), on our own screen only (SPEC §6.4).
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
			</form>
			<p id="perfcron-log-state" class="perfcron-state" role="status" aria-live="polite"></p>
			<table id="perfcron-log" class="widefat striped perfcron-log">
				<thead><tr>
				<?php foreach ( $columns as $column ) : ?>
					<th scope="col"><?php echo esc_html( $column ); ?></th>
				<?php endforeach; ?>
				</tr></thead>
				<tbody></tbody>
			</table>
			<nav id="perfcron-log-pager" class="perfcron-pager" aria-label="<?php esc_attr_e( 'Log pages', 'performant-cron-manager' ); ?>" hidden></nav>
			<noscript><p><?php esc_html_e( 'This screen needs JavaScript to show the log.', 'performant-cron-manager' ); ?></p></noscript>
		<?php
	}

	/**
	 * Status labels, keyed as the run log stores them (RestController::LOG_STATUSES).
	 *
	 * @return array<string, string>
	 */
	private function statuses(): array {
		return array(
			'ok'     => __( 'Completed', 'performant-cron-manager' ),
			'failed' => __( 'Failed', 'performant-cron-manager' ),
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
			'empty'    => __( 'No runs are logged yet. Hooks appear here after cron next runs them.', 'performant-cron-manager' ),
			'noMatch'  => __( 'No runs match these filters.', 'performant-cron-manager' ),
			'oneRun'   => __( '1 run', 'performant-cron-manager' ),
			/* translators: %d: number of runs, 2 or more. */
			'count'    => __( '%d runs', 'performant-cron-manager' ),
			/* translators: %s: a number of milliseconds, such as "12". */
			'ms'       => __( '%s ms', 'performant-cron-manager' ),
			/* translators: %s: a number of seconds, such as "1.5". */
			'seconds'  => __( '%s s', 'performant-cron-manager' ),
			/* translators: %s: a number of megabytes, such as "40.5". */
			'mb'       => __( '%s MB', 'performant-cron-manager' ),
			'noError'  => __( 'None', 'performant-cron-manager' ),
			'previous' => __( 'Previous page', 'performant-cron-manager' ),
			'next'     => __( 'Next page', 'performant-cron-manager' ),
			/* translators: 1: current page, 2: number of pages. */
			'pageOf'   => __( 'Page %1$d of %2$d', 'performant-cron-manager' ),
		);
	}
}
