<?php
/**
 * The Log screen (SPEC §8 F6, §9 component 12): one tab of Tools → Cron Manager, drawn by AdminScreens.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Markup and script data for the run log table. assets/log.js fills the table from GET /log.
 */
final class LogScreen {

	public const SCRIPT = 'perfcron-log';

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
	 * Print the Log screen: filters, the table shell and a live region for its states.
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
		<h2><?php esc_html_e( 'Log', 'performant-cron-manager' ); ?></h2>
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
		<table id="perfcron-log" class="widefat striped perfcron-events perfcron-log">
			<thead><tr>
			<?php foreach ( $columns as $column ) : ?>
				<th scope="col"><?php echo esc_html( $column ); ?></th>
			<?php endforeach; ?>
			</tr></thead>
			<tbody></tbody>
		</table>
		<nav id="perfcron-pager" class="perfcron-pager" aria-label="<?php esc_attr_e( 'Log pages', 'performant-cron-manager' ); ?>" hidden></nav>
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
			'loading'     => __( 'Loading the log…', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'error'       => __( 'Could not load the log: %s', 'performant-cron-manager' ),
			'retry'       => __( 'Try again', 'performant-cron-manager' ),
			'unavailable' => __( 'Run log unavailable: table missing.', 'performant-cron-manager' ),
			'empty'       => __( 'No runs are logged yet. Runs appear here after cron runs a hook.', 'performant-cron-manager' ),
			'noMatch'     => __( 'No runs match these filters.', 'performant-cron-manager' ),
			'oneRun'      => __( '1 run', 'performant-cron-manager' ),
			/* translators: %d: number of runs, 2 or more. */
			'count'       => __( '%d runs', 'performant-cron-manager' ),
			'noError'     => __( 'None', 'performant-cron-manager' ),
			'previous'    => __( 'Previous page', 'performant-cron-manager' ),
			'next'        => __( 'Next page', 'performant-cron-manager' ),
			/* translators: 1: current page, 2: number of pages. */
			'pageOf'      => __( 'Page %1$d of %2$d', 'performant-cron-manager' ),
		);
	}
}
