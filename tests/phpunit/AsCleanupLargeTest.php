<?php
/**
 * SPEC §8 F5, §10: on 200,000 Action Scheduler rows, each clean-up batch takes ≤ 1 s.
 * Slow, so it runs only with PERFCRON_LARGE_FIXTURE=1 (the nightly run).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\ActionSchedulerAdapter;
use Performant\CronManager\Tests\Fixtures\Builder;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/Builder.php';

/**
 * Covers the clean-up budget on the large fixture.
 */
class AsCleanupLargeTest extends WP_UnitTestCase {

	private const ROWS    = 200000;
	private const BATCHES = 5;

	public function test_each_batch_takes_at_most_one_second(): void {
		if ( '1' !== getenv( 'PERFCRON_LARGE_FIXTURE' ) ) {
			$this->markTestSkipped( 'Needs the large fixture (PERFCRON_LARGE_FIXTURE=1, nightly).' );
		}
		$builder = new Builder();
		$builder->reset();
		$builder->action_scheduler_rows( self::ROWS );
		$adapter  = new ActionSchedulerAdapter();
		$statuses = ActionSchedulerAdapter::CLEANUP_STATUSES;
		$cutoff   = time();
		$before   = $adapter->cleanup_count( $statuses, $cutoff );

		for ( $i = 0; $i < self::BATCHES; $i++ ) {
			$started = microtime( true );
			$deleted = $adapter->cleanup_batch( $statuses, $cutoff );
			$seconds = microtime( true ) - $started;
			$this->assertSame( ActionSchedulerAdapter::CLEANUP_BATCH, $deleted );
			$this->assertLessThanOrEqual( 1.0, $seconds, sprintf( 'batch %d took %.2f s', $i + 1, $seconds ) );
		}
		$this->assertSame( $before - self::BATCHES * ActionSchedulerAdapter::CLEANUP_BATCH, $adapter->cleanup_count( $statuses, $cutoff ) );
		$builder->reset();
	}
}
