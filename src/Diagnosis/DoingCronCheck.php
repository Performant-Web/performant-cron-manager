<?php
/**
 * Stuck doing_cron lock check (SPEC §8 F4).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

/**
 * The doing_cron transient is the lock a cron run holds. A lock far in the future (core's own
 * spawn_cron() resets one more than 10 minutes ahead) or an old lock while cron has stopped
 * means it is stuck.
 */
final class DoingCronCheck implements Check {

	// Mirrors spawn_cron() in wp-includes/cron.php.
	private const MAX_AHEAD = 10 * MINUTE_IN_SECONDS;

	/**
	 * Create the check.
	 *
	 * @param float $lock         The doing_cron transient (Unix time with microseconds), 0 if none.
	 * @param int   $last_tick    Last recorded cron run (Unix time), 0 if none.
	 * @param int   $now          Current Unix time.
	 * @param int   $lock_timeout WP_CRON_LOCK_TIMEOUT, in seconds.
	 * @param int   $stale_after  Seconds without a run before cron counts as stopped.
	 */
	public function __construct( private float $lock, private int $last_tick, private int $now, private int $lock_timeout, private int $stale_after ) {}

	/**
	 * Run the check.
	 */
	public function run(): Result {
		$label   = __( 'Cron lock (doing_cron)', 'performant-cron-manager' );
		$details = array( 'lock' => $this->lock );
		if ( $this->lock <= 0 ) {
			return Result::pass( 'doing_cron', $label, $details );
		}

		if ( $this->lock > $this->now + self::MAX_AHEAD ) {
			return Result::fail(
				'doing_cron',
				$label,
				sprintf(
					/* translators: %s: time span such as "3 hours". */
					__( 'The cron lock (the doing_cron transient) is set %s in the future, so cron may not start until then.', 'performant-cron-manager' ),
					human_time_diff( $this->now, (int) $this->lock )
				),
				$this->fix(),
				array( 'reason' => 'future' ) + $details
			);
		}

		if ( $this->lock + $this->lock_timeout < $this->now && $this->tick_is_stale() ) {
			return Result::warn(
				'doing_cron',
				$label,
				sprintf(
					/* translators: %s: time span such as "3 hours". */
					__( 'The cron lock (the doing_cron transient) was taken %s ago and never released, and cron has not run since: a cron run probably died while holding it.', 'performant-cron-manager' ),
					human_time_diff( (int) $this->lock, $this->now )
				),
				$this->fix(),
				array( 'reason' => 'old' ) + $details
			);
		}

		return Result::pass( 'doing_cron', $label, $details );
	}

	/**
	 * Whether cron has not run within the stopped-alert threshold (or never has).
	 */
	private function tick_is_stale(): bool {
		return $this->last_tick <= 0 || $this->now - $this->last_tick > $this->stale_after;
	}

	/**
	 * The fix for a stuck lock.
	 */
	private function fix(): string {
		return __( 'Delete the doing_cron transient (with WP-CLI: wp transient delete doing_cron). WordPress takes a fresh lock on the next cron run.', 'performant-cron-manager' );
	}
}
