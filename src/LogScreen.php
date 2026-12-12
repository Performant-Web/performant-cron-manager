<?php
/**
 * The Log view of the Tools → Cron Manager screen (SPEC §8 F6, §9 component 12).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * The run log's markup and the labels assets/log.js needs. AdminScreens switches to it with ?view=log.
 */
final class LogScreen {

	/**
	 * What the Log script needs: the route, status labels and translated text.
	 *
	 * @return array<string, mixed>
	 */
	public function data(): array {
		return array(
			'path'     => '/performant-cron/v1/log',
			'perPage'  => 50,
			'statuses' => $this->statuses(),
			'text'     => $this->text(),
		);
	}

	/**
	 * Print the Log view (F6): the same shell as Events, filled from GET /log.
	 *
	 * @param AdminScreens $screens The screens, for the shared table and select markup.
	 */
	public function render( AdminScreens $screens ): void {
		$columns = array(
			__( 'Time', 'performant-cron-manager' ),
			__( 'Hook', 'performant-cron-manager' ),
			__( 'Owner', 'performant-cron-manager' ),
			__( 'Duration', 'performant-cron-manager' ),
			__( 'Peak memory', 'performant-cron-manager' ),
			__( 'Status', 'performant-cron-manager' ),
			__( 'Error', 'performant-cron-manager' ),
		);
		?>
			<h2><?php esc_html_e( 'Log', 'performant-cron-manager' ); ?></h2>
			<form id="perfcron-log-filters" class="perfcron-filters" role="search">
				<label for="perfcron-log-hook"><?php esc_html_e( 'Hook', 'performant-cron-manager' ); ?></label>
				<input type="search" id="perfcron-log-hook" name="hook" />
				<?php $screens->select( 'perfcron-log-status', 'status', __( 'Status', 'performant-cron-manager' ), $this->statuses() ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'performant-cron-manager' ); ?></button>
			</form>
			<p id="perfcron-log-state" class="perfcron-state" role="status" aria-live="polite"></p>
			<?php $screens->table( 'perfcron-log', $columns ); ?>
			<nav id="perfcron-log-pager" class="perfcron-pager" aria-label="<?php esc_attr_e( 'Log pages', 'performant-cron-manager' ); ?>" hidden></nav>
			<noscript><p><?php esc_html_e( 'This screen needs JavaScript to show the log.', 'performant-cron-manager' ); ?></p></noscript>
		<?php
	}

	/**
	 * Run statuses, keyed as GET /log returns them.
	 *
	 * @return array<string, string>
	 */
	private function statuses(): array {
		return array(
			'ok'     => __( 'OK', 'performant-cron-manager' ),
			'failed' => __( 'Failed', 'performant-cron-manager' ),
		);
	}

	/**
	 * Sentences the Log script shows. %d and %s are filled in by the script.
	 *
	 * @return array<string, string>
	 */
	private function text(): array {
		return array(
			'loading'     => __( 'Loading the log…', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'error'       => __( 'Could not load the log: %s', 'performant-cron-manager' ),
			'retry'       => __( 'Try again', 'performant-cron-manager' ),
			'empty'       => __( 'Nothing has been logged yet. Runs appear here after WordPress cron next runs.', 'performant-cron-manager' ),
			'noMatch'     => __( 'No runs match these filters.', 'performant-cron-manager' ),
			'unavailable' => __( 'Run log unavailable: table missing.', 'performant-cron-manager' ),
			'oneRun'      => __( '1 run', 'performant-cron-manager' ),
			/* translators: %d: number of runs, 2 or more. */
			'count'       => __( '%d runs', 'performant-cron-manager' ),
			'noError'     => __( 'None', 'performant-cron-manager' ),
			/* translators: %s: number of milliseconds. */
			'ms'          => __( '%s ms', 'performant-cron-manager' ),
			/* translators: %s: number of seconds. */
			'seconds'     => __( '%s s', 'performant-cron-manager' ),
			/* translators: %s: number of kilobytes. */
			'kb'          => __( '%s KB', 'performant-cron-manager' ),
			/* translators: %s: number of megabytes. */
			'mb'          => __( '%s MB', 'performant-cron-manager' ),
			'previous'    => __( 'Previous page', 'performant-cron-manager' ),
			'next'        => __( 'Next page', 'performant-cron-manager' ),
			/* translators: 1: current page, 2: number of pages. */
			'pageOf'      => __( 'Page %1$d of %2$d', 'performant-cron-manager' ),
		);
	}
}
