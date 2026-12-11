<?php
/**
 * WP_CRON_LOCK_TIMEOUT check (SPEC §8 F4): events that recur faster than the cron lock lasts.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

/**
 * The value itself is never judged (as in WP Crontrol): while one cron run holds the lock, no
 * other run starts, so an event that recurs faster than the lock timeout may not run on time.
 */
final class LockTimeoutCheck implements Check {

	/**
	 * Create the check.
	 *
	 * @param int                              $lock_timeout WP_CRON_LOCK_TIMEOUT, in seconds.
	 * @param array<int, array<string, mixed>> $events       Events from CronReader::events().
	 */
	public function __construct( private int $lock_timeout, private array $events ) {}

	/**
	 * Run the check.
	 */
	public function run(): Result {
		$label = sprintf(
			/* translators: %s: number of seconds, such as "60 seconds". */
			__( 'Cron lock timeout (WP_CRON_LOCK_TIMEOUT): %s', 'performant-cron-manager' ),
			/* translators: %d: number of seconds. */
			sprintf( _n( '%d second', '%d seconds', $this->lock_timeout, 'performant-cron-manager' ), $this->lock_timeout )
		);
		$fast    = $this->faster_events();
		$details = array(
			'lock_timeout' => $this->lock_timeout,
			'events'       => $fast,
		);
		if ( ! $fast ) {
			return Result::pass( 'lock_timeout', $label, $details );
		}

		$names = array_map( static fn( array $event ): string => $event['hook'], $fast );
		return Result::warn(
			'lock_timeout',
			$label,
			sprintf(
				/* translators: 1: number of seconds, 2: comma-separated hook names. */
				__( 'These events recur more often than the cron lock lasts (%1$d seconds), so they may not run on time: %2$s.', 'performant-cron-manager' ),
				$this->lock_timeout,
				implode( ', ', $names )
			),
			__( 'Nothing is broken, but expect these events to run late. If they must run on time, lower WP_CRON_LOCK_TIMEOUT in wp-config.php, or ask the plugin that owns them for a longer interval.', 'performant-cron-manager' ),
			$details
		);
	}

	/**
	 * Recurring events whose interval is shorter than the lock timeout, one per hook and interval.
	 *
	 * @return array<int, array{hook: string, interval: int}>
	 */
	private function faster_events(): array {
		$fast = array();
		foreach ( $this->events as $event ) {
			$interval = isset( $event['interval'] ) ? (int) $event['interval'] : 0;
			if ( $interval > 0 && $interval < $this->lock_timeout ) {
				$hook                            = (string) $event['hook'];
				$fast[ $hook . ':' . $interval ] = array(
					'hook'     => $hook,
					'interval' => $interval,
				);
			}
		}
		return array_values( $fast );
	}
}
