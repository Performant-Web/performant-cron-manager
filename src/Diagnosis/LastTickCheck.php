<?php
/**
 * Last cron run check (SPEC §8 F1, F4), from the tick TickRecorder stores in perfcron_last_tick.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

/**
 * Cron counts as stopped after the stopped-alert threshold (setting `stopped_after_hours`, default 2).
 */
final class LastTickCheck implements Check {

	/**
	 * Create the check.
	 *
	 * @param int $last_tick   Last recorded cron run (Unix time), 0 if none.
	 * @param int $now         Current Unix time.
	 * @param int $stale_after Seconds without a run before cron counts as stopped.
	 */
	public function __construct( private int $last_tick, private int $now, private int $stale_after ) {}

	/**
	 * Run the check.
	 */
	public function run(): Result {
		if ( $this->last_tick <= 0 ) {
			return Result::warn(
				'last_tick',
				__( 'Last cron run', 'performant-cron-manager' ),
				__( 'No cron run has been recorded since Cron Manager was activated.', 'performant-cron-manager' ),
				__( 'Wait a few minutes and run the diagnosis again. If it still shows nothing, look at the other checks for the reason.', 'performant-cron-manager' ),
				array( 'last_tick' => 0 )
			);
		}

		$ago     = human_time_diff( $this->last_tick, $this->now );
		$details = array(
			'last_tick' => $this->last_tick,
			'age'       => $this->now - $this->last_tick,
		);
		/* translators: %s: time span such as "3 minutes". */
		$label = sprintf( __( 'Cron ran %s ago', 'performant-cron-manager' ), $ago );

		if ( $this->now - $this->last_tick <= $this->stale_after ) {
			return Result::pass( 'last_tick', $label, $details );
		}
		return Result::fail(
			'last_tick',
			$label,
			/* translators: %s: time span such as "3 hours". */
			sprintf( __( 'Cron has not run for %s, so scheduled posts, emails, backups and other background tasks are waiting.', 'performant-cron-manager' ), $ago ),
			__( 'The other checks show why. The most common cause is a site that can\'t call itself (the loopback test).', 'performant-cron-manager' ),
			$details
		);
	}
}
