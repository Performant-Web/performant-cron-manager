<?php
/**
 * SPEC §8 F4: event count anomalies, thousands of single events from one hook (Mike on #7).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Diagnosis\EventCountCheck;
use Performant\CronManager\OwnerResolver;
use WP_UnitTestCase;

/**
 * Covers EventCountCheck.
 */
class EventCountCheckTest extends WP_UnitTestCase {

	public function tear_down() {
		remove_all_actions( 'perfcron_test_flood' );
		remove_all_filters( 'perfcron_owner_resolved' );
		parent::tear_down();
	}

	/**
	 * $count events for one hook, as CronReader returns them.
	 *
	 * @param string $hook      Hook.
	 * @param int    $count     How many.
	 * @param bool   $recurring Whether they recur.
	 * @return array<int, array<string, mixed>>
	 */
	private function events( string $hook, int $count, bool $recurring = false ): array {
		return array_fill(
			0,
			$count,
			array(
				'hook'     => $hook,
				'schedule' => $recurring ? 'hourly' : false,
				'interval' => $recurring ? HOUR_IN_SECONDS : null,
			)
		);
	}

	public function test_a_thousand_single_events_with_one_hook_warn_naming_the_hook_and_owner(): void {
		add_action( 'perfcron_test_flood', '__return_null' );
		add_filter( 'perfcron_owner_resolved', static fn( $label, $hook ) => 'perfcron_test_flood' === $hook ? 'Plugin: Flooder' : $label, 10, 2 );

		$result = ( new EventCountCheck( $this->events( 'perfcron_test_flood', 1000 ), new OwnerResolver() ) )->run();

		$this->assertSame( 'event_count', $result->id );
		$this->assertSame( 'warn', $result->status );
		$this->assertStringContainsString( 'perfcron_test_flood', $result->cause );
		$this->assertStringContainsString( 'Plugin: Flooder', $result->cause );
		$this->assertStringContainsString( '1,000', $result->cause );
		$this->assertNotSame( '', $result->fix );
		$this->assertSame(
			array(
				array(
					'hook'  => 'perfcron_test_flood',
					'owner' => 'Plugin: Flooder',
					'count' => 1000,
				),
			),
			$result->details['hooks']
		);
	}

	public function test_999_single_events_pass(): void {
		$result = ( new EventCountCheck( $this->events( 'perfcron_test_flood', 999 ), new OwnerResolver() ) )->run();

		$this->assertSame( 'pass', $result->status );
	}

	public function test_recurring_events_are_not_counted(): void {
		$events = array_merge( $this->events( 'perfcron_test_flood', 999 ), $this->events( 'perfcron_test_flood', 5, true ) );

		$result = ( new EventCountCheck( $events, new OwnerResolver() ) )->run();

		$this->assertSame( 'pass', $result->status );
	}

	public function test_counts_are_per_hook(): void {
		$events = array_merge( $this->events( 'hook_a', 600 ), $this->events( 'hook_b', 600 ) );

		$this->assertSame( 'pass', ( new EventCountCheck( $events, new OwnerResolver() ) )->run()->status );
	}

	public function test_a_hook_with_no_callbacks_is_named_as_orphaned(): void {
		$result = ( new EventCountCheck( $this->events( 'perfcron_nobody_home', 1200 ), new OwnerResolver() ) )->run();

		$this->assertSame( 'warn', $result->status );
		$this->assertStringContainsString( 'Orphaned', $result->cause );
		$this->assertSame( 1200, $result->details['hooks'][0]['count'] );
	}
}
