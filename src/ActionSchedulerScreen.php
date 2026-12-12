<?php
/**
 * The Action Scheduler tab of the admin screens (SPEC §8 F5, §9 component 12 `AdminScreens`).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Tools → Cron Manager → Action Scheduler. AdminScreens owns the menu and the tabs, and lists
 * this tab only when Action Scheduler is loaded; assets/as.js fills the counts from
 * GET /as/summary, with loading and error states. The lists and clean-up come later (#58).
 */
final class ActionSchedulerScreen {

	public const SCRIPT = 'perfcron-as';

	/**
	 * Create the tab.
	 *
	 * @param ActionSchedulerAdapter $adapter Detects Action Scheduler (no query).
	 */
	public function __construct( private ActionSchedulerAdapter $adapter ) {}

	/**
	 * Whether the tab is shown: only when Action Scheduler is loaded (SPEC F5).
	 */
	public function is_available(): bool {
		return $this->adapter->is_available();
	}

	/**
	 * What the script needs: the route, status labels and translated text.
	 *
	 * @return array<string, mixed>
	 */
	public function screen_data(): array {
		return array(
			'path'     => '/performant-cron/v1/as/summary',
			'statuses' => $this->statuses(),
			'text'     => $this->text(),
		);
	}

	/**
	 * Print the tab: the counts table shell and a live region for its states.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<h2><?php esc_html_e( 'Action Scheduler', 'performant-cron-manager' ); ?></h2>
		<p id="perfcron-as-state" class="perfcron-state" role="status" aria-live="polite"></p>
		<table id="perfcron-as" class="widefat striped perfcron-table perfcron-as">
			<caption class="screen-reader-text"><?php esc_html_e( 'Actions by status', 'performant-cron-manager' ); ?></caption>
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Status', 'performant-cron-manager' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Actions', 'performant-cron-manager' ); ?></th>
			</tr></thead>
			<tbody></tbody>
		</table>
		<noscript><p><?php esc_html_e( 'This screen needs JavaScript to show the counts.', 'performant-cron-manager' ); ?></p></noscript>
		<?php
	}

	/**
	 * Status labels, keyed and ordered as GET /as/summary returns them.
	 *
	 * @return array<string, string>
	 */
	private function statuses(): array {
		return array(
			'pending'     => __( 'Pending', 'performant-cron-manager' ),
			'in-progress' => __( 'In progress', 'performant-cron-manager' ),
			'complete'    => __( 'Complete', 'performant-cron-manager' ),
			'failed'      => __( 'Failed', 'performant-cron-manager' ),
			'canceled'    => __( 'Canceled', 'performant-cron-manager' ),
		);
	}

	/**
	 * Sentences the script shows. %s and %d are filled in by the script.
	 *
	 * @return array<string, string>
	 */
	private function text(): array {
		return array(
			'loading'     => __( 'Loading the counts…', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'error'       => __( 'Could not load the counts: %s', 'performant-cron-manager' ),
			// The tab was listed, so Action Scheduler went away after the page loaded.
			'unavailable' => __( 'Action Scheduler is not loaded on this site.', 'performant-cron-manager' ),
			'retry'       => __( 'Try again', 'performant-cron-manager' ),
			'loaded'      => __( 'Counts loaded.', 'performant-cron-manager' ),
			'pastDue'     => __( 'Past due', 'performant-cron-manager' ),
			/* translators: %d: number of minutes. */
			'pastDueHelp' => __( 'Pending, and due more than %d minutes ago.', 'performant-cron-manager' ),
		);
	}
}
