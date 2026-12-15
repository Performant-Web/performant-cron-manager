<?php
/**
 * The Overview tab of the admin screens (SPEC §8 F1, §9 component 12 `AdminScreens`).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Diagnosis\Diagnosis;

/**
 * Tools → Cron Manager → Overview: a green, amber or red header, the last cron run, past-due and
 * failure counts, and the top cause when red. Server-rendered, with no HTTP request: the loopback
 * spawn test belongs to the full diagnosis (decisions on #7), like `wp performant-cron status`.
 */
final class OverviewScreen {

	/**
	 * Create the tab.
	 *
	 * @param CronReader             $reader Cron array reader.
	 * @param OwnerResolver          $owners Owner resolver (overdue matches the Events screen's status).
	 * @param RunLog                 $log    Run log, for failures in the last 24 h.
	 * @param ActionSchedulerAdapter $queue  Action Scheduler, when a plugin bundles it.
	 */
	public function __construct(
		private CronReader $reader,
		private OwnerResolver $owners,
		private RunLog $log,
		private ActionSchedulerAdapter $queue
	) {}

	/**
	 * Everything the header shows. Counts are null when their source isn't there (no Action
	 * Scheduler, a missing run log table), so "unavailable" never reads as zero.
	 *
	 * @param int $now Current Unix time.
	 * @return array{level: string, headline: string, last_tick: int, top_cause: array<string, mixed>|null, cron_overdue: int, as_past_due: int|null, log_failures: int|null, as_failures: int|null, log_broken: array{at: int, during: string, error: string}|null}
	 */
	public function status( int $now ): array {
		$diagnosis = Diagnosis::for_site( false )->run();
		$last_tick = (int) get_option( TickRecorder::LAST_TICK_OPTION, 0 );
		$since     = $now - DAY_IN_SECONDS;
		$has_queue = $this->queue->is_available();

		$status = array(
			'level'        => 'green',
			'headline'     => $last_tick > 0
				/* translators: %s: time span such as "3 minutes". */
				? sprintf( __( 'Cron ran %s ago', 'performant-cron-manager' ), human_time_diff( $last_tick, $now ) )
				: __( 'No cron run has been recorded yet', 'performant-cron-manager' ),
			'last_tick'    => $last_tick,
			'top_cause'    => null,
			'cron_overdue' => count( $this->reader->matching( $this->owners, $now, 'overdue' ) ),
			'as_past_due'  => $has_queue ? $this->queue->past_due_count() : null,
			'log_failures' => $this->log->failures_since( $since ),
			'as_failures'  => $has_queue ? $this->queue->failed_since( $since ) : null,
		);
		// After the count: a failed read means the table is missing, and then a stored failure always applies.
		$status['log_broken'] = $this->log_broken( null === $status['log_failures'] );

		foreach ( $diagnosis['checks'] as $check ) {
			if ( 'fail' === $check['status'] ) {
				$status['top_cause'] = $check; // The first fail in registered order.
				break;
			}
		}
		$status['level'] = $this->level( $diagnosis['status'], $status );
		return $status;
	}

	/**
	 * The stored run-log failure while it still applies (SPEC §6.7): the table is missing, or no row
	 * was written after it (a later write means the log recovered).
	 *
	 * @param bool $table_missing Whether reading the log failed.
	 * @return array{at: int, during: string, error: string}|null
	 */
	private function log_broken( bool $table_missing ): ?array {
		$failure = $this->log->last_failure();
		if ( null === $failure || $table_missing ) {
			return $failure;
		}
		$newest = $this->log->recent( 1 )[0]['started_at'] ?? null;
		return null === $newest || $failure['at'] > (int) strtotime( $newest . ' UTC' ) ? $failure : null;
	}

	/**
	 * Red on any failed check; amber on anything else that needs a look; green otherwise.
	 * A missing or unwritable run log is amber, as in `wp performant-cron status`: cron itself still works.
	 *
	 * @param string               $worst  Worst diagnosis status.
	 * @param array<string, mixed> $status Counts from status().
	 */
	private function level( string $worst, array $status ): string {
		if ( 'fail' === $worst ) {
			return 'red';
		}
		$counts = array( $status['cron_overdue'], $status['as_past_due'], $status['log_failures'], $status['as_failures'] );
		if ( 'pass' !== $worst || null === $status['log_failures'] || null !== $status['log_broken'] || array_sum( array_map( 'intval', $counts ) ) > 0 ) {
			return 'amber';
		}
		return 'green';
	}

