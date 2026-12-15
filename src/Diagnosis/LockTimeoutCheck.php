<?php
/**
 * WP_CRON_LOCK_TIMEOUT check (SPEC §8 F4).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

/**
 * Core skips a cron spawn while the doing_cron lock is younger than WP_CRON_LOCK_TIMEOUT (spawn_cron(),
 * wp-cron.php), so an event that repeats more often than that can't run on time. The value itself is
 * never judged (#7, decision 1), as in WP Crontrol.
 */
final class LockTimeoutCheck implements Check {

	private const MAX_HOOKS = 5;

	/**
	 * Create the check.
	 *
	 * @param int                              $timeout WP_CRON_LOCK_TIMEOUT in seconds.
	 * @param array<int, array<string, mixed>> $events  Events as CronReader::events() returns them.
	 */
	public function __construct( private int $timeout, private array $events ) {}

	/**
	 * Run the check.
	 */
	public function run(): Result {
		$label   = __( 'Cron lock timeout (WP_CRON_LOCK_TIMEOUT)', 'performant-cron-manager' );
		$fast    = $this->too_frequent();
		$hooks   = array_slice( array_values( array_unique( array_column( $fast, 'hook' ) ) ), 0, self::MAX_HOOKS );
		$details = array(
			'timeout'    => $this->timeout,
			'is_default' => MINUTE_IN_SECONDS === $this->timeout,
		);

		if ( array() === $fast ) {
			return Result::pass( 'lock_timeout', $label, $details );
		}
		return Result::warn(
			'lock_timeout',
			$label,
			sprintf(
				/* translators: 1: number of events, 2: seconds, 3: comma-separated hook names. */
				__( '%1$d recurring event(s) repeat more often than WP_CRON_LOCK_TIMEOUT (%2$d seconds), so they may not run on time: %3$s.', 'performant-cron-manager' ),
				count( $fast ),
				$this->timeout,
				implode( ', ', $hooks )
			),
			__( 'Raise the event\'s interval, or lower WP_CRON_LOCK_TIMEOUT in wp-config.php.', 'performant-cron-manager' ),
			$details + array( 'hooks' => $hooks )
		);
	}

	/**
	 * Recurring events whose interval is shorter than the timeout.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function too_frequent(): array {
		return array_values(
			array_filter(
				$this->events,
				fn( array $event ): bool => ! empty( $event['schedule'] )
					&& isset( $event['interval'] )
					&& (int) $event['interval'] > 0
					&& (int) $event['interval'] < $this->timeout
			)
		);
	}
}
