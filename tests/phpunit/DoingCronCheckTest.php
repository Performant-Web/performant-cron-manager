<?php
/**
 * SPEC §8 F4: a stuck doing_cron lock (Mike on #7).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Diagnosis\DoingCronCheck;
use WP_UnitTestCase;

/**
 * Covers DoingCronCheck.
 */
class DoingCronCheckTest extends WP_UnitTestCase {

	private const NOW          = 1_800_000_000;
	private const LOCK_TIMEOUT = 60;
	private const STALE_AFTER  = 2 * HOUR_IN_SECONDS;
	private const STALE_TICK   = self::NOW - 3 * HOUR_IN_SECONDS;
	private const RECENT_TICK  = self::NOW - 120;

	/**
	 * Run the check.
	 *
	 * @param float $lock      The doing_cron value, 0 for none.
	 * @param int   $last_tick Last tick.
	 */
	private function check( float $lock, int $last_tick = self::RECENT_TICK ): \Performant\CronManager\Diagnosis\Result {
		return ( new DoingCronCheck( $lock, self::NOW, self::LOCK_TIMEOUT, $last_tick, self::STALE_AFTER ) )->run();
	}

	public function test_no_lock_passes(): void {
		$result = $this->check( 0, self::STALE_TICK );

		$this->assertSame( 'doing_cron', $result->id );
		$this->assertSame( 'pass', $result->status );
	}

	public function test_a_lock_more_than_ten_minutes_in_the_future_fails_with_the_fix(): void {
		$result = $this->check( self::NOW + 10 * MINUTE_IN_SECONDS + 1 );

		$this->assertSame( 'fail', $result->status );
		$this->assertStringContainsString( 'doing_cron', $result->cause );
		$this->assertStringContainsString( 'doing_cron', $result->fix );
		$this->assertSame( 'future', $result->details['reason'] );
	}

	public function test_a_lock_exactly_ten_minutes_in_the_future_is_not_stuck(): void {
		// spawn_cron() resets the lock only when it is more than 10 minutes ahead.
		$this->assertNotSame( 'fail', $this->check( self::NOW + 10 * MINUTE_IN_SECONDS )->status );
	}

	public function test_a_lock_older_than_the_timeout_with_a_stale_tick_warns_with_the_fix(): void {
		$result = $this->check( self::NOW - self::LOCK_TIMEOUT - 1, self::STALE_TICK );

		$this->assertSame( 'warn', $result->status );
		$this->assertStringContainsString( 'doing_cron', $result->fix );
		$this->assertSame( 'expired', $result->details['reason'] );
		$this->assertSame( self::LOCK_TIMEOUT, $result->details['lock_timeout'] );
	}

	public function test_a_lock_older_than_the_timeout_with_no_tick_ever_warns(): void {
		$this->assertSame( 'warn', $this->check( self::NOW - HOUR_IN_SECONDS, 0 )->status );
	}

	public function test_a_lock_older_than_the_timeout_with_a_recent_tick_passes(): void {
		$this->assertSame( 'pass', $this->check( self::NOW - HOUR_IN_SECONDS, self::RECENT_TICK )->status );
	}

	public function test_a_lock_within_the_timeout_passes_even_with_a_stale_tick(): void {
		// Cron is running right now.
		$this->assertSame( 'pass', $this->check( self::NOW - self::LOCK_TIMEOUT, self::STALE_TICK )->status );
	}
}