	/**
	 * Print the Overview tab.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$status = $this->status( time() );
		$labels = array(
			'green' => __( 'Healthy', 'performant-cron-manager' ),
			'amber' => __( 'Needs attention', 'performant-cron-manager' ),
			'red'   => __( 'Not working', 'performant-cron-manager' ),
		);
		?>
		<section class="perfcron-overview perfcron-overview-<?php echo esc_attr( $status['level'] ); ?>" aria-labelledby="perfcron-overview-title">
			<h2 id="perfcron-overview-title">
				<?php
				/* translators: %s: Healthy, Needs attention or Not working. */
				echo esc_html( sprintf( __( 'Cron status: %s', 'performant-cron-manager' ), $labels[ $status['level'] ] ) );
				?>
			</h2>
			<p class="perfcron-overview-headline">
				<?php echo esc_html( $status['headline'] ); ?>
				<?php if ( $status['last_tick'] > 0 ) : ?>
					<span class="perfcron-muted">(<time datetime="<?php echo esc_attr( gmdate( 'c', $status['last_tick'] ) ); ?>"><?php echo esc_html( (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $status['last_tick'] ) ); ?></time>)</span>
				<?php endif; ?>
			</p>
			<?php $this->render_cause( $status['top_cause'] ); ?>
			<?php $this->render_help( $status['level'] ); ?>
		</section>
		<?php
		$this->render_log_broken( $status['log_broken'] );
		$this->render_counts( $status );
	}

	/**
	 * Print the top cause and its fix, when red.
	 *
	 * @param array<string, mixed>|null $cause The first failed check.
	 */
	private function render_cause( ?array $cause ): void {
		if ( null === $cause ) {
			return;
		}
		printf( '<p class="perfcron-overview-cause"><strong>%1$s</strong> %2$s</p>', esc_html__( 'Cause:', 'performant-cron-manager' ), esc_html( (string) $cause['cause'] ) );
		printf( '<p class="perfcron-overview-fix"><strong>%1$s</strong> %2$s</p>', esc_html__( 'Fix:', 'performant-cron-manager' ), esc_html( (string) $cause['fix'] ) );
	}

	/**
	 * Print the Copy diagnostics link, when amber or red (#201). Green shows none: nothing to report.
	 *
	 * @param string $level green, amber or red.
	 */
	private function render_help( string $level ): void {
		if ( 'green' === $level ) {
			return;
		}
		printf(
			'<p class="perfcron-overview-help">%s</p>',
			sprintf(
				/* translators: %s: a link, "Copy diagnostics", to the Copy diagnostics section. */
				esc_html__( 'Need help? %s and paste them into a support request.', 'performant-cron-manager' ),
				sprintf( '<a href="%1$s">%2$s</a>', esc_url( AdminScreens::diagnostics_url() ), esc_html( AdminScreens::diagnostics_text() ) )
			)
		);
	}

	/**
	 * Print the run log's last failure in red, with the fix (SPEC §6.7).
	 *
	 * @param array{at: int, during: string, error: string}|null $failure From log_broken().
	 */
	private function render_log_broken( ?array $failure ): void {
		if ( null === $failure ) {
			return;
		}
		$when  = (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $failure['at'] );
		$error = '' !== $failure['error'] ? $failure['error'] : __( 'the database gave no error message', 'performant-cron-manager' );
		echo '<div class="notice notice-error inline perfcron-log-broken"><p>';
		/* translators: 1: date and time, 2: the database's error message. */
		echo esc_html( sprintf( __( 'The run log couldn\'t be written on %1$s: %2$s', 'performant-cron-manager' ), $when, $error ) );
		echo '</p><p>';
		printf(
			/* translators: %s: database table name. */
			esc_html__( 'Check that the database user can create and write to the %s table (ask your host if unsure), then deactivate and reactivate Cron Manager to create it again.', 'performant-cron-manager' ),
			'<code>' . esc_html( $this->log->table() ) . '</code>'
		);
		echo '</p></div>';
	}

	/**
	 * Print the past-due and failure counts, WP-Cron beside Action Scheduler.
	 *
	 * @param array<string, mixed> $status From status().
	 */
	private function render_counts( array $status ): void {
		$has_queue = null !== $status['as_past_due'];
		$rows      = array(
			array( __( 'WP-Cron events past due', 'performant-cron-manager' ), $status['cron_overdue'] ),
			$has_queue ? array( __( 'Action Scheduler actions past due', 'performant-cron-manager' ), $status['as_past_due'] ) : null,
			array( __( 'WP-Cron runs failed in the last 24 hours', 'performant-cron-manager' ), $status['log_failures'] ?? __( 'Run log unavailable: table missing', 'performant-cron-manager' ) ),
			$has_queue ? array( __( 'Action Scheduler actions failed in the last 24 hours', 'performant-cron-manager' ), $status['as_failures'] ) : null,
		);
		echo '<dl class="perfcron-counts">';
		foreach ( array_filter( $rows ) as list( $label, $value ) ) {
			printf(
				'<div><dt>%1$s</dt><dd>%2$s</dd></div>',
				esc_html( $label ),
				esc_html( is_int( $value ) ? number_format_i18n( $value ) : (string) $value )
			);
		}
		echo '</dl>';
	}
}
