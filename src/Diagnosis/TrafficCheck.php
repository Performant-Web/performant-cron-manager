<?php
/**
 * Low traffic check (SPEC §3 P5, §8 F4), from the run log's cron ticks.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

use Performant\CronManager\Core\RunLog\RunLog;

/**
 * WP-Cron starts only when someone visits. On a site with visitors it runs at least hourly (our own
 * perfcron_check_stopped is hourly), so a median gap between ticks over an hour plus the 10-minute
 * overdue grace (SPEC §8 F2) means too few visits. Warning only: cron does run. Never counts
 * visits (SPEC §6.4); reads the run log once.
 */
final class TrafficCheck implements Check {

	private const MAX_MEDIAN_GAP = 70 * MINUTE_IN_SECONDS;
	private const MIN_TICKS      = 3;

	/**
	 * Create the check.
	 *
	 * @param bool   $disabled Whether DISABLE_WP_CRON is true (then a server cron starts cron, not visits).
	 * @param RunLog $log      Run log.
	 * @param int    $now      Current Unix time.
	 */
	public function __construct( private bool $disabled, private RunLog $log, private int $now ) {}

	/**
	 * Run the check.
	 */
	public function run(): Result {
		$label = __( 'Visits that start cron', 'performant-cron-manager' );
		if ( $this->disabled ) {
			return Result::pass( 'traffic', $label, array( 'reason' => 'disable_wp_cron' ) );
		}

		$ticks = $this->log->cron_ticks_since( $this->now - DAY_IN_SECONDS );
		if ( null === $ticks ) {
			return Result::warn(
				'traffic',
				$label,
				__( 'Run log unavailable: table missing. Cron still runs, but runs are not recorded, so how often visits start it is unknown.', 'performant-cron-manager' ),
				__( 'Create the table again with Repair on the Log tab, or by reactivating the plugin.', 'performant-cron-manager' )
			);
		}
		if ( count( $ticks ) < self::MIN_TICKS ) {
			return Result::pass(
				'traffic',
				$label,
				array(
					'reason' => 'not_enough_history',
					'ticks'  => count( $ticks ),
				)
			);
		}

		$gap     = $this->median_gap( $ticks );
		$details = array(
			'ticks'              => count( $ticks ),
			'median_gap_seconds' => $gap,
		);
		if ( $gap <= self::MAX_MEDIAN_GAP ) {
			return Result::pass( 'traffic', $label, $details );
		}
		return Result::warn(
			'traffic',
			$label,
			sprintf(
				/* translators: %s: time span such as "3 hours". */
				__( 'Cron only runs when someone visits the site, and in the last day it ran about every %s, so scheduled tasks run late.', 'performant-cron-manager' ),
				human_time_diff( 0, $gap )
			),
			sprintf(
				/* translators: %s: a crontab line. */
				__( 'Set up a server cron that calls wp-cron.php every 5 minutes: %s', 'performant-cron-manager' ),
				ServerCron::line()
			),
			$details
		);
	}

	/**
	 * The median gap between consecutive ticks, in seconds.
	 *
	 * @param array<int, int> $ticks Tick times, oldest first, at least two.
	 */
	private function median_gap( array $ticks ): int {
		$gaps = array();
		for ( $i = 1, $n = count( $ticks ); $i < $n; $i++ ) {
			$gaps[] = $ticks[ $i ] - $ticks[ $i - 1 ];
		}
		sort( $gaps );
		$middle = intdiv( count( $gaps ), 2 );
		if ( 0 === count( $gaps ) % 2 ) {
			return intdiv( $gaps[ $middle - 1 ] + $gaps[ $middle ], 2 );
		}
		return $gaps[ $middle ];
	}
}
