<?php
/**
 * F4 Diagnosis (SPEC §8, §9 #7): run every check and report the worst status.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\Plugin;
use Throwable;

/**
 * Runs the checks in order. One broken check never hides the others.
 */
final class Diagnosis {

	private const SEVERITY = array(
		'pass'  => 0,
		'warn'  => 1,
		'error' => 2,
		'fail'  => 3,
	);

	/**
	 * Built-in checks.
	 *
	 * @var Check[]
	 */
	private array $checks;

	/**
	 * Create the runner.
	 *
	 * @param Check ...$checks Built-in checks, in display order.
	 */
	public function __construct( Check ...$checks ) {
		$this->checks = $checks;
	}

	/**
	 * The checks for this site, built from its constants, last tick and settings at call time.
	 *
	 * @param bool $spawn_test Include the loopback spawn test. Off for `wp performant-cron status`, which
	 *                         must answer at once and without HTTP; the full diagnosis keeps it.
	 */
	public static function for_site( bool $spawn_test = true ): self {
		global $wpdb;
		// WP_CRON_LOCK_TIMEOUT: core defines it (default 60 s) in wp-includes/default-constants.php before plugins load.
		$now          = time();
		$last_tick    = (int) get_option( 'perfcron_last_tick', 0 );
		$stale_after  = (int) Plugin::settings()->get( 'stopped_after_hours' ) * HOUR_IN_SECONDS;
		$lock_timeout = defined( 'WP_CRON_LOCK_TIMEOUT' ) ? (int) WP_CRON_LOCK_TIMEOUT : MINUTE_IN_SECONDS;
		$events       = ( new CronReader() )->events(); // One read, shared by the checks that look at events.
		$disabled     = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;

		$checks = array(
			new DisableWpCronCheck( $disabled, $last_tick, $now, $stale_after ),
			new AlternateWpCronCheck( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ),
			new LockTimeoutCheck( $lock_timeout, $events ),
			new EventCountCheck( $events, new OwnerResolver() ),
			new StuckLockCheck( get_transient( 'doing_cron' ), $lock_timeout, $last_tick, $now ),
			new LastTickCheck( $last_tick, $now, $stale_after ),
			new TrafficCheck( $disabled, new RunLog( $wpdb ), $now ),
		);
		if ( $spawn_test ) {
			$checks[] = new SpawnCheck();
		}
		return new self( ...$checks );
	}

	/**
	 * Run every check.
	 *
	 * @return array{status: string, checks: array<int, array<string, mixed>>}
	 */
	public function run(): array {
		/**
		 * Filters the diagnosis checks. Add an object that implements
		 * Performant\CronManager\Diagnosis\Check; anything else is skipped.
		 *
		 * @param mixed $checks Check objects, in display order; anything else is skipped.
		 */
		$checks = apply_filters( 'perfcron_diagnosis_checks', $this->checks );

		$status  = 'pass';
		$results = array();
		foreach ( is_array( $checks ) ? $checks : array() as $check ) {
			if ( ! $check instanceof Check ) {
				continue;
			}
			$result    = $this->run_one( $check );
			$results[] = $result->to_array();
			if ( self::SEVERITY[ $result->status ] > self::SEVERITY[ $status ] ) {
				$status = $result->status;
			}
		}

		return array(
			'status' => $status,
			'checks' => $results,
		);
	}

	/**
	 * Run one check, turning anything it throws into an `error` result.
	 *
	 * @param Check $check Check.
	 */
	private function run_one( Check $check ): Result {
		try {
			return $check->run();
		} catch ( Throwable $e ) {
			return Result::error( $this->id_of( $check ), $e->getMessage() );
		}
	}

	/**
	 * An id for a check that threw: its short class name, snake_cased.
	 *
	 * @param Check $check Check.
	 */
	private function id_of( Check $check ): string {
		$name = ( new \ReflectionClass( $check ) )->getShortName();
		return strtolower( (string) preg_replace( '/(?<!^)[A-Z]/', '_$0', $name ) );
	}
}
