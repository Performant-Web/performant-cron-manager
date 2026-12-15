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
 * GET /as/summary and the past-due and failed lists from GET /as/actions. Clean-up comes later (#58).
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
			'path'           => '/performant-cron/v1/as/summary',
			'diagnosticsUrl' => AdminScreens::diagnostics_url(),
			'statuses'       => $this->statuses(),
			'text'           => $this->text() + array( 'copyDiagnostics' => AdminScreens::diagnostics_text() ),
			'lists'          => array(
				'past-due' => $this->list_data( __( 'Loading the past-due actions…', 'performant-cron-manager' ), __( 'No past-due actions.', 'performant-cron-manager' ) ),
				'failed'   => $this->list_data( __( 'Loading the failed actions…', 'performant-cron-manager' ), __( 'No failed actions.', 'performant-cron-manager' ) ),
			),
		);
	}

	/**
	 * What one list needs (assets/table.js): the route and its sentences.
	 *
	 * @param string $loading    Loading sentence.
	 * @param string $empty_text Sentence for an empty list.
	 * @return array<string, mixed>
	 */
	private function list_data( string $loading, string $empty_text ): array {
		return array(
			'path'           => '/performant-cron/v1/as/actions',
			'diagnosticsUrl' => AdminScreens::diagnostics_url(),
			'perPage'        => ActionSchedulerAdapter::PER_PAGE,
			'text'           => array(
				'loading'      => $loading,
				'empty'        => $empty_text,
				/* translators: %s: error message from the server. */
				'error'        => __( 'Could not load the actions: %s', 'performant-cron-manager' ),
				'unavailable'  => __( 'Action Scheduler is not loaded on this site.', 'performant-cron-manager' ),
				'retry'        => __( 'Try again', 'performant-cron-manager' ),
				'noMatch'      => __( 'No actions match these filters.', 'performant-cron-manager' ),
				'one'          => __( '1 action', 'performant-cron-manager' ),
				/* translators: %s: number of actions, 2 or more, already formatted. */
				'count'        => __( '%s actions', 'performant-cron-manager' ),
				'previous'     => __( 'Previous page', 'performant-cron-manager' ),
				'next'         => __( 'Next page', 'performant-cron-manager' ),
				/* translators: 1: current page, 2: number of pages. */
				'pageOf'       => __( 'Page %1$d of %2$d', 'performant-cron-manager' ),
				'none'         => __( 'None', 'performant-cron-manager' ),
				'notScheduled' => __( 'Not scheduled', 'performant-cron-manager' ),
			) + array( 'copyDiagnostics' => AdminScreens::diagnostics_text() ),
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
		<?php
		$this->render_list( 'past-due', __( 'Past-due actions', 'performant-cron-manager' ), false );
		$this->render_list( 'failed', __( 'Failed actions', 'performant-cron-manager' ), true );
		?>
		<noscript><p><?php esc_html_e( 'This screen needs JavaScript to show the counts and lists.', 'performant-cron-manager' ); ?></p></noscript>
		<?php
	}

	/**
	 * Print one list: exact group and hook filters, the table shell, a live region and the pager.
	 * The hidden `status` field tells GET /as/actions which list it is.
	 *
	 * @param string $name     `past-due` or `failed`.
	 * @param string $title    Heading.
	 * @param bool   $with_log Add the last log message column.
	 */
	private function render_list( string $name, string $title, bool $with_log ): void {
		$id      = 'perfcron-as-' . $name;
		$columns = array(
			__( 'Scheduled', 'performant-cron-manager' ),
			__( 'Hook', 'performant-cron-manager' ),
			__( 'Group', 'performant-cron-manager' ),
			__( 'Arguments', 'performant-cron-manager' ),
		);
		if ( $with_log ) {
			$columns[] = __( 'Last log message', 'performant-cron-manager' );
		}
		/* translators: %s: list heading, such as "Failed actions". */
		$pages = sprintf( __( '%s pages', 'performant-cron-manager' ), $title );
		?>
		<h3 id="<?php echo esc_attr( $id ); ?>-title"><?php echo esc_html( $title ); ?></h3>
		<form id="<?php echo esc_attr( $id ); ?>-filters" class="perfcron-filters" role="search" aria-labelledby="<?php echo esc_attr( $id ); ?>-title">
			<input type="hidden" name="status" value="<?php echo esc_attr( $name ); ?>">
			<label for="<?php echo esc_attr( $id ); ?>-group"><?php esc_html_e( 'Group', 'performant-cron-manager' ); ?></label>
			<input type="text" id="<?php echo esc_attr( $id ); ?>-group" name="group">
			<label for="<?php echo esc_attr( $id ); ?>-hook"><?php esc_html_e( 'Hook', 'performant-cron-manager' ); ?></label>
			<input type="text" id="<?php echo esc_attr( $id ); ?>-hook" name="hook">
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'performant-cron-manager' ); ?></button>
		</form>
		<p id="<?php echo esc_attr( $id ); ?>-state" class="perfcron-state" role="status" aria-live="polite"></p>
		<table id="<?php echo esc_attr( $id ); ?>" class="widefat striped perfcron-table perfcron-as-list" data-list="<?php echo esc_attr( $name ); ?>">
			<caption class="screen-reader-text"><?php echo esc_html( $title ); ?></caption>
			<thead><tr>
			<?php foreach ( $columns as $column ) : ?>
				<th scope="col"><?php echo esc_html( $column ); ?></th>
			<?php endforeach; ?>
			</tr></thead>
			<tbody></tbody>
		</table>
		<nav id="<?php echo esc_attr( $id ); ?>-pager" class="perfcron-pager" aria-label="<?php echo esc_attr( $pages ); ?>" hidden></nav>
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
