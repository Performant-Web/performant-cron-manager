<?php
/**
 * The fixture builder (QUALITY.md §4): cron events and Action Scheduler rows that the real APIs can read back.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use ActionScheduler;
use Performant\CronManager\Tests\Fixtures\Builder;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/Builder.php';

/**
 * Covers tests/fixtures/Builder.php.
 */
class FixtureBuilderTest extends WP_UnitTestCase {

	/**
	 * Builder under test.
	 *
	 * @var Builder
	 */
	private Builder $builder;

	public function set_up() {
		parent::set_up();
		$this->builder = new Builder();
		$this->builder->reset();
	}

	public function test_cron_events_are_added_with_the_variety_the_screens_need() {
		$this->assertSame( 100, $this->builder->cron_events( 100 ) );

		$now        = time();
		$past_due   = 0;
		$recurring  = 0;
		$single     = 0;
		$args_kinds = array();
		foreach ( _get_cron_array() as $timestamp => $hooks ) {
			foreach ( $hooks as $hook => $events ) {
				if ( ! str_starts_with( $hook, Builder::HOOK_PREFIX ) ) {
					continue;
				}
				foreach ( $events as $event ) {
					$past_due += $timestamp < $now ? 1 : 0;
					if ( false === $event['schedule'] ) {
						++$single;
					} else {
						++$recurring;
						$this->assertArrayHasKey( 'interval', $event );
					}
					$args_kinds[ $this->args_kind( $event['args'] ) ] = true;
				}
			}
		}

		$this->assertGreaterThan( 0, $past_due, 'some events are past due' );
		$this->assertGreaterThan( 0, $recurring );
		$this->assertGreaterThan( 0, $single );
		$this->assertEqualsCanonicalizing( array( 'none', 'scalar', 'nested' ), array_keys( $args_kinds ) );
		$this->assertNotFalse( wp_next_scheduled( Builder::HOOK_PREFIX . 'shop_sync_inventory' ), 'WordPress reads them back' );
	}

	public function test_the_same_seed_builds_the_same_events() {
		$this->builder->cron_events( 50 );
		$first = $this->fixture_signature();

		$this->builder->reset();
		( new Builder() )->cron_events( 50 );

		$this->assertSame( $first, $this->fixture_signature() );
	}

	public function test_reset_removes_only_fixture_events() {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'other_plugin_daily_task' );
		$this->builder->cron_events( 20 );

		$this->builder->reset();

		$this->assertSame( 0, $this->builder->count_cron_events() );
		$this->assertNotFalse( wp_next_scheduled( 'other_plugin_daily_task' ) );
	}

	public function test_action_scheduler_rows_are_readable_by_action_scheduler() {
		$this->assertTrue( class_exists( ActionScheduler::class ), 'Action Scheduler is installed in wp-env (.wp-env.json)' );

		$this->assertSame( 1000, $this->builder->action_scheduler_rows( 1000 ) );

		$store    = ActionScheduler::store();
		$counts   = array();
		$statuses = array( 'pending', 'complete', 'failed', 'canceled', 'in-progress' );
		foreach ( $statuses as $status ) {
			$counts[ $status ] = (int) $store->query_actions(
				array(
					'status'   => $status,
					'search'   => Builder::HOOK_PREFIX, // Action Scheduler schedules a few actions of its own.
					'per_page' => -1,
				),
				'count'
			);
		}
		$this->assertSame( 1000, array_sum( $counts ) );
		foreach ( array( 'pending', 'complete', 'failed' ) as $status ) {
			$this->assertGreaterThan( 0, $counts[ $status ], "some $status actions" );
		}

		$past_due = (int) $store->query_actions(
			array(
				'status'       => 'pending',
				'search'       => Builder::HOOK_PREFIX,
				'date'         => as_get_datetime_object(),
				'date_compare' => '<=',
				'per_page'     => -1,
			),
			'count'
		);
		$this->assertGreaterThan( 0, $past_due, 'some pending actions are past due' );

		$failed = $store->query_actions(
			array(
				'status'   => 'failed',
				'search'   => Builder::HOOK_PREFIX,
				'per_page' => 1,
			)
		);
		$action = $store->fetch_action( (string) $failed[0] );
		$this->assertStringStartsWith( Builder::HOOK_PREFIX, $action->get_hook() );
		$this->assertNotNull( $action->get_schedule()->get_date() );
		$logs = ActionScheduler::logger()->get_logs( (int) $failed[0] );
		$this->assertNotEmpty( $logs, 'failed actions have log entries' );
	}

	public function test_reset_removes_fixture_action_scheduler_rows() {
		$this->builder->action_scheduler_rows( 200 );

		$this->builder->reset();

		$this->assertSame( 0, $this->builder->count_action_scheduler_rows() );
	}

	/**
	 * Which shape a cron event's args have.
	 *
	 * @param array<mixed> $args Event args.
	 */
	private function args_kind( array $args ): string {
		if ( array() === $args ) {
			return 'none';
		}
		foreach ( $args as $value ) {
			if ( is_array( $value ) ) {
				return 'nested';
			}
		}
		return 'scalar';
	}

	/**
	 * Hooks, schedules and args of the fixture events, without timestamps (they're relative to now).
	 *
	 * @return string[]
	 */
	private function fixture_signature(): array {
		$out = array();
		foreach ( _get_cron_array() as $hooks ) {
			foreach ( $hooks as $hook => $events ) {
				if ( str_starts_with( $hook, Builder::HOOK_PREFIX ) ) {
					foreach ( $events as $event ) {
						$out[] = $hook . '|' . wp_json_encode( $event['schedule'] ) . '|' . wp_json_encode( $event['args'] );
					}
				}
			}
		}
		sort( $out );
		return $out;
	}
}
