<?php
/**
 * WP_CRON_LOCK_TIMEOUT check (SPEC §8 F4): events that recur faster than the cron lock allows.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

/**
 * While one cron request holds the lock, no other starts for WP_CRON_LOCK_TIMEOUT seconds, so an event
 * that recurs more often may not run on time. The value itself isn't judged (as WP Crontrol does; #7).
 */
final class LockTimeoutCheck implements Check {

	/**
	 * Create the check.
	 *
	 * @param int                              $lock_timeout WP_CRON_LOCK_TIMEOUT, in seconds.
	 * @param array<int, array<string, mixed>> $events       Events as CronReader::events() returns them.
	 */
	public function __construct( private int $lock_timeout, private array $events ) {}

	/**
	 * Run the check.
	 */
	public function run(): Result {
		/* translators: %d: number of seconds. */
		$label   = sprintf( __( 'Cron lock timeout (WP_CRON_LOCK_TIMEOUT): %d seconds', 'performant-cron-manager' ), $this->lock_timeout );
		$hooks   = $this->hooks_shorter_than_timeout();
		$details = array( 'lock_timeout' => $this->lock_timeout );
		if ( ! $hooks ) {
			return Result::pass( 'lock_timeout', $label, $details );
		}
		return Result::warn(
			'lock_timeout',
			$label,
			sprintf(
				/* translators: 1: number of seconds, 2: comma-separated hook names. */
				__( 'WP_CRON_LOCK_TIMEOUT is %1$d seconds: once cron starts, it doesn\'t start again for that long, so events that recur more often may not run on time: %2$s.', 'performant-cron-manager' ),
				$this->lock_timeout,
				implode( ', ', $hooks )
			),
			__( 'If these events must run that often, lower WP_CRON_LOCK_TIMEOUT in wp-config.php to their interval or less. Otherwise nothing needs to change: they run as often as the lock allows.', 'performant-cron-manager' ),
			$details + array( 'events' => $hooks )
		);
	}

	/**
	 * Hooks of recurring events whose interval is shorter than the lock timeout, each once.
	 *
	 * @return string[]
	 */
	private function hooks_shorter_than_timeout(): array {
		$hooks = array();
		foreach ( $this->events as $event ) {
			$interval = $event['interval'] ?? null;
			if ( false !== ( $event['schedule'] ?? false ) && is_int( $interval ) && $interval < $this->lock_timeout ) {
				$hooks[] = (string) $event['hook'];
			}
		}
		return array_values( array_unique( $hooks ) );
	}
}
