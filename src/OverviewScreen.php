<?php
/**
 * The Overview tab of the admin screens (SPEC §8 F1, §9 component 12 `AdminScreens`).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Diagnosis\Diagnosis;
use Performant\CronManager\Diagnosis\Guides;

/**
 * Tools → Cron Manager → Overview: a green, amber or red header, the last cron run, past-due and
 * failure counts, and the top cause when red. Server-rendered, with no HTTP request: the loopback
 * spawn test belongs to the full diagnosis (decisions on #7), like `wp performant-cron status`.
 */
final class OverviewScreen {

	public const REPAIR_SCRIPT = 'perfcron-overview-repair';

	/**
	 * Create the tab.
	 *
	 * @param CronReader             $reader Cron array reader.
	 * @param OwnerResolver          $owners Owner resolver (overdue matches the Events screen's status).
	 * @param RunLog                 $log    Run log, for failures in the last 24 h.
	 * @param ActionSchedulerAdapter $queue  Action Scheduler, when a plugin bundles it.
	 * @param AlertOffer|null        $offer  F8's one-time offer of the cron-stopped email.
	 */
	public function __construct(
		private CronReader $reader,
		private OwnerResolver $owners,
		private RunLog $log,
		private ActionSchedulerAdapter $queue,
		private ?AlertOffer $offer = null
	) {}

	/**
	 * Everything the header shows. Counts are null when their source isn't there (no Action
	 * Scheduler, a missing run log table), so "unavailable" never reads as zero.
	 *
	 * @param int $now Current Unix time.
	 * @return array{level: string, headline: string, last_tick: int, top_cause: array<string, mixed>|null, cron_overdue: int, as_past_due: int|null, log_failures: int|null, as_failures: int|null, log_broken: array{at: int, during: string, error: string}|null, reasons: array<int, array{text: string, fix: string|null, command: string|null}>}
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
		$status['level']   = $this->level( $diagnosis['status'], $status );
		$status['reasons'] = 'amber' === $status['level'] ? $this->reasons( $diagnosis['checks'], $status ) : array();
		return $status;
	}

	/**
	 * Why the level is amber, one line each (#234): every `warn` or `error` check with its cause and
	 * fix, then each non-zero count, then a missing run log.
	 *
	 * @param array<int, array<string, mixed>> $checks Diagnosis checks, in registered order.
	 * @param array<string, mixed>             $status Counts from status().
	 * @return array<int, array{text: string, fix: string|null, command: string|null}>
	 */
	private function reasons( array $checks, array $status ): array {
		$reasons = array();
		foreach ( $checks as $check ) {
			if ( in_array( $check['status'], array( 'warn', 'error' ), true ) ) {
				$reasons[] = array(
					'text'    => (string) $check['cause'],
					'fix'     => '' !== (string) ( $check['fix'] ?? '' ) ? (string) $check['fix'] : null,
					'command' => is_string( $check['command'] ?? null ) ? $check['command'] : null,
				);
			}
		}
		foreach ( $this->count_rows( $status ) as $row ) {
			if ( is_int( $row['value'] ) && $row['value'] > 0 ) {
				$reasons[] = array(
					'text'    => sprintf( $row['reason'], number_format_i18n( $row['value'] ) ),
					'fix'     => null,
					'command' => null,
				);
			}
		}
		if ( null === $status['log_failures'] ) {
			$reasons[] = array(
				'text'    => __( 'Run log unavailable: table missing', 'performant-cron-manager' ),
				'fix'     => null,
				'command' => null,
			);
		}
		return $reasons;
	}

