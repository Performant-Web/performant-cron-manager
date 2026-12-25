<?php
/**
 * The Log tab of the admin screens (SPEC §8 F6, §9 component 12 `AdminScreens`).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\RunLog\RunLog;

/**
 * Tools → Cron Manager → Log. AdminScreens owns the menu and the tabs; this prints the Log tab,
 * and assets/log.js fills its table from GET /log, with loading, empty and error states.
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
	 * What the script needs: the route, page size, status labels and translated text.
	 *
	 * @return array<string, mixed>
	 */
	public function screen_data(): array {
		return array(
			'path'           => '/performant-cron/v1/log',
			'repairPath'     => '/performant-cron/v1/log/repair',
			'diagnosticsUrl' => AdminScreens::diagnostics_url(),
			'perPage'        => 50,
			'statuses'       => self::statuses(),
			'text'           => $this->text() + array( 'copyDiagnostics' => AdminScreens::diagnostics_text() ),
		);
	}

	/**
	 * Print the Log tab: filters, the table shell, a live region and the pager.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// The hooks the log holds, exact: the route matches the hook column on its index.
		$hooks   = $this->log->hooks();
		$columns = array(
			__( 'Started', 'performant-cron-manager' ),
			__( 'Hook', 'performant-cron-manager' ),
			__( 'Owner', 'performant-cron-manager' ),
			__( 'Ran from', 'performant-cron-manager' ),
			__( 'Duration', 'performant-cron-manager' ),
			__( 'Peak memory', 'performant-cron-manager' ),
			__( 'Status', 'performant-cron-manager' ),
			__( 'Error', 'performant-cron-manager' ),
			__( 'Activity', 'performant-cron-manager' ),
		);
		?>
		<h2><?php esc_html_e( 'Log', 'performant-cron-manager' ); ?></h2>
		<form id="perfcron-log-filters" class="perfcron-filters" role="search">
			<?php AdminScreens::select( 'perfcron-log-hook', 'hook', __( 'Hook', 'performant-cron-manager' ), array_combine( $hooks, $hooks ) ); ?>
			<?php AdminScreens::select( 'perfcron-log-status', 'status', __( 'Status', 'performant-cron-manager' ), self::statuses() ); ?>
			<button type="submit" class="button"><?php esc_html_e( 'Refresh', 'performant-cron-manager' ); ?></button>
			<a id="perfcron-log-export" class="button" href="<?php echo esc_url( CsvExport::log_url() ); ?>"><?php esc_html_e( 'Export CSV', 'performant-cron-manager' ); ?></a>
		</form>
		<p id="perfcron-log-state" class="perfcron-state" role="status" aria-live="polite"></p>
		<table id="perfcron-log" class="widefat striped perfcron-table perfcron-log">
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
	 * What ran a log row, from its stored `context` (#230). A value we don't know is shown as stored.
	 *
	 * @param string $context Stored context.
	 */
	public static function context_label( string $context ): string {
		$run_now = __( 'Run now', 'performant-cron-manager' );
		$labels  = array(
			'cron'             => __( 'Cron', 'performant-cron-manager' ),
			'cli'              => __( 'WP-CLI', 'performant-cron-manager' ),
			'run_now_loopback' => $run_now,
			'run_now_inline'   => $run_now,
			'admin'            => __( 'Admin', 'performant-cron-manager' ),
			'as_cleanup'       => __( 'Clean-up', 'performant-cron-manager' ),
			'alert'            => __( 'Alert', 'performant-cron-manager' ),
		);
		return $labels[ $context ] ?? $context;
	}

	/**
	 * Status labels, keyed as GET /log returns them.
	 *
	 * @return array<string, string>
	 */
	public static function statuses(): array {
		return array(
			'ok'         => __( 'Succeeded', 'performant-cron-manager' ),
			'failed'     => __( 'Failed', 'performant-cron-manager' ),
			'no_handler' => __( 'No handler', 'performant-cron-manager' ),
			'skipped'    => __( 'Skipped (paused)', 'performant-cron-manager' ),
			'added'      => __( 'Added', 'performant-cron-manager' ),
			'deleted'    => __( 'Deleted', 'performant-cron-manager' ),
			'edited'     => __( 'Edited', 'performant-cron-manager' ),
			'paused'     => __( 'Paused', 'performant-cron-manager' ),
			'resumed'    => __( 'Resumed', 'performant-cron-manager' ),
		);
	}

	/**
	 * Sentences the script shows. %d and %s are filled in by the script.
	 *
	 * @return array<string, string>
	 */
	private function text(): array {
		return array(
			'loading'      => __( 'Loading the log…', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'error'        => __( 'Could not load the log: %s', 'performant-cron-manager' ),
			'unavailable'  => __( 'Run log unavailable: table missing.', 'performant-cron-manager' ),
			'repair'       => __( 'Repair', 'performant-cron-manager' ),
			'repairing'    => __( 'Repairing the run log table…', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'repairFailed' => __( 'Could not repair the run log: %s', 'performant-cron-manager' ),
			'retry'        => __( 'Try again', 'performant-cron-manager' ),
			'empty'        => __( 'No runs logged yet. Each time WP-Cron runs a due event, it appears here.', 'performant-cron-manager' ),
			'noMatch'      => __( 'No runs match these filters.', 'performant-cron-manager' ),
			'one'          => __( '1 run', 'performant-cron-manager' ),
			/* translators: %s: number of runs, 2 or more, already formatted. */
			'count'        => __( '%s runs', 'performant-cron-manager' ),
			// Rows without an owner or context (edits, rows from before #230); "Unknown" would claim we looked.
			'notRecorded'  => __( 'Not recorded', 'performant-cron-manager' ),
			'activity'     => __( 'Activity', 'performant-cron-manager' ),
			'noError'      => __( 'None', 'performant-cron-manager' ),
			'details'      => __( 'Details', 'performant-cron-manager' ),
			'previous'     => __( 'Previous page', 'performant-cron-manager' ),
			'next'         => __( 'Next page', 'performant-cron-manager' ),
			/* translators: 1: current page, 2: number of pages. */
			'pageOf'       => __( 'Page %1$d of %2$d', 'performant-cron-manager' ),
		);
	}
}
