<?php
/**
 * The Log tab of the admin screens (SPEC §8 F6, §9 component 12): the run log's filters, columns and text.
 * AdminScreens prints the tabs and the table shell; assets/log.js fills the table from GET /log.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Labels and form for the Log tab.
 */
final class LogScreen {

	/**
	 * Print the filters: hook (part of a name) and status.
	 */
	public function print_filters(): void {
		?>
		<h2><?php esc_html_e( 'Run log', 'performant-cron-manager' ); ?></h2>
		<form id="perfcron-filters" class="perfcron-filters" role="search">
			<label for="perfcron-log-hook"><?php esc_html_e( 'Hook', 'performant-cron-manager' ); ?></label>
			<input type="search" id="perfcron-log-hook" name="hook" maxlength="191" />
			<label for="perfcron-log-status"><?php esc_html_e( 'Status', 'performant-cron-manager' ); ?></label>
			<select id="perfcron-log-status" name="status">
				<option value=""><?php esc_html_e( 'All', 'performant-cron-manager' ); ?></option>
				<?php foreach ( $this->statuses() as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'performant-cron-manager' ); ?></button>
		</form>
		<p id="perfcron-log-state" class="perfcron-state" role="status" aria-live="polite"></p>
		<?php
	}

	/**
	 * Column headings, in the order assets/log.js fills them.
	 *
	 * @return string[]
	 */
	public function columns(): array {
		return array(
			__( 'Time', 'performant-cron-manager' ),
			__( 'Hook', 'performant-cron-manager' ),
			__( 'Owner', 'performant-cron-manager' ),
			__( 'Duration', 'performant-cron-manager' ),
			__( 'Peak memory', 'performant-cron-manager' ),
			__( 'Status', 'performant-cron-manager' ),
			__( 'Error', 'performant-cron-manager' ),
		);
	}

	/**
	 * What the script needs: the route, page size, status labels and translated text.
	 * %d and %s in the text are filled in by the script.
	 *
	 * @return array<string, mixed>
	 */
	public function data(): array {
		return array(
			'path'     => '/performant-cron/v1/log',
			'perPage'  => 50,
			'statuses' => $this->statuses(),
			'text'     => array(
				'loading'     => __( 'Loading the run log…', 'performant-cron-manager' ),
				/* translators: %s: error message from the server. */
				'error'       => __( 'Could not load the run log: %s', 'performant-cron-manager' ),
				'retry'       => __( 'Try again', 'performant-cron-manager' ),
				'empty'       => __( 'Nothing has run yet. Runs appear here after WordPress cron has run a hook.', 'performant-cron-manager' ),
				'noMatch'     => __( 'No runs match these filters.', 'performant-cron-manager' ),
				'unavailable' => __( 'Run log unavailable: table missing.', 'performant-cron-manager' ),
				'oneRun'      => __( '1 run', 'performant-cron-manager' ),
				/* translators: %d: number of runs, 2 or more. */
				'count'       => __( '%d runs', 'performant-cron-manager' ),
				/* translators: %d: milliseconds. */
				'ms'          => __( '%d ms', 'performant-cron-manager' ),
				/* translators: %s: seconds, such as 1.5. */
				'seconds'     => __( '%s s', 'performant-cron-manager' ),
				/* translators: %d: kilobytes. */
				'kb'          => __( '%d KB', 'performant-cron-manager' ),
				/* translators: %s: megabytes, such as 12.3. */
				'mb'          => __( '%s MB', 'performant-cron-manager' ),
				'noError'     => __( 'None', 'performant-cron-manager' ),
				'previous'    => __( 'Previous page', 'performant-cron-manager' ),
				'next'        => __( 'Next page', 'performant-cron-manager' ),
				/* translators: 1: current page, 2: number of pages. */
				'pageOf'      => __( 'Page %1$d of %2$d', 'performant-cron-manager' ),
			),
		);
	}

	/**
	 * Run status labels, keyed as GET /log returns them.
	 *
	 * @return array<string, string>
	 */
	public function statuses(): array {
		return array(
			'ok'      => __( 'OK', 'performant-cron-manager' ),
			'failed'  => __( 'Failed', 'performant-cron-manager' ),
			'skipped' => __( 'Skipped', 'performant-cron-manager' ),
		);
	}
}
