<?php
/**
 * SPEC §8 F4: the WP_CRON_LOCK_TIMEOUT and stuck doing_cron lock checks (#184).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests\Diagnosis;

use Performant\CronManager\Diagnosis\LockTimeoutCheck;
use Performant\CronManager\Diagnosis\StuckLockCheck;
use WP_UnitTestCase;

/**
 * Covers LockTimeoutCheck and StuckLockCheck with their inputs passed in.
 */
class LockChecksTest extends WP_UnitTestCase {

	private const NOW = 1_800_000_000;

	public function tear_down() {
		delete_transient( 'doing_cron' );
		parent::tear_down();
	}

	/**
	 * An event row shaped like CronReader::events().
	 *
	 * @param string   $hook     Hook.
	 * @param int|null $interval Interval in seconds, null for a single event.
	 * @return array<string, mixed>
	 */
	private function event( string $hook, ?int $interval ): array {
		return array(
			'key'       => self::NOW . ':' . $hook . ':x',
			'hook'      => $hook,
			'args'      => array(),
			'schedule'  => null === $interval ? false : 'every_' . $interval,
			'interval'  => $interval,
			'timestamp' => self::NOW,
			'paused'    => false,
		);
	}

	public function test_lock_timeout_default_with_hourly_events_passes_and_shows_the_value(): void {
		$result = ( new LockTimeoutCheck( 60, array( $this->event( 'wp_version_check', HOUR_IN_SECONDS ) ) ) )->run()->to_array();

		$this->assertSame( 'lock_timeout', $result['id'] );
		$this->assertSame( 'pass', $result['status'] );
		$this->assertSame( 60, $result['details']['timeout'] );
		$this->assertTrue( $result['details']['is_default'] );
	}

	public function test_lock_timeout_warns_when_an_event_repeats_more_often_and_names_it(): void {
		$events = array(
			$this->event( 'wp_version_check', HOUR_IN_SECONDS ),
			$this->event( 'my_every_five_minutes', 5 * MINUTE_IN_SECONDS ),
			$this->event( 'one_off', null ),
		);

		$result = ( new LockTimeoutCheck( 600, $events ) )->run()->to_array();

		$this->assertSame( 'warn', $result['status'] );
		$this->assertStringContainsString( '1 recurring event(s) repeat more often than WP_CRON_LOCK_TIMEOUT (600 seconds)', $result['cause'] );
		$this->assertStringContainsString( 'my_every_five_minutes', $result['cause'] );
		$this->assertStringNotContainsString( 'wp_version_check', $result['cause'] );
		$this->assertStringContainsString( 'WP_CRON_LOCK_TIMEOUT', $result['fix'] );
		$this->assertSame( 600, $result['details']['timeout'] );
		$this->assertFalse( $result['details']['is_default'] );
		$this->assertSame( array( 'my_every_five_minutes' ), $result['details']['hooks'] );
	}

	public function test_lock_timeout_names_at_most_five_hooks(): void {
		$events = array();
		for ( $i = 1; $i <= 7; $i++ ) {
			$events[] = $this->event( 'fast_' . $i, 60 );
		}

		$result = ( new LockTimeoutCheck( 600, $events ) )->run();

		$this->assertSame( 'warn', $result->status );
		$this->assertStringContainsString( '7 recurring event(s)', $result->cause );
		$this->assertStringContainsString( 'fast_5', $result->cause );
		$this->assertStringNotContainsString( 'fast_6', $result->cause );
	}

	public function test_lock_timeout_raised_with_only_hourly_events_passes(): void {
		$result = ( new LockTimeoutCheck( 600, array( $this->event( 'wp_version_check', HOUR_IN_SECONDS ) ) ) )->run();

		$this->assertSame( 'pass', $result->status );
		$this->assertSame( 600, $result->details['timeout'] );
	}

	public function test_stuck_lock_with_no_lock_passes(): void {
		$result = ( new StuckLockCheck( false, 60, self::NOW - 60, self::NOW ) )->run();

		$this->assertSame( 'stuck_lock', $result->id );
		$this->assertSame( 'pass', $result->status );
	}

	public function test_stuck_lock_with_a_fresh_lock_passes(): void {
		$result = ( new StuckLockCheck( sprintf( '%.22F', self::NOW - 10 ), 60, self::NOW - 3600, self::NOW ) )->run();

		$this->assertSame( 'pass', $result->status );
		$this->assertSame( 10, $result->details['age'] );
	}

	public function test_stuck_lock_old_but_with_a_newer_tick_passes(): void {
		$result = ( new StuckLockCheck( sprintf( '%.22F', self::NOW - 3600 ), 60, self::NOW - 300, self::NOW ) )->run();

		$this->assertSame( 'pass', $result->status );
	}

	public function test_stuck_lock_older_than_the_timeout_with_no_tick_since_warns(): void {
		$lock   = sprintf( '%.22F', self::NOW - 3600 );
		$result = ( new StuckLockCheck( $lock, 60, self::NOW - 7200, self::NOW ) )->run();

		$this->assertSame( 'warn', $result->status );
		$this->assertNotSame( '', $result->cause );
		$this->assertStringContainsString( 'wp transient delete doing_cron', $result->fix );
		$this->assertSame( self::NOW - 3600, $result->details['lock'] );
		$this->assertSame( 3600, $result->details['age'] );
	}

	public function test_stuck_lock_eleven_minutes_in_the_future_fails(): void {
		$result = ( new StuckLockCheck( sprintf( '%.22F', self::NOW + 11 * MINUTE_IN_SECONDS ), 60, self::NOW - 60, self::NOW ) )->run();

		$this->assertSame( 'fail', $result->status );
		$this->assertStringContainsString( 'wp transient delete doing_cron', $result->fix );
		$this->assertSame( -11 * MINUTE_IN_SECONDS, $result->details['age'] );
	}

	public function test_stuck_lock_nine_minutes_in_the_future_passes(): void {
		$result = ( new StuckLockCheck( sprintf( '%.22F', self::NOW + 9 * MINUTE_IN_SECONDS ), 60, 0, self::NOW ) )->run();

		$this->assertSame( 'pass', $result->status );
	}

	public function test_running_the_checks_leaves_the_doing_cron_transient_unchanged(): void {
		$lock = sprintf( '%.22F', time() - 3600 );
		set_transient( 'doing_cron', $lock );

		( new StuckLockCheck( get_transient( 'doing_cron' ), 60, 0, time() ) )->run();
		( new LockTimeoutCheck( 600, array( $this->event( 'fast', 60 ) ) ) )->run();

		$this->assertSame( $lock, get_transient( 'doing_cron' ) );
	}
}