	/**
	 * The counts the Overview shows, each with its label, its amber reason, and the view behind it.
	 * Action Scheduler's rows are left out when it isn't there.
	 *
	 * @param array<string, mixed> $status From status().
	 * @return array<int, array{label: string, value: int|null, reason: string, url: string}>
	 */
	private function count_rows( array $status ): array {
		$has_queue = null !== $status['as_past_due'];
		$base      = 'tools.php?page=' . AdminScreens::SLUG;
		$rows      = array(
			array(
				'label'  => __( 'WP-Cron events past due', 'performant-cron-manager' ),
				'value'  => $status['cron_overdue'],
				/* translators: %s: number of events. */
				'reason' => _n( '%s WP-Cron event past due', '%s WP-Cron events past due', (int) $status['cron_overdue'], 'performant-cron-manager' ),
				'url'    => $base . '&tab=events&status=overdue',
			),
			array(
				'label'  => __( 'Action Scheduler actions past due', 'performant-cron-manager' ),
				'value'  => $status['as_past_due'],
				/* translators: %s: number of actions. */
				'reason' => _n( '%s Action Scheduler action past due', '%s Action Scheduler actions past due', (int) $status['as_past_due'], 'performant-cron-manager' ),
				'url'    => $base . '&tab=as&status=past-due',
			),
			array(
				'label'  => __( 'WP-Cron runs failed in the last 24 hours', 'performant-cron-manager' ),
				'value'  => $status['log_failures'],
				/* translators: %s: number of runs. */
				'reason' => _n( '%s WP-Cron run failed in the last 24 hours', '%s WP-Cron runs failed in the last 24 hours', (int) $status['log_failures'], 'performant-cron-manager' ),
				'url'    => $base . '&tab=log&status=failed',
			),
			array(
				'label'  => __( 'Action Scheduler actions failed in the last 24 hours', 'performant-cron-manager' ),
				'value'  => $status['as_failures'],
				/* translators: %s: number of actions. */
				'reason' => _n( '%s Action Scheduler action failed in the last 24 hours', '%s Action Scheduler actions failed in the last 24 hours', (int) $status['as_failures'], 'performant-cron-manager' ),
				'url'    => $base . '&tab=as&status=failed',
			),
		);
		return $has_queue ? $rows : array( $rows[0], $rows[2] );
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
		if ( 'upgrade' === $failure['during'] ) {
			// Rows keep arriving during a failed upgrade, so newer rows don't hide it; a finished upgrade does.
			return get_option( 'perfcron_db_version' ) === PERFCRON_DB_VERSION ? null : $failure;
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
	 * Print the Overview tab. The missed-posts block (F7) sits right after the status header, before
	 * the counts; missed.js fills it after load, so it adds no query here (SPEC §10).
	 *
	 * @param MissedScreen|null $missed The missed-posts block, from AdminScreens.
	 */
	public function render( ?MissedScreen $missed = null ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$status = $this->status( time() );
		$labels = array(
			'green' => __( 'Healthy', 'performant-cron-manager' ),
			'amber' => __( 'Needs attention', 'performant-cron-manager' ),
			'red'   => __( 'Not working', 'performant-cron-manager' ),
		);
		// F8: the offer goes first, except under a stopped state, which stays on top.
		if ( 'red' !== $status['level'] ) {
			$this->offer?->render();
		}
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
			<?php $this->render_reasons( $status['reasons'] ); ?>
			<?php $this->render_repair( null === $status['log_failures'] ); ?>
			<?php $this->render_help( $status['level'] ); ?>
		</section>
		<?php
		if ( 'red' === $status['level'] ) {
			$this->offer?->render();
		}
		if ( null !== $missed ) {
			$missed->render();
		}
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
		if ( is_string( $cause['command'] ?? null ) ) {
			printf( '<p><code class="perfcron-command">%s</code></p>', esc_html( $cause['command'] ) );
		}
		if ( is_string( $cause['learn_more'] ?? null ) ) {
			// Guides::link() escapes the URL and the label.
			echo '<p class="perfcron-overview-learn-more">' . Guides::link( $cause['learn_more'], (string) $cause['label'] ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Print why the level is amber, one reason per line, with the fix when the check gives one.
	 *
	 * @param array<int, array{text: string, fix: string|null, command: string|null}> $reasons From reasons().
	 */
	private function render_reasons( array $reasons ): void {
		if ( ! $reasons ) {
			return;
		}
		echo '<ul class="perfcron-overview-reasons">';
		foreach ( $reasons as $reason ) {
			echo '<li>' . esc_html( $reason['text'] );
			if ( null !== $reason['fix'] ) {
				printf( ' <strong>%1$s</strong> %2$s', esc_html__( 'Fix:', 'performant-cron-manager' ), esc_html( $reason['fix'] ) );
			}
			if ( null !== ( $reason['command'] ?? null ) ) {
				printf( '<br /><code class="perfcron-command">%s</code>', esc_html( $reason['command'] ) );
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Print Repair while the run-log table is missing (SPEC §8 F6). It calls POST /log/repair, as
	 * the Log tab's does, and its script loads only then: the overview needs none otherwise.
	 * The button stays hidden until the script shows it, so it never does nothing.
	 *
	 * @param bool $table_missing Whether reading the log failed.
	 */
	private function render_repair( bool $table_missing ): void {
		if ( ! $table_missing ) {
			return;
		}
		wp_enqueue_script( self::REPAIR_SCRIPT, plugins_url( 'assets/overview-repair.js', PERFCRON_FILE ), array( 'wp-api-fetch' ), PERFCRON_VERSION, true );
		printf(
			'<p class="perfcron-log-repair"><button type="button" id="perfcron-log-repair" class="button button-primary" data-path="%1$s" data-working="%2$s" data-failed="%3$s" hidden>%4$s</button> <span id="perfcron-log-repair-state" role="status" aria-live="polite"></span></p>',
			esc_attr( '/performant-cron/v1/log/repair' ),
			esc_attr__( 'Repairing the run log table…', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			esc_attr__( 'Could not repair the run log: %s', 'performant-cron-manager' ),
			esc_html__( 'Repair', 'performant-cron-manager' )
		);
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
		if ( 'upgrade' === $failure['during'] ) {
			$this->render_upgrade_failure( $when, $error );
			return;
		}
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
	 * Print the past-due and failure counts, WP-Cron beside Action Scheduler. A non-zero count links
	 * to the view behind it (#234); zero stays plain text.
	 *
	 * @param array<string, mixed> $status From status().
	 */
	private function render_counts( array $status ): void {
		echo '<dl class="perfcron-counts">';
		foreach ( $this->count_rows( $status ) as $row ) {
			$value = $row['value'];
			$label = esc_html( $row['label'] );
			if ( is_int( $value ) && $value > 0 ) {
				$label = sprintf( '<a href="%1$s">%2$s</a>', esc_url( admin_url( $row['url'] ) ), $label );
			}
			printf(
				'<div><dt>%1$s</dt><dd>%2$s</dd></div>',
				$label, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				esc_html( is_int( $value ) ? number_format_i18n( $value ) : __( 'Run log unavailable: table missing', 'performant-cron-manager' ) )
			);
		}
		echo '</dl>';
	}

	/**
	 * The body of the red notice for a failed log upgrade (SPEC §8 F14): runs are still logged.
	 *
	 * @param string $when  Formatted time of the failure.
	 * @param string $error The database's error message.
	 */
	private function render_upgrade_failure( string $when, string $error ): void {
		/* translators: 1: date and time, 2: the database's error message. */
		echo esc_html( sprintf( __( 'The run log couldn\'t be upgraded on %1$s: %2$s', 'performant-cron-manager' ), $when, $error ) );
		echo '</p><p>';
		printf(
			/* translators: %s: database table name. */
			esc_html__( 'Runs are still logged, without their HTTP request, email and query counts. Check that the database user can alter the %s table (ask your host if unsure), then deactivate and reactivate Cron Manager to try again.', 'performant-cron-manager' ),
			'<code>' . esc_html( $this->log->table() ) . '</code>'
		);
		echo '</p></div>';
	}
}
