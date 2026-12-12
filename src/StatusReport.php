<?php
/**
 * The summary behind `wp performant-cron status` (SPEC §8 F1, §9 #17): overall status, the last tick, event counts and the problems.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Diagnosis\Diagnosis;

/**
 * Overall status is the worst local check (the spawn test is left out: it calls the site, and the CLI shouldn't).
 */
final class StatusReport {

	/**
	 * Create the report.
	 *
	 * @param Diagnosis    $diagnosis Checks to run, normally Diagnosis::for_site( false ).
	 * @param EventListing $events    Event list, for the counts and the next run.
	 */
	public function __construct( private Diagnosis $diagnosis, private EventListing $events ) {}

	/**
	 * Build the report at $now.
	 *
	 * @param int $now Current Unix time.
	 * @return array<string, mixed>
	 */
	public function build( int $now ): array {
		$diagnosis = $this->diagnosis->run();
		$all       = $this->events->matching( '', '', '', $now );
		$counts    = array_count_values( array_column( $all, 'status' ) );
		$last_tick = (int) get_option( TickRecorder::LAST_TICK_OPTION, 0 );
		$next_run  = $this->next_run( $all );

		return array(
			'status'              => $diagnosis['status'],
			'last_tick'           => $last_tick,
			'last_tick_local'     => $last_tick > 0 ? wp_date( 'Y-m-d H:i:s T', $last_tick ) : '',
			'stopped_after_hours' => (int) Plugin::settings()->get( 'stopped_after_hours' ),
			'disable_wp_cron'     => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'alternate_wp_cron'   => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
			'events'              => count( $all ),
			'overdue'             => $counts['overdue'] ?? 0,
			'paused'              => $counts['paused'] ?? 0,
			'orphaned'            => $counts['orphaned'] ?? 0,
			'next_run'            => $next_run,
			'next_run_local'      => null === $next_run ? '' : wp_date( 'Y-m-d H:i:s T', $next_run ),
			'problems'            => $this->problems( $diagnosis['checks'] ),
		);
	}

	/**
	 * Timestamp of the soonest event that is scheduled (not overdue, paused or orphaned), or null.
	 *
	 * @param array<int, array<string, mixed>> $all Events, soonest first.
	 */
	private function next_run( array $all ): ?int {
		foreach ( $all as $event ) {
			if ( 'scheduled' === $event['status'] ) {
				return (int) $event['timestamp'];
			}
		}
		return null;
	}

	/**
	 * Every check that did not pass, with its cause and fix.
	 *
	 * @param array<int, array<string, mixed>> $checks Check results (Result::to_array()).
	 * @return array<int, array{id: string, status: string, cause: string, fix: string}>
	 */
	private function problems( array $checks ): array {
		$problems = array();
		foreach ( $checks as $check ) {
			if ( 'pass' !== $check['status'] ) {
				$problems[] = array(
					'id'     => (string) $check['id'],
					'status' => (string) $check['status'],
					'cause'  => (string) $check['cause'],
					'fix'    => (string) $check['fix'],
				);
			}
		}
		return $problems;
	}
}
