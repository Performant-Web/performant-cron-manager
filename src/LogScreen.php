<?php
/**
 * The Log tab of Tools → Cron Manager (SPEC §8 F6, §9 component 12): the markup and the strings for assets/log.js.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * The run log table: filters for hook and status, paging, and the states the script shows.
 */
final class LogScreen {

	public const SCRIPT = 'perfcron-log';

	// Same page size as the Events tab (SPEC §10: a page must stay cheap to build).
	private const PER_PAGE = 50;

	/**
	 * What the script needs: the route, the page size, status labels and sentences.
	 *
	 * @return array<string, mixed>
	 */
	public function screen_data(): array {
		return array(
			'path'     => '/performant-cron/v1/log',
			'perPage'  => self::PER_PAGE,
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
		?>
		<h2><?php esc_html_e( 'Run log', 'performant-cron-manager' ); ?></h2>
		<form id="perfcron-log-filters" class="perfcron-filters" role="search">
			<label for="perfcron-log-hook"><?php esc_html_e( 'Hook', 'performant-cron-manager' ); ?></label>
			<input type="text" id="perfcron-log-hook" name="hook" class="regular-text" autocomplete="off" />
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
		<table id="perfcron-log" class="widefat striped perfcron-events perfcron-log">
			<thead><tr>
			<?php foreach ( $columns as $column ) : ?>
				<th scope="col"><?php echo esc_html( $column ); ?></th>
			<?php endforeach; ?>
			</tr></thead>
			<tbody></tbody>
		</table>
		<nav id="perfcron-log-pager" class="perfcron-pager" aria-label="<?php esc_attr_e( 'Log pages', 'performant-cron-manager' ); ?>" hidden></nav>
		<noscript><p><?php esc_html_e( 'This screen needs JavaScript to list the run log.', 'performant-cron-manager' ); ?></p></noscript>
		<?php
	}

	/**
	 * Status labels, keyed as the run log stores them.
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
	 * Sentences the script shows. %d and %s are filled in by the script.
	 *
	 * @return array<string, string>
	 */
	private function text(): array {
		return array(
			'loading'      => __( 'Loading runs…', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'error'        => __( 'Could not load the run log: %s', 'performant-cron-manager' ),
			'retry'        => __( 'Try again', 'performant-cron-manager' ),
			'empty'        => __( 'No cron runs are recorded yet.', 'performant-cron-manager' ),
			'noMatch'      => __( 'No runs match these filters.', 'performant-cron-manager' ),
			'oneRun'       => __( '1 run', 'performant-cron-manager' ),
			/* translators: %d: number of runs, 2 or more. */
			'count'        => __( '%d runs', 'performant-cron-manager' ),
			'none'         => __( 'None', 'performant-cron-manager' ),
			/* translators: %d: duration in milliseconds. */
			'milliseconds' => __( '%d ms', 'performant-cron-manager' ),
			/* translators: %s: duration in seconds with one decimal place. */
			'seconds'      => __( '%s s', 'performant-cron-manager' ),
			/* translators: %s: memory in megabytes with one decimal place. */
			'megabytes'    => __( '%s MB', 'performant-cron-manager' ),
			'previous'     => __( 'Previous page', 'performant-cron-manager' ),
			'next'         => __( 'Next page', 'performant-cron-manager' ),
			/* translators: 1: current page, 2: number of pages. */
			'pageOf'       => __( 'Page %1$d of %2$d', 'performant-cron-manager' ),
		);
	}
}
