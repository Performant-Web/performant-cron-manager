<?php
/**
 * SPEC §8 F4: events whose interval is shorter than WP_CRON_LOCK_TIMEOUT (as WP Crontrol warns; Mike on #7).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Diagnosis\LockTimeoutCheck;
use WP_UnitTestCase;

/**
 * Covers LockTimeoutCheck.
 */
class LockTimeoutCheckTest extends WP_UnitTestCase {

	/**
	 * A normalised event, as CronReader returns it.
	 *
	 * @param string   $hook     Hook.
	 * @param int|null $interval Recurrence interval, null for a single event.
	 * @return array<string, mixed>
	 */
	private function event( string $hook, ?int $interval ): array {
		return array(
			'hook'     => $hook,
			'schedule' => null === $interval ? false : 'custom',
			'interval' => $interval,
		);
	}

	public function test_no_event_shorter_than_the_lock_timeout_passes_and_shows_the_value(): void {
		$result = ( new LockTimeoutCheck( 60, array( $this->event( 'a', 60 ), $this->event( 'b', HOUR_IN_SECONDS ), $this->event( 'c', null ) ) ) )->run();

		$this->assertSame( 'lock_timeout', $result->id );
		$this->assertSame( 'pass', $result->status );
		$this->assertSame( 60, $result->details['lock_timeout'] );
		$this->assertStringContainsString( '60', $result->label );
	}

	public function test_an_interval_shorter_than_the_lock_timeout_warns_and_names_the_event(): void {
		$result = ( new LockTimeoutCheck( 60, array( $this->event( 'every_30s', 30 ), $this->event( 'hourly_job', HOUR_IN_SECONDS ) ) ) )->run();

		$this->assertSame( 'warn', $result->status );
		$this->assertStringContainsString( 'every_30s', $result->cause );
		$this->assertStringNotContainsString( 'hourly_job', $result->cause );
		$this->assertStringContainsString( 'may not run on time', $result->cause );
		$this->assertStringContainsString( 'WP_CRON_LOCK_TIMEOUT', $result->cause );
		$this->assertNotSame( '', $result->fix );
		$this->assertSame( array( 'every_30s' ), $result->details['events'] );
		$this->assertSame( 60, $result->details['lock_timeout'] );
	}

	public function test_the_threshold_is_the_lock_timeout_itself(): void {
		$at    = ( new LockTimeoutCheck( 300, array( $this->event( 'five_minutes', 300 ) ) ) )->run();
		$under = ( new LockTimeoutCheck( 300, array( $this->event( 'five_minutes', 299 ) ) ) )->run();

		$this->assertSame( 'pass', $at->status );
		$this->assertSame( 'warn', $under->status );
	}

	public function test_each_hook_is_named_once(): void {
		$result = ( new LockTimeoutCheck( 60, array( $this->event( 'fast', 10 ), $this->event( 'fast', 10 ), $this->event( 'other', 20 ) ) ) )->run();

		$this->assertSame( array( 'fast', 'other' ), $result->details['events'] );
	}

	public function test_single_events_are_ignored_whatever_the_timeout(): void {
		$result = ( new LockTimeoutCheck( 3600, array( $this->event( 'once', null ) ) ) )->run();

		$this->assertSame( 'pass', $result->status );
	}
}
