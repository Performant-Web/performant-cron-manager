<?php
/**
 * Stuck cron lock check (SPEC §8 F4): the doing_cron transient.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

/**
 * WordPress sets doing_cron while cron runs and skips starting cron while it is fresh. A lock far in the
 * future (a clock that jumped) blocks wp-cron.php; spawn_cron() resets one more than 10 minutes ahead,
 * so that is where it counts as stuck. An expired lock with no recent tick is worth clearing too.
 */
final class DoingCronCheck implements Check {

	// The same margin as core's reset in spawn_cron().
	private const FUTURE_LIMIT = 10 * MINUTE_IN_SECONDS;

	/**
	 * Create the check.
	 *
	 * @param float $lock         The doing_cron value (Unix time with microseconds), 0 if none.
	 * @param int   $now          Current Unix time.
	 * @param int   $lock_timeout WP_CRON_LOCK_TIMEOUT, in seconds.
	 * @param int   $last_tick    Last recorded cron run (Unix time), 0 if none.
	 * @param int   $stale_after  Seconds without a run before cron counts as stopped.
	 */
	public function __construct( private float $lock, private int $now, private int $lock_timeout, private int $last_tick, private int $stale_after ) {}

	/**
	 * Run the check.
	 */
	public function run(): Result {
		$label   = __( 'Cron lock (doing_cron)', 'performant-cron-manager' );
		$details = array(
			'lock'         => $this->lock,
			'lock_timeout' => $this->lock_timeout,
		);
		if ( $this->lock > $this->now + self::FUTURE_LIMIT ) {
			return Result::fail(
				'doing_cron',
				$label,
				sprintf(
					/* translators: %s: time span such as "3 hours". */
					__( 'The doing_cron lock is set %s in the future (the server clock probably jumped), so a server cron calling wp-cron.php is turned away until then.', 'performant-cron-manager' ),
					human_time_diff( $this->now, (int) $this->lock )
				),
				$this->fix(),
				array( 'reason' => 'future' ) + $details
			);
		}
		if ( $this->lock > 0 && $this->now - $this->lock > $this->lock_timeout && $this->tick_is_stale() ) {
			return Result::warn(
				'doing_cron',
				$label,
				sprintf(
					/* translators: %s: time span such as "3 hours". */
					__( 'The doing_cron lock was set %s ago and never cleared, and cron hasn\'t run since: a cron run probably died part way.', 'performant-cron-manager' ),
					human_time_diff( (int) $this->lock, $this->now )
				),
				$this->fix(),
				array( 'reason' => 'expired' ) + $details
			);
		}
		return Result::pass( 'doing_cron', $label, $details );
	}

	/**
	 * Whether cron has gone without a recorded run for longer than the stopped threshold.
	 */
	private function tick_is_stale(): bool {
		return $this->last_tick <= 0 || $this->now - $this->last_tick > $this->stale_after;
	}

	/**
	 * The fix for both cases.
	 */
	private function fix(): string {
		return __( 'Delete the doing_cron transient: with WP-CLI, wp transient delete doing_cron (ask your host if you are unsure how). Cron sets a fresh lock the next time it runs.', 'performant-cron-manager' );
	}
}
