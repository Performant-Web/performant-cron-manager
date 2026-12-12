<?php
/**
 * The overview behind `wp performant-cron status` (SPEC §8 F1, §9 #14): last tick, event counts and the checks.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Diagnosis\Diagnosis;

/**
 * Reuses Diagnosis and EventTable. The caller passes the checks: the CLI uses Diagnosis::for_site(false),
 * which leaves out the loopback spawn test, so `status` is quick and makes no HTTP request.
 */
final class StatusReport {

	/**
	 * Create the report.
	 *
	 * @param EventTable $events    Event list, for the counts.
	 * @param Diagnosis  $diagnosis The checks whose worst result is the overall status.
	 * @param int        $now       Current time.
	 */
	public function __construct( private EventTable $events, private Diagnosis $diagnosis, private int $now ) {}

	/**
	 * Overall status, then one row per fact: `item` and `value`. Failing checks also get `cause:` and `fix:` rows.
	 *
	 * @return array{status: string, rows: array<int, array{item: string, value: int|string}>}
	 */
	public function build(): array {
		$diagnosis = $this->diagnosis->run();
		$last_tick = (int) get_option( TickRecorder::LAST_TICK_OPTION, 0 );
		$matches   = $this->events->matching( '', '', '', $this->now );

		$counts = array_fill_keys( EventTable::STATUSES, 0 );
		foreach ( $matches as $event ) {
			++$counts[ $event['status'] ];
		}

		$rows = array(
			array(
				'item'  => 'status',
				'value' => $diagnosis['status'],
			),
			array(
				'item'  => 'last_run',
				'value' => $last_tick > 0
					/* translators: %s: time span such as "3 minutes". */
					? sprintf( __( '%s ago', 'performant-cron-manager' ), human_time_diff( $last_tick, $this->now ) )
					: __( 'never recorded', 'performant-cron-manager' ),
			),
			array(
				'item'  => 'last_run_local',
				'value' => $last_tick > 0 ? wp_date( 'Y-m-d H:i:s T', $last_tick ) : '',
			),
			array(
				'item'  => 'events',
				'value' => count( $matches ),
			),
		);
		foreach ( EventTable::STATUSES as $name ) {
			$rows[] = array(
				'item'  => 'events_' . $name,
				'value' => $counts[ $name ],
			);
		}
		foreach ( $diagnosis['checks'] as $check ) {
			$rows[] = array(
				'item'  => 'check:' . $check['id'],
				'value' => $check['status'],
			);
			if ( '' !== $check['cause'] ) {
				$rows[] = array(
					'item'  => 'cause:' . $check['id'],
					'value' => $check['cause'],
				);
			}
			if ( '' !== $check['fix'] ) {
				$rows[] = array(
					'item'  => 'fix:' . $check['id'],
					'value' => $check['fix'],
				);
			}
		}

		return array(
			'status' => $diagnosis['status'],
			'rows'   => $rows,
		);
	}

	/**
	 * Exit code for an overall status: 1 only when cron has stopped, so scripts can alert on it.
	 *
	 * @param string $status Overall status from build().
	 */
	public static function exit_code( string $status ): int {
		return 'fail' === $status ? 1 : 0;
	}
}
