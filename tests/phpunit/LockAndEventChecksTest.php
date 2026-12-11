<?php
/**
 * SPEC §8 F4 (issue #7, part 2): lock timeout vs. intervals, a stuck doing_cron lock, event count anomalies.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.
// phpcs:disable WordPress.WP.CronInterval.CronSchedulesInterval -- the tests need an interval shorter than WP_CRON_LOCK_TIMEOUT.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Diagnosis\Diagnosis;
use Performant\CronManager\Diagnosis\DoingCronCheck;
use Performant\CronManager\Diagnosis\EventCountCheck;
use Performant\CronManager\Diagnosis\LockTimeoutCheck;
use Performant\CronManager\OwnerResolver;
use WP_UnitTestCase;

/**
 * Covers LockTimeoutCheck, DoingCronCheck and EventCountCheck.
 */
class LockAndEventChecksTest extends WP_UnitTestCase {

	private const NOW          = 1_800_000_000;
	private const STALE_AFTER  = 2 * HOUR_IN_SECONDS;
	private const LOCK_TIMEOUT = 60;

	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'cron_schedules' );
		delete_transient( 'doing_cron' );
		_set_cron_array( array() );
		parent::tear_down();
	}

	/**
	 * An event in CronReader's shape.
	 *
	 * @param string   $hook     Hook.
	 * @param int|null $interval Recurrence interval, null for a single event.
	 * @param int      $offset   Seconds from NOW.
	 * @return array<string, mixed>
	 */
	private function event( string $hook, ?int $interval, int $offset = 0 ): array {
		return array(
			'key'       => ( self::NOW + $offset ) . ':' . $hook . ':' . md5( (string) $offset ),
			'hook'      => $hook,
			'args'      => array( $offset ),
			'schedule'  => null === $interval ? false : 'every_' . $interval,
			'interval'  => $interval,
			'timestamp' => self::NOW + $offset,
			'paused'    => false,
		);
	}

	public function test_lock_timeout_warns_on_events_that_recur_faster_than_the_timeout_and_names_them(): void {
		$events = array(
			$this->event( 'fast_hook', 30 ),
			$this->event( 'fast_hook', 30, 30 ),
			$this->event( 'other_fast_hook', 59 ),
			$this->event( 'exact_hook', self::LOCK_TIMEOUT ),
			$this->event( 'hourly_hook', HOUR_IN_SECONDS ),
			$this->event( 'single_hook', null ),
		);

		$result = ( new LockTimeoutCheck( self::LOCK_TIMEOUT, $events ) )->run();

		$this->assertSame( 'lock_timeout', $result->id );
		$this->assertSame( 'warn', $result->status );
		$this->assertStringContainsString( 'may not run on time', $result->cause );
		$this->assertStringContainsString( 'fast_hook', $result->cause );
		$this->assertStringContainsString( 'other_fast_hook', $result->cause );
		$this->assertStringNotContainsString( 'exact_hook', $result->cause );
		$this->assertStringNotContainsString( 'hourly_hook', $result->cause );
		$this->assertNotSame( '', $result->fix );
		$this->assertSame( self::LOCK_TIMEOUT, $result->details['lock_timeout'] );
		$this->assertSame( array( 'fast_hook', 'other_fast_hook' ), array_column( $result->details['events'], 'hook' ) );
	}

	public function test_lock_timeout_passes_and_shows_the_value_when_no_event_is_faster(): void {
		$result = ( new LockTimeoutCheck( self::LOCK_TIMEOUT, array( $this->event( 'exact_hook', self::LOCK_TIMEOUT ) ) ) )->run();

		$this->assertSame( 'pass', $result->status );
		$this->assertStringContainsString( 'WP_CRON_LOCK_TIMEOUT', $result->label );
		$this->assertStringContainsString( '60', $result->label );
		$this->assertSame( self::LOCK_TIMEOUT, $result->details['lock_timeout'] );
	}

	public function test_doing_cron_lock_more_than_ten_minutes_in_the_future_fails_with_the_delete_fix(): void {
		$result = ( new DoingCronCheck( self::NOW + 10 * MINUTE_IN_SECONDS + 1, self::NOW - 60, self::NOW, self::LOCK_TIMEOUT, self::STALE_AFTER ) )->run();

		$this->assertSame( 'doing_cron', $result->id );
		$this->assertSame( 'fail', $result->status );
		$this->assertStringContainsString( 'doing_cron', $result->fix );
		$this->assertStringContainsString( 'wp transient delete doing_cron', $result->fix );
		$this->assertSame( 'future', $result->details['reason'] );
	}

	public function test_doing_cron_lock_exactly_ten_minutes_ahead_is_not_a_failure(): void {
		$result = ( new DoingCronCheck( self::NOW + 10 * MINUTE_IN_SECONDS, self::NOW - 60, self::NOW, self::LOCK_TIMEOUT, self::STALE_AFTER ) )->run();
		$this->assertSame( 'pass', $result->status );
	}

	public function test_doing_cron_lock_older_than_the_timeout_with_a_stale_tick_warns(): void {
		$stale_tick = self::NOW - self::STALE_AFTER - 1;

		$old   = ( new DoingCronCheck( self::NOW - self::LOCK_TIMEOUT - 1, $stale_tick, self::NOW, self::LOCK_TIMEOUT, self::STALE_AFTER ) )->run();
		$fresh = ( new DoingCronCheck( self::NOW - self::LOCK_TIMEOUT, $stale_tick, self::NOW, self::LOCK_TIMEOUT, self::STALE_AFTER ) )->run();
		$never = ( new DoingCronCheck( self::NOW - HOUR_IN_SECONDS, 0, self::NOW, self::LOCK_TIMEOUT, self::STALE_AFTER ) )->run();

		$this->assertSame( 'warn', $old->status );
		$this->assertSame( 'old', $old->details['reason'] );
		$this->assertStringContainsString( 'wp transient delete doing_cron', $old->fix );
		$this->assertSame( 'pass', $fresh->status );
		$this->assertSame( 'warn', $never->status );
	}

	public function test_doing_cron_old_lock_with_a_recent_tick_passes(): void {
		$result = ( new DoingCronCheck( self::NOW - DAY_IN_SECONDS, self::NOW - 60, self::NOW, self::LOCK_TIMEOUT, self::STALE_AFTER ) )->run();
		$this->assertSame( 'pass', $result->status );
	}

	public function test_doing_cron_without_a_lock_passes(): void {
		$result = ( new DoingCronCheck( 0.0, 0, self::NOW, self::LOCK_TIMEOUT, self::STALE_AFTER ) )->run();
		$this->assertSame( 'pass', $result->status );
	}

	public function test_event_count_warns_at_one_thousand_single_events_of_one_hook_naming_hook_and_owner(): void {
		add_action( 'perfcron_test_flood', '__return_null' );
		$events = array( $this->event( 'perfcron_test_recurring', 60 ) );
		for ( $i = 0; $i < 1000; $i++ ) {
			$events[] = $this->event( 'perfcron_test_flood', null, $i );
			$events[] = $this->event( 'perfcron_test_recurring', 60, $i );
		}
		for ( $i = 0; $i < 999; $i++ ) {
			$events[] = $this->event( 'perfcron_test_almost', null, $i );
		}
		$owners = new OwnerResolver();

		$result = ( new EventCountCheck( $events, $owners ) )->run();

		$this->assertSame( 'event_count', $result->id );
		$this->assertSame( 'warn', $result->status );
		$this->assertStringContainsString( 'perfcron_test_flood', $result->cause );
		$this->assertStringContainsString( $owners->resolve( 'perfcron_test_flood' )['label'], $result->cause );
		$this->assertStringNotContainsString( 'perfcron_test_almost', $result->cause );
		$this->assertStringNotContainsString( 'perfcron_test_recurring', $result->cause );
		$this->assertNotSame( '', $result->fix );
		$this->assertSame( array( 'perfcron_test_flood' ), array_column( $result->details['hooks'], 'hook' ) );
		$this->assertSame( 1000, $result->details['hooks'][0]['count'] );
		remove_action( 'perfcron_test_flood', '__return_null' );
	}

	public function test_event_count_below_one_thousand_passes(): void {
		$events = array();
		for ( $i = 0; $i < 999; $i++ ) {
			$events[] = $this->event( 'perfcron_test_almost', null, $i );
		}

		$result = ( new EventCountCheck( $events, new OwnerResolver() ) )->run();

		$this->assertSame( 'pass', $result->status );
	}

	public function test_for_site_runs_the_new_checks_on_the_real_cron_array_and_lock(): void {
		add_filter(
			'cron_schedules',
			static function ( array $schedules ): array {
				$schedules['perfcron_test_30s'] = array(
					'interval' => 30,
					'display'  => 'Every 30 seconds',
				);
				return $schedules;
			}
		);
		wp_schedule_event( time() + 60, 'perfcron_test_30s', 'perfcron_test_fast' );
		set_transient( 'doing_cron', sprintf( '%.22F', time() + HOUR_IN_SECONDS ) );
		update_option( 'perfcron_last_tick', time() - 60 );
		add_filter( 'pre_http_request', static fn() => new \WP_Error( 'http_request_failed', 'blocked' ) );

		$by_id = array_column( Diagnosis::for_site()->run()['checks'], null, 'id' );

		$this->assertSame( 'warn', $by_id['lock_timeout']['status'] );
		$this->assertSame( WP_CRON_LOCK_TIMEOUT, $by_id['lock_timeout']['details']['lock_timeout'] );
		$this->assertSame( 'fail', $by_id['doing_cron']['status'] );
		$this->assertSame( 'pass', $by_id['event_count']['status'] );
	}
}
