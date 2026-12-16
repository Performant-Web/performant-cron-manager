<?php
/**
 * What `wp performant-cron status` reports (SPEC §9 #14).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Cli;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\Diagnosis\Diagnosis;
use Performant\CronManager\Diagnosis\Result;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\TickRecorder;

/**
 * Cron health at a glance: the diagnosis checks that need no HTTP request, the last tick, event
 * counts by status and the run log table. Read-only, and quick enough to run in a loop or a monitor.
 */
final class StatusReport {

	/**
	 * Create the report.
	 *
	 * @param CronReader    $reader Cron array reader.
	 * @param OwnerResolver $owners Owner resolver.
	 * @param RunLog        $log    Run log.
	 */
	public function __construct( private CronReader $reader, private OwnerResolver $owners, private RunLog $log ) {}

	/**
	 * Build the report. `fields` is one flat record; `problems` holds each check that didn't pass.
	 *
	 * @return array{fields: array<string, mixed>, problems: array<int, array<string, mixed>>}
	 */
	public function build(): array {
		$now       = time();
		$diagnosis = Diagnosis::for_site( false )->run();
		$problems  = array_values( array_filter( $diagnosis['checks'], static fn( array $check ) => 'pass' !== $check['status'] ) );
		$status    = $diagnosis['status'];

		$log_ok = $this->log->table_exists();
		if ( ! $log_ok ) {
			$problems[] = $this->missing_table()->to_array();
			$status     = 'pass' === $status ? 'warn' : $status;
		}

		return array(
			'fields'   => array_merge(
				array( 'status' => $status ),
				$this->tick( (int) get_option( TickRecorder::LAST_TICK_OPTION, 0 ), $now ),
				array(
					'disable_wp_cron'   => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
					'alternate_wp_cron' => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
				),
				$this->events( $now ),
				array(
					'run_log'  => $log_ok ? 'ok' : 'missing',
					'problems' => array_column( $problems, 'id' ),
				)
			),
			'problems' => $problems,
		);
	}

	/**
	 * The last tick, as a local time, a phrase and an age in seconds (null when cron never ran).
	 *
	 * @param int $last_tick Last tick (Unix time), 0 if none.
	 * @param int $now       Current Unix time.
	 * @return array{last_tick: string, last_tick_relative: string, last_tick_age: int|null}
	 */
	private function tick( int $last_tick, int $now ): array {
		if ( $last_tick <= 0 ) {
			return array(
				'last_tick'          => 'never',
				'last_tick_relative' => 'never',
				'last_tick_age'      => null,
			);
		}
		return array(
			'last_tick'          => Format::local( $last_tick ),
			'last_tick_relative' => Format::relative( $last_tick, $now ),
			'last_tick_age'      => $now - $last_tick,
		);
	}

	/**
	 * Event counts by status, and the next event still to come.
	 *
	 * @param int $now Current Unix time.
	 * @return array{events: int, overdue: int, paused: int, orphaned: int, next_event: string}
	 */
	private function events( int $now ): array {
		$counts = array(
			'events'   => 0,
			'overdue'  => 0,
			'paused'   => 0,
			'orphaned' => 0,
		);
		$next   = '';
		// One event at a time: a large site's cron array is never held twice (#228).
		foreach ( $this->reader->each( $this->owners, $now ) as $event ) {
			++$counts['events'];
			if ( isset( $counts[ $event['status'] ] ) ) {
				++$counts[ $event['status'] ];
			}
			if ( '' === $next && $event['timestamp'] >= $now ) {
				$next = sprintf( '%s (%s)', $event['hook'], Format::relative( $event['timestamp'], $now ) );
			}
		}
		return $counts + array( 'next_event' => $next );
	}

	/**
	 * The run log table is gone: say so, never hide it (SPEC §6.7). Activation creates it again.
	 */
	private function missing_table(): Result {
		return Result::warn(
			'run_log',
			__( 'Run log', 'performant-cron-manager' ),
			__( 'Run log unavailable: table missing. Cron still runs, but runs are not recorded.', 'performant-cron-manager' ),
			__( 'Create the table again by reactivating the plugin: wp plugin deactivate performant-cron-manager && wp plugin activate performant-cron-manager', 'performant-cron-manager' )
		);
	}
}
