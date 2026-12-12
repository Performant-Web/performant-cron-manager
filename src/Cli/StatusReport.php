<?php
/**
 * The verdict and facts behind `wp performant-cron status` (SPEC §9 #14, §8 F1, F4).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Cli;

use Performant\CronManager\CronReader;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Diagnosis\Diagnosis;
use Performant\CronManager\Diagnosis\Result;
use Performant\CronManager\EventStatus;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\TickRecorder;

/**
 * Runs the F4 checks and adds the facts F1 shows: last tick, event counts, failed runs in a day.
 */
final class StatusReport {

	/**
	 * Exit code for each status: 0 cron runs, 1 something to look at, 2 broken or unverifiable.
	 *
	 * @var array<string, int>
	 */
	private const EXIT_CODES = array(
		'pass'  => 0,
		'warn'  => 1,
		'fail'  => 2,
		'error' => 2,
	);

	/**
	 * Create the report.
	 *
	 * @param CronReader    $reader    Cron array reader.
	 * @param OwnerResolver $owners    Owner resolver (for the orphaned count).
	 * @param RunLog        $log       Run log, for failed runs and the table check.
	 * @param Diagnosis     $diagnosis Checks to run.
	 */
	public function __construct(
		private CronReader $reader,
		private OwnerResolver $owners,
		private RunLog $log,
		private Diagnosis $diagnosis
	) {}

	/**
	 * The process exit code for a status.
	 *
	 * @param string $status pass, warn, fail or error.
	 */
	public static function exit_code( string $status ): int {
		return self::EXIT_CODES[ $status ] ?? 2;
	}

	/**
	 * Run everything. Nothing here writes: status is read-only (SPEC §6.1).
	 *
	 * @param int $now Current time.
	 * @return array{status: string, last_tick_gmt: ?string, last_tick_relative: string, events: array<string, int>, failed_runs_24h: ?int, checks: array<int, array<string, mixed>>}
	 */
	public function build( int $now ): array {
		// Read first: the spawn check calls wp-cron.php in another process, which records a tick this
		// process's option cache would not see. The facts then match the last-tick check's basis.
		$last_tick = (int) get_option( TickRecorder::LAST_TICK_OPTION, 0 );

		$diagnosis = $this->diagnosis->run();
		$checks    = $diagnosis['checks'];
		$status    = $diagnosis['status'];

		$table_ok = $this->log->table_exists();
		if ( ! $table_ok ) {
			// SPEC §6.7: a broken log is reported in the same place as everything else, never hidden.
			$checks[] = Result::fail(
				'run_log',
				__( 'Run log', 'performant-cron-manager' ),
				__( 'The run log table is missing, so cron runs are not being recorded.', 'performant-cron-manager' ),
				__( 'Deactivate and then activate Performant Cron Manager to create the table again.', 'performant-cron-manager' )
			)->to_array();
			$status   = 'fail';
		}

		return array(
			'status'             => $status,
			'last_tick_gmt'      => $last_tick > 0 ? gmdate( 'Y-m-d H:i:s', $last_tick ) : null,
			/* translators: %s: time span such as "3 minutes". */
			'last_tick_relative' => $last_tick > 0 ? sprintf( __( '%s ago', 'performant-cron-manager' ), human_time_diff( $last_tick, $now ) ) : __( 'never', 'performant-cron-manager' ),
			'events'             => $this->event_counts( $now ),
			'failed_runs_24h'    => $table_ok ? $this->log->count_failed_since( $now - DAY_IN_SECONDS ) : null,
			'checks'             => $checks,
		);
	}

	/**
	 * Events per status, with a total. Paused wins over orphaned, as on the screen.
	 *
	 * @param int $now Current time.
	 * @return array<string, int>
	 */
	private function event_counts( int $now ): array {
		$counts = array( 'total' => 0 ) + array_fill_keys( EventStatus::STATUSES, 0 );
		foreach ( $this->reader->events() as $event ) {
			$status = EventStatus::for_event( $event, $this->owners->resolve( $event['hook'] ), $now );
			++$counts['total'];
			++$counts[ $status ];
		}
		return $counts;
	}
}
