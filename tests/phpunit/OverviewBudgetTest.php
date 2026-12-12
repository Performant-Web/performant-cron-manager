<?php
/**
 * SPEC §8 F1 and §10: on the large fixture (10,000 cron events, 200,000 Action Scheduler rows)
 * the overview renders in at most 1.5 s server time with at most 25 queries.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use ActionScheduler;
use Performant\CronManager\ActionSchedulerAdapter;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\OverviewScreen;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\Tests\Fixtures\Builder;
use Performant\CronManager\TickRecorder;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/Builder.php';

/**
 * Times the overview's server work (every count and check, then the HTML) on the large fixture.
 */
class OverviewBudgetTest extends WP_UnitTestCase {

	private const CRON_EVENTS = 10000;

	private const AS_ROWS = 200000;

	private const MAX_MS = 1500.0;

	private const MAX_QUERIES = 25;

	/**
	 * Fixture builder.
	 *
	 * @var Builder
	 */
	private Builder $builder;

	/**
	 * Run log.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	public function set_up() {
		parent::set_up();
		$this->assertTrue( class_exists( ActionScheduler::class ), 'Action Scheduler is installed in the dev image and CI' );
		global $wpdb;
		$this->log = new RunLog( $wpdb );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		update_option( TickRecorder::LAST_TICK_OPTION, time() - 60, true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->builder = new Builder();
		$this->builder->reset();
		$this->builder->cron_events( self::CRON_EVENTS );
		$this->builder->action_scheduler_rows( self::AS_ROWS );
	}

	public function tear_down() {
		$this->builder->reset();
		parent::tear_down();
		$this->log->drop_table();
	}

	public function test_overview_on_the_large_fixture_stays_within_budget(): void {
		global $wpdb;
		$this->assertSame( self::CRON_EVENTS, $this->builder->count_cron_events() );
		$this->assertSame( self::AS_ROWS, $this->builder->count_action_scheduler_rows() );
		// Cold caches, as on a real page load: nothing from building the fixture helps the screen.
		wp_cache_flush();

		$screen  = new OverviewScreen( new CronReader(), new OwnerResolver(), $this->log, new ActionSchedulerAdapter() );
		$queries = $wpdb->num_queries;
		$start   = hrtime( true );
		ob_start();
		$screen->render();
		$html = (string) ob_get_clean();
		$ms   = ( hrtime( true ) - $start ) / 1e6;
		$used = $wpdb->num_queries - $queries;

		$this->assertStringContainsString( 'perfcron-overview', $html );
		$this->assertLessThanOrEqual( self::MAX_QUERIES, $used, sprintf( 'The overview ran %d queries.', $used ) );
		$this->assertLessThanOrEqual( self::MAX_MS, $ms, sprintf( 'The overview took %.0f ms.', $ms ) );
	}
}
