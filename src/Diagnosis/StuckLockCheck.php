<?php
/**
 * Stuck doing_cron lock check (SPEC §8 F4). Read-only: it never deletes the transient.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

/**
 * The doing_cron transient holds the time cron was last spawned. spawn_cron() ignores a lock more than
 * 10 minutes in the future and skips spawning while one is younger than WP_CRON_LOCK_TIMEOUT; wp-cron.php
 * deletes it when its run ends. Thresholds decided on #7 (decision 2).
 */
final class StuckLockCheck implements Check {

	// Mirrors core's reset in spawn_cron(): a lock further ahead than this counts as broken.
	private const FUTURE_LIMIT = 10 * MINUTE_IN_SECONDS;

	/**
	 * Create the check.
	 *
	 * @param mixed $lock      The doing_cron transient as get_transient() returns it (false when there is none).
	 * @param int   $timeout   WP_CRON_LOCK_TIMEOUT in seconds.
	 * @param int   $last_tick Last recorded cron run (Unix time), 0 if none.
	 * @param int   $now       Current Unix time.
	 */
	public function __construct( private mixed $lock, private int $timeout, private int $last_tick, private int $now ) {}

	/**
	 * Run the check.
	 */
	public function run(): Result {
		$label = __( 'Cron lock (doing_cron)', 'performant-cron-manager' );
		// Core stores the lock as a string such as "1765758000.1234560000"; it reads it as a float.
		$lock = is_numeric( $this->lock ) ? (int) (float) $this->lock : 0;
		if ( $lock <= 0 ) {
			return Result::pass( 'stuck_lock', $label, array( 'lock' => 0 ) );
		}

		$age     = $this->now - $lock;
		$details = array(
			'lock' => $lock,
			'age'  => $age,
		);
		$fix     = __( 'Delete the doing_cron transient (for example `wp transient delete doing_cron`).', 'performant-cron-manager' );

		if ( $lock > $this->now + self::FUTURE_LIMIT ) {
			return Result::fail(
				'stuck_lock',
				$label,
				sprintf(
					/* translators: %s: time span such as "2 hours". */
					__( 'The doing_cron lock is set %s in the future, usually after the server clock jumped. A server cron that calls wp-cron.php is turned away until then.', 'performant-cron-manager' ),
					human_time_diff( $this->now, $lock )
				),
				$fix,
				$details
			);
		}

		if ( $age > $this->timeout && $this->last_tick < $lock ) {
			return Result::warn(
				'stuck_lock',
				$label,
				sprintf(
					/* translators: %s: time span such as "2 hours". */
					__( 'The doing_cron lock was set %s ago and no cron run has been recorded since, so a cron run may have died without releasing it.', 'performant-cron-manager' ),
					human_time_diff( $lock, $this->now )
				),
				$fix,
				$details
			);
		}
		return Result::pass( 'stuck_lock', $label, $details );
	}
}
