<?php
/**
 * The Log view of Tools → Cron Manager (SPEC §8 F6, §9 component 12b): markup and script data.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * The run log table. AdminScreens switches to it with ?view=log; assets/log.js fills the table from GET /log.
 * Kept apart from AdminScreens so each file stays small.
 */
final class LogScreen {

	public const SCRIPT = 'perfcron-log';

	/**
	 * What the script needs: the route, the status labels and the sentences it shows.
	 *
	 * @return array<string, mixed>
	 */
	public static function screen_data(): array {
		return array(
			'path'     => '/performant-cron/v1/log',
			'perPage'  => 50,
			'statuses' => array(
				'ok'     => __( 'OK', 'performant-cron-manager' ),
				'failed' => __( 'Failed', 'performant-cron-manager' ),
			),
			'text'     => self::text(),
		);
	}

	/**
	 * Print the Log view: filters, the table shell and a live region for its states.
	 */
	public static function render(): void {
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
		<form id="perfcron-log-filters" class="perfcron-filters" role="search">
			<label for="perfcron-log-hook"><?php esc_html_e( 'Hook (exact name)', 'performant-cron-manager' ); ?></label>
			<input type="search" id="perfcron-log-hook" name="hook" />
			<label for="perfcron-log-status"><?php esc_html_e( 'Status', 'performant-cron-manager' ); ?></label>
			<select id="perfcron-log-status" name="status">
				<option value=""><?php esc_html_e( 'All', 'performant-cron-manager' ); ?></option>
				<option value="ok"><?php esc_html_e( 'OK', 'performant-cron-manager' ); ?></option>
				<option value="failed"><?php esc_html_e( 'Failed', 'performant-cron-manager' ); ?></option>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'performant-cron-manager' ); ?></button>
		</form>
		<p id="perfcron-log-state" class="perfcron-state" role="status" aria-live="polite"></p>
		<table id="perfcron-log" class="widefat striped perfcron-events perfcron-log">
			<thead><tr>
			<?php foreach ( $columns as $column ) : ?>
				<th scope="col"><?php echo esc_html( $column ); ?></th>
			<?php endforeach; ?>
			</tr></thead>
			<tbody></tbody>
		</table>
		<nav id="perfcron-log-pager" class="perfcron-pager" aria-label="<?php esc_attr_e( 'Run log pages', 'performant-cron-manager' ); ?>" hidden></nav>
		<noscript><p><?php esc_html_e( 'This screen needs JavaScript to show the run log.', 'performant-cron-manager' ); ?></p></noscript>
		<?php
	}

	/**
	 * Sentences the script shows. %d and %s are filled in by the script.
	 *
	 * @return array<string, string>
	 */
	private static function text(): array {
		return array(
			'loading'  => __( 'Loading runs…', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'error'    => __( 'Could not load the run log: %s', 'performant-cron-manager' ),
			'retry'    => __( 'Try again', 'performant-cron-manager' ),
			'empty'    => __( 'No runs have been logged yet.', 'performant-cron-manager' ),
			'noMatch'  => __( 'No runs match these filters.', 'performant-cron-manager' ),
			'oneRun'   => __( '1 run', 'performant-cron-manager' ),
			/* translators: %d: number of runs, 2 or more. */
			'count'    => __( '%d runs', 'performant-cron-manager' ),
			/* translators: %d: duration in milliseconds. */
			'duration' => __( '%d ms', 'performant-cron-manager' ),
			/* translators: %d: peak memory in kilobytes. */
			'memory'   => __( '%d KB', 'performant-cron-manager' ),
			'previous' => __( 'Previous page', 'performant-cron-manager' ),
			'next'     => __( 'Next page', 'performant-cron-manager' ),
			/* translators: 1: current page, 2: number of pages. */
			'pageOf'   => __( 'Page %1$d of %2$d', 'performant-cron-manager' ),
		);
	}
}
