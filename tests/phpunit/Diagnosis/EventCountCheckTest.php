<?php
/**
 * SPEC §8 F4: the event count anomaly check (#185).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests\Diagnosis;

use Performant\CronManager\Diagnosis\EventCountCheck;
use Performant\CronManager\OwnerResolver;
use WP_UnitTestCase;

/**
 * Covers EventCountCheck with its events passed in.
 */
class EventCountCheckTest extends WP_UnitTestCase {

	private const NOW = 1_800_000_000;

	/**
	 * Rows shaped like CronReader::events(): $count events of one hook, each with different args.
	 *
	 * @param string      $hook     Hook.
	 * @param int         $count    How many.
	 * @param string|null $schedule Recurrence, null for single events.
	 * @return array<int, array<string, mixed>>
	 */
	private function events( string $hook, int $count, ?string $schedule = null ): array {
		$events = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$events[] = array(
				'key'       => self::NOW . ':' . $hook . ':' . $i,
				'hook'      => $hook,
				'args'      => array( $i ),
				'schedule'  => $schedule ?? false,
				'interval'  => null === $schedule ? null : HOUR_IN_SECONDS,
				'timestamp' => self::NOW + $i,
				'paused'    => false,
			);
		}
		return $events;
	}

	/**
	 * Run the check with a handler on each hook, so it isn't orphaned.
	 *
	 * @param array<int, array<string, mixed>> $events Events.
	 * @return array<string, mixed>
	 */
	private function run_check( array $events ): array {
		foreach ( array_unique( array_column( $events, 'hook' ) ) as $hook ) {
			add_action( $hook, '__return_null' );
		}
		return ( new EventCountCheck( $events, new OwnerResolver() ) )->run()->to_array();
	}

	public function test_999_single_events_of_one_hook_pass(): void {
		$result = $this->run_check( $this->events( 'perfcron_test_burst', 999 ) );

		$this->assertSame( 'event_count', $result['id'] );
		$this->assertSame( 'pass', $result['status'] );
		$this->assertSame( array(), $result['details']['hooks'] );
	}

	public function test_1000_single_events_warn_naming_the_hook_count_and_owner(): void {
		$result = $this->run_check( $this->events( 'perfcron_test_burst', 1000 ) );

		$this->assertSame( 'warn', $result['status'] );
		$this->assertStringContainsString( 'perfcron_test_burst', $result['cause'] );
		$this->assertStringContainsString( '1,000', $result['cause'] );
		$this->assertStringContainsString( 'WordPress core', $result['cause'] ); // __return_null lives in wp-includes.
		$this->assertStringContainsString( 'Events tab', $result['fix'] );
		$this->assertSame(
			array(
				array(
					'hook'  => 'perfcron_test_burst',
					'count' => 1000,
					'owner' => 'WordPress core',
				),
			),
			$result['details']['hooks']
		);
	}

	public function test_1000_events_of_a_repeating_hook_pass(): void {
		$result = $this->run_check( $this->events( 'perfcron_test_repeating', 1000, 'hourly' ) );

		$this->assertSame( 'pass', $result['status'] );
	}

	public function test_six_hooks_over_the_threshold_list_the_five_largest_largest_first(): void {
		$events = array();
		foreach ( array( 1000, 1500, 1100, 1400, 1200, 1300 ) as $n => $count ) {
			$events = array_merge( $events, $this->events( 'perfcron_test_hook_' . $n, $count ) );
		}

		$result = $this->run_check( $events );

		$this->assertSame( 'warn', $result['status'] );
		$this->assertSame( array( 1500, 1400, 1300, 1200, 1100 ), array_column( $result['details']['hooks'], 'count' ) );
		$this->assertSame( 'perfcron_test_hook_1', $result['details']['hooks'][0]['hook'] );
		$this->assertStringContainsString( 'perfcron_test_hook_1', $result['cause'] );
	}

	public function test_an_unhandled_hook_over_the_threshold_says_no_handler_was_seen(): void {
		$events = $this->events( 'perfcron_test_nobody_handles_this', 1000 );

		$result = ( new EventCountCheck( $events, new OwnerResolver() ) )->run()->to_array();

		$this->assertSame( 'warn', $result['status'] );
		$this->assertStringContainsString( 'perfcron_test_nobody_handles_this', $result['cause'] );
		$this->assertStringContainsString( 'no handler seen on this request', $result['cause'] );
		$this->assertSame( 'Handler not seen on this request', $result['details']['hooks'][0]['owner'] );
	}
}
