<?php
/**
 * SPEC §10 budget for the tick recorder: a cron request (or `wp cron event run --due-now`) with
 * 20 due hooks costs at most 5 ms and 3 queries per hook more than the same run without the recorder.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\RunActivity;
use Performant\CronManager\TickRecorder;
use WP_UnitTestCase;

/**
 * Times a simulated cron request with and without TickRecorder, on 20 due events.
 */
class TickRecorderBudgetTest extends WP_UnitTestCase {

	private const DUE_HOOKS = 20;

	private const MAX_MS_PER_HOOK = 5.0;

	private const MAX_QUERIES_PER_HOOK = 3;

	private const MAX_ACTIVITY_MS_PER_HOOK = 1.0;

	/**
	 * Requests timed for each variant. The median of several smooths out a noisy CI runner.
	 */
	private const ROUNDS = 15;

	/**
	 * The run log the recorder writes to.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * A real table (see TickRecorderTest::set_up), an empty cron array and 20 due events.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->log = new RunLog( $wpdb );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();

		_set_cron_array( array() );
		for ( $i = 0; $i < self::DUE_HOOKS; $i++ ) {
			$hook = 'perfcron_budget_hook_' . $i;
			// A little work per hook, so the request isn't empty; the same in both variants.
			add_action( $hook, static fn() => array_sum( range( 1, 200 ) ) );
			wp_schedule_single_event( time() - 60 - $i, $hook, array( $i ) );
		}
	}

	/**
	 * Remove the cron filter and the table.
	 */
	public function tear_down() {
		remove_filter( 'wp_doing_cron', '__return_true' );
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * The fixture is what the budget is about: 20 distinct hooks, all due.
	 */
	public function test_fixture_has_twenty_due_hooks(): void {
		$this->assertCount( self::DUE_HOOKS, $this->due_hooks() );
	}

	/**
	 * Both ways the recorder starts: a cron request, and `wp cron event run --due-now`.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function contexts(): array {
		return array(
			'cron request' => array( 'cron' ),
			'WP-CLI'       => array( 'cli' ),
		);
	}

	/**
	 * The recorder adds at most 3 queries per due hook, its batch write and prune included.
	 *
	 * @dataProvider contexts
	 *
	 * @param string $context How the recorder starts.
	 */
	public function test_query_budget_per_hook( string $context ): void {
		$baseline = $this->measure( null );
		$recorded = $this->measure( $context );

		$extra = $recorded['queries'] - $baseline['queries'];
		$this->assertLessThanOrEqual(
			self::MAX_QUERIES_PER_HOOK * self::DUE_HOOKS,
			$extra,
			sprintf( 'The recorder added %d queries for %d hooks.', $extra, self::DUE_HOOKS )
		);
		$this->assertCount( self::DUE_HOOKS, $this->log->recent(), 'Every due hook was logged.' );
		$this->assertSame( 1, $recorded['inserts'], 'The log write is a single INSERT.' );
	}

	/**
	 * The recorder adds at most 5 ms per due hook (median over several requests).
	 *
	 * @dataProvider contexts
	 *
	 * @param string $context How the recorder starts.
	 */
	public function test_time_budget_per_hook( string $context ): void {
		$baseline = array();
		$recorded = array();
		for ( $round = 0; $round < self::ROUNDS; $round++ ) {
			$baseline[] = $this->measure( null )['ms'];
			$recorded[] = $this->measure( $context )['ms'];
		}

		$extra = $this->median( $recorded ) - $this->median( $baseline );
		$this->assertLessThanOrEqual(
			self::MAX_MS_PER_HOOK * self::DUE_HOOKS,
			$extra,
			sprintf( 'The recorder added %.2f ms for %d hooks.', $extra, self::DUE_HOOKS )
		);
	}

	/**
	 * SPEC §10 F14: counting each run's activity adds no query and at most 1 ms per hook over F6. With
	 * no HTTP or mail in the hooks, RunActivity's whole cost on the recorder's path is the snapshot in
	 * start() and the difference in add_row(), so those are timed on their own, 20 hooks a request.
	 */
	public function test_activity_counting_adds_no_query_and_under_a_millisecond_per_hook(): void {
		global $wpdb;
		$recorded = $this->measure( 'cron' );
		$rows     = $this->log->recent();
		$this->assertSame( 1, $recorded['inserts'], 'The counts ride in the one batched INSERT.' );
		$this->assertNotNull( $rows[0]['query_count'], 'Counting was on.' );

		$activity = new RunActivity();
		$activity->listen();
		$times   = array();
		$queries = $wpdb->num_queries;
		for ( $round = 0; $round < self::ROUNDS; $round++ ) {
			$start = hrtime( true );
			for ( $i = 0; $i < self::DUE_HOOKS; $i++ ) {
				$activity->since( $activity->snapshot() );
			}
			$times[] = ( hrtime( true ) - $start ) / 1e6;
		}

		$this->assertSame( $queries, $wpdb->num_queries, 'Counting runs no query.' );
		$ms = $this->median( $times );
		$this->assertLessThanOrEqual( self::MAX_ACTIVITY_MS_PER_HOOK * self::DUE_HOOKS, $ms, sprintf( 'Counting added %.3f ms for %d hooks.', $ms, self::DUE_HOOKS ) );
	}

	/**
	 * One cron request: what wp-cron.php does with the due events, plus, when recording, everything
	 * the recorder does in that request (tick option, table check, bookends, owner lookup, batch
	 * write and prune at shutdown). Rescheduling is left out: it is the same in both variants.
	 *
	 * @param string|null $context `cron` or `cli` to record the run that way; null for no recorder.
	 * @return array{ms: float, queries: int, inserts: int}
	 */
	private function measure( ?string $context ): array {
		global $wpdb;
		$inserts = 0;
		$count   = static function ( string $sql ) use ( &$inserts ): string {
			$inserts += str_starts_with( ltrim( $sql ), 'INSERT INTO' ) && str_contains( $sql, 'perfcron_log' ) ? 1 : 0;
			return $sql;
		};
		add_filter( 'query', $count );
		// An older tick, so update_option() really writes, as it does once per real cron request.
		update_option( TickRecorder::LAST_TICK_OPTION, time() - 60, true );
		$recorder = $context ? new TickRecorder( $this->log, new OwnerResolver() ) : null;
		$queries  = $wpdb->num_queries;
		$start    = hrtime( true );

		if ( $recorder && 'cli' === $context ) {
			$recorder->start_cli_run( array(), array( 'due-now' => true ) );
		} elseif ( $recorder ) {
			add_filter( 'wp_doing_cron', '__return_true' );
			$recorder->record_tick();
			$recorder->maybe_upgrade_table();
			$recorder->watch_due_hooks();
		}
		foreach ( wp_get_ready_cron_jobs() as $events ) {
			foreach ( $events as $hook => $instances ) {
				foreach ( $instances as $event ) {
					do_action_ref_array( $hook, $event['args'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- runs the due events, as wp-cron.php does.
				}
			}
		}
		if ( $recorder ) {
			$recorder->write( null );
		}

		$result = array(
			'ms'      => ( hrtime( true ) - $start ) / 1e6,
			'queries' => $wpdb->num_queries - $queries,
			'inserts' => $inserts,
		);
		remove_filter( 'query', $count );
		if ( $recorder ) {
			remove_filter( 'wp_doing_cron', '__return_true' );
			$this->unwatch( $recorder );
		}
		return $result;
	}

	/**
	 * Take one recorder's bookends off the due hooks, so the next request starts clean.
	 *
	 * @param TickRecorder $recorder The recorder to remove.
	 */
	private function unwatch( TickRecorder $recorder ): void {
		foreach ( $this->due_hooks() as $hook ) {
			remove_action( $hook, array( $recorder, 'start' ), PHP_INT_MIN );
			remove_action( $hook, array( $recorder, 'finish' ), PHP_INT_MAX );
		}
	}

	/**
	 * Distinct hooks that are due now.
	 *
	 * @return string[]
	 */
	private function due_hooks(): array {
		$hooks = array();
		foreach ( wp_get_ready_cron_jobs() as $events ) {
			$hooks = array_merge( $hooks, array_keys( $events ) );
		}
		return array_values( array_unique( $hooks ) );
	}

	/**
	 * Median of a list of numbers.
	 *
	 * @param float[] $values Values.
	 */
	private function median( array $values ): float {
		sort( $values );
		$middle = intdiv( count( $values ), 2 );
		return count( $values ) % 2 ? $values[ $middle ] : ( $values[ $middle - 1 ] + $values[ $middle ] ) / 2;
	}
}
