<?php
/**
 * The Events list's CSV columns and cells (SPEC §8 F11, §9 `CsvExport`).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Shapes one event from Cli\EventRows, with its last run from RunLog::last_runs(), as the Events list
 * shows them. CsvExport streams the rows; CsvWriter guards the formulas.
 */
final class CsvEventRows {

	/**
	 * The Events list's header row.
	 *
	 * @return string[]
	 */
	public static function columns(): array {
		return array(
			__( 'Hook', 'performant-cron-manager' ),
			__( 'Owner', 'performant-cron-manager' ),
			__( 'Also', 'performant-cron-manager' ),
			__( 'Recurrence', 'performant-cron-manager' ),
			__( 'Next run', 'performant-cron-manager' ),
			__( 'Arguments', 'performant-cron-manager' ),
			__( 'Status', 'performant-cron-manager' ),
			__( 'Last run', 'performant-cron-manager' ),
			__( 'Last error', 'performant-cron-manager' ),
		);
	}

	/**
	 * One CSV row from an EventRows record with its last run, in the Events list's words.
	 *
	 * @param array<string, mixed>      $event Event from EventRows::rows().
	 * @param array<string, mixed>|null $last  The last run from RunLog::last_runs(), or null.
	 * @return array<int, string|int>
	 */
	public static function cells( array $event, ?array $last ): array {
		$statuses = array(
			'scheduled' => __( 'Scheduled', 'performant-cron-manager' ),
			'overdue'   => __( 'Overdue', 'performant-cron-manager' ),
			'paused'    => __( 'Paused', 'performant-cron-manager' ),
			'orphaned'  => __( 'Handler not seen', 'performant-cron-manager' ),
		);
		$status   = (string) $event['status'];
		return array(
			(string) $event['hook'],
			(string) $event['owner'],
			(string) $event['also'],
			self::recurrence( (string) $event['schedule'] ),
			(string) wp_date( 'c', (int) $event['timestamp'] ),
			(string) wp_json_encode( $event['args'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
			$statuses[ $status ] ?? $status,
			self::last_run_label( $last ),
			(string) ( $last['error_first_line'] ?? '' ),
		);
	}

	/**
	 * The Events list's word for a last run; empty when the hook has none.
	 *
	 * @param array<string, mixed>|null $last Last run, or null.
	 */
	private static function last_run_label( ?array $last ): string {
		return match ( $last['status'] ?? '' ) {
			'ok'         => __( 'Succeeded', 'performant-cron-manager' ),
			'failed'     => __( 'Failed', 'performant-cron-manager' ),
			'skipped'    => __( 'Skipped (paused)', 'performant-cron-manager' ),
			'no_handler' => __( 'No handler', 'performant-cron-manager' ),
			default      => '',
		};
	}

	/**
	 * The schedule's display name, as the Events list shows it; "Once" for a single event.
	 *
	 * @param string $schedule Schedule key, or '' for a single event.
	 */
	private static function recurrence( string $schedule ): string {
		if ( '' === $schedule ) {
			return __( 'Once', 'performant-cron-manager' );
		}
		return (string) ( wp_get_schedules()[ $schedule ]['display'] ?? $schedule );
	}
}
