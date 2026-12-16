<?php
/**
 * Cron Manager's Copy diagnostics block (SPEC §9 component 16, §13; CORE C8).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Cli\StatusReport;
use Performant\CronManager\Core\Diagnostics\DiagnosticsBlock;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Core\Settings\Settings;

/**
 * The shared block plus our sections: settings, cron, Action Scheduler, problems and the last 20 log
 * rows. Built only when asked for; no hooks and no HTTP request (the spawn test stays in the full diagnosis).
 */
final class Diagnostics {

	private const LOG_ROWS = 20;

	/**
	 * Create the block builder.
	 *
	 * @param StatusReport           $status           The facts `wp performant-cron status` prints.
	 * @param ActionSchedulerAdapter $action_scheduler Action Scheduler reader.
	 * @param RunLog                 $log              Run log.
	 * @param Settings               $settings         Plugin settings.
	 */
	public function __construct(
		private StatusReport $status,
		private ActionSchedulerAdapter $action_scheduler,
		private RunLog $log,
		private Settings $settings
	) {}

	/**
	 * The whole block, ending in a newline.
	 */
	public function text(): string {
		$report = $this->status->build();
		return $this->block( $report )
			->add_section( 'Last 20 log rows', $this->log_lines( $report['fields']['run_log'] ?? '' ) )
			->text();
	}

	/**
	 * The Settings, Cron, Action Scheduler and Problems sections, without the log rows, with each
	 * line sanitised exactly as text() prints it (for Site Health → Info).
	 *
	 * @return array<int, array{0: string, 1: array<int, array{0: string|null, 1: string}>}>
	 */
	public function sections(): array {
		return $this->block( $this->status->build() )->sections();
	}

	/**
	 * The block with every section but the log rows.
	 *
	 * @param array{fields: array<string, mixed>, problems: array<int, array<string, mixed>>} $report The status report.
	 */
	private function block( array $report ): DiagnosticsBlock {
		$block = new DiagnosticsBlock( 'Performant Cron Manager', PERFCRON_VERSION );
		// Titles stay untranslated, like the frame, so support reads the same block in any language.
		return $block
			->add_section( 'Settings', $this->settings_lines() )
			->add_section( 'Cron', $this->cron_lines( $report['fields'] ) )
			->add_section( 'Action Scheduler', $this->action_scheduler_lines() )
			->add_section( 'Problems', $this->problem_lines( $report['problems'] ) );
	}

	/**
	 * Each setting by key, but never the alert email itself (it is personal data: CORE C8, STANDARDS §9.3).
	 *
	 * @return array<string, mixed>
	 */
	private function settings_lines(): array {
		$lines = $this->settings->all();
		if ( array_key_exists( 'alert_email', $lines ) ) {
			$lines['alert_email'] = '' === $lines['alert_email'] ? 'site admin email' : 'custom';
		}
		$lines['perfcron_db_version'] = $this->text_value( get_option( 'perfcron_db_version', '' ) );
		return $lines;
	}

	/**
	 * The status report's fields as `wp performant-cron status` prints them.
	 *
	 * @param array<string, mixed> $fields Status report fields.
	 * @return array<string, string>
	 */
	private function cron_lines( array $fields ): array {
		return array_map( array( $this, 'text_value' ), $fields );
	}

	/**
	 * Presence, counts by status and the past-due count.
	 *
	 * @return array<string, mixed>
	 */
	private function action_scheduler_lines(): array {
		if ( ! $this->action_scheduler->is_available() ) {
			return array( 'present' => false );
		}
		$lines = array_merge( array( 'present' => true ), $this->action_scheduler->counts() );
		// After the counts: a status named "past due" can't collide, statuses use hyphens.
		$lines['past due'] = $this->action_scheduler->past_due_count();
		return $lines;
	}

	/**
	 * One line per check that did not pass, then its line to copy (the server cron line) on its own.
	 *
	 * @param array<int, array<string, mixed>> $problems Status report problems.
	 * @return string[]
	 */
	private function problem_lines( array $problems ): array {
		$lines = array();
		foreach ( $problems as $problem ) {
			$line = sprintf( '%s (%s): %s', $problem['label'] ?? '', $problem['status'] ?? '', $problem['cause'] ?? '' );
			if ( '' !== ( $problem['fix'] ?? '' ) ) {
				$line .= ' Fix: ' . $problem['fix'];
			}
			$lines[] = $line;
			if ( is_string( $problem['command'] ?? null ) ) {
				$lines[] = $problem['command'];
			}
		}
		return $lines ? $lines : array( 'None' );
	}

	/**
	 * The newest runs, one line each, or why there are none (SPEC §6.7: a failure is never hidden).
	 *
	 * @param mixed $run_log The report's run_log field: ok or missing.
	 * @return string[]
	 */
	private function log_lines( mixed $run_log ): array {
		if ( 'ok' !== $run_log ) {
			return array( 'Run log unavailable: table missing' );
		}
		$lines = array();
		foreach ( $this->log->recent( self::LOG_ROWS ) as $row ) {
			$error   = strtok( (string) ( $row['error'] ?? '' ), "\r\n" );
			$lines[] = implode(
				' | ',
				array(
					$row['started_at'] . ' UTC',
					$row['hook'],
					$row['status'],
					(int) $row['duration_ms'] . ' ms',
					(int) $row['peak_mem_kb'] . ' KB',
					$row['context'],
					false === $error ? '' : $error,
				)
			);
		}
		return $lines ? $lines : array( 'No runs logged yet' );
	}

	/**
	 * A value as text: yes/no for booleans, comma-separated lists, and "none" for nothing.
	 *
	 * @param mixed $value Value.
	 */
	private function text_value( mixed $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'yes' : 'no';
		}
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_map( 'strval', $value ) );
		}
		$value = is_scalar( $value ) ? (string) $value : '';
		return '' === $value ? 'none' : $value;
	}
}
