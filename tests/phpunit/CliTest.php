<?php
/**
 * SPEC §9 component 14 (Cli): the data behind `wp performant-cron status` and `events`.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use InvalidArgumentException;
use Performant\CronManager\Cli;
use Performant\CronManager\CronReader;
use Performant\CronManager\OwnerResolver;
use WP_UnitTestCase;

/**
 * The commands' glue (WP_CLI output, exit codes) is covered by tests/e2e/cli.spec.ts; this covers what they report.
 */
class CliTest extends WP_UnitTestCase {

	/**
	 * The commands under test.
	 *
	 * @var Cli
	 */
	private Cli $cli;

	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
		delete_option( 'perfcron_last_tick' );
		delete_option( 'perfcron_paused_hooks' );
		remove_all_actions( 'perfcron_test_handled' );
		add_action( 'perfcron_test_handled', static function (): void {} );
		$this->cli = new Cli( new CronReader(), new OwnerResolver() );
	}

	public function test_status_counts_events_by_status_and_finds_the_next_run(): void {
		$now = time();
		wp_schedule_event( $now + 3600, 'hourly', 'perfcron_test_handled' );
		wp_schedule_single_event( $now + 7200, 'perfcron_test_handled', array( 'later' ) );
		wp_schedule_single_event( $now - 600, 'perfcron_test_handled', array( 'late' ) );
		wp_schedule_single_event( $now + 60, 'perfcron_test_nobody' );

		$status = $this->cli->status_data( $now );

		$this->assertSame( 4, $status['events'] );
		$this->assertSame( 2, $status['scheduled'] );
		$this->assertSame( 1, $status['overdue'] );
		$this->assertSame( 1, $status['orphaned'] );
		$this->assertSame( 0, $status['paused'] );
		$this->assertSame( 1, $status['past_due'] );
		$this->assertSame( 'perfcron_test_nobody', $status['next_hook'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $now + 60 ), $status['next_run_gmt'] );
		$this->assertSame( 600, $status['oldest_overdue_age'] );
	}

	public function test_status_on_an_empty_site_has_nulls_not_notices(): void {
		$status = $this->cli->status_data( time() );

		$this->assertSame( 0, $status['events'] );
		$this->assertNull( $status['next_hook'] );
		$this->assertNull( $status['next_run_gmt'] );
		$this->assertNull( $status['oldest_overdue_age'] );
		$this->assertNull( $status['last_tick'] );
		$this->assertNull( $status['last_tick_gmt'] );
	}

	public function test_status_reports_the_last_tick_and_a_failing_diagnosis_when_it_is_stale(): void {
		$now = time();
		update_option( 'perfcron_last_tick', $now - 5 * HOUR_IN_SECONDS );

		$status = $this->cli->status_data( $now );

		$this->assertSame( $now - 5 * HOUR_IN_SECONDS, $status['last_tick'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $now - 5 * HOUR_IN_SECONDS ), $status['last_tick_gmt'] );
		$this->assertSame( 'fail', $status['diagnosis'] );
		$problems = array_column( $status['problems'], null, 'id' );
		$this->assertSame( 'fail', $problems['last_tick']['status'] );
		$this->assertNotSame( '', $problems['last_tick']['fix'] );
	}

	public function test_status_with_a_recent_tick_has_no_failure(): void {
		update_option( 'perfcron_last_tick', time() - 30 );

		$status = $this->cli->status_data( time() );

		$this->assertNotSame( 'fail', $status['diagnosis'] );
		$this->assertNotContains( 'last_tick', array_column( $status['problems'], 'id' ) );
	}

	public function test_status_never_makes_a_loopback_request(): void {
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$requests ) {
				++$requests;
				return $pre;
			}
		);

		$this->cli->status_data( time() );

		$this->assertSame( 0, $requests );
	}

	public function test_events_rows_have_owner_status_and_times(): void {
		$now = time();
		wp_schedule_event( $now + 3600, 'hourly', 'perfcron_test_handled', array( 'x', array( 'y' => 1 ) ) );
		wp_schedule_single_event( $now - 600, 'perfcron_test_nobody' );

		$rows = array_column( $this->cli->event_rows( array(), $now ), null, 'hook' );

		$this->assertSame( array( 'perfcron_test_nobody', 'perfcron_test_handled' ), array_keys( $rows ) );
		$late = $rows['perfcron_test_nobody'];
		$this->assertSame( 'orphaned', $late['status'] );
		$this->assertSame( 'orphaned', $late['owner'] );
		$this->assertSame( 'once', $late['schedule'] );
		$this->assertSame( $now - 600, $late['next_run'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $now - 600 ), $late['next_run_gmt'] );
		$this->assertSame( '10 minutes ago', $late['next_run_relative'] );
		$this->assertSame( '[]', $late['args'] );

		$hourly = $rows['perfcron_test_handled'];
		$this->assertSame( 'scheduled', $hourly['status'] );
		$this->assertSame( 'hourly', $hourly['schedule'] );
		$this->assertSame( HOUR_IN_SECONDS, $hourly['interval'] );
		$this->assertSame( 'in 1 hour', $hourly['next_run_relative'] );
		$this->assertSame( '["x",{"y":1}]', $hourly['args'] );
		$this->assertStringContainsString( ':perfcron_test_handled:', $hourly['key'] );
	}

	public function test_events_filters_by_status_owner_and_hook(): void {
		$now = time();
		wp_schedule_single_event( $now + 100, 'perfcron_test_handled', array( 'a' ) );
		wp_schedule_single_event( $now - 100, 'perfcron_test_handled', array( 'b' ) );
		wp_schedule_single_event( $now + 200, 'perfcron_test_nobody' );

		$this->assertCount( 1, $this->cli->event_rows( array( 'status' => 'overdue' ), $now ) );
		$this->assertCount( 1, $this->cli->event_rows( array( 'status' => 'orphaned' ), $now ) );
		$this->assertCount( 2, $this->cli->event_rows( array( 'hook' => 'TEST_HANDLED' ), $now ) );
		$this->assertCount( 1, $this->cli->event_rows( array( 'owner' => 'orphaned' ), $now ) );
		$this->assertCount( 0, $this->cli->event_rows( array( 'owner' => 'theme' ), $now ) );
		$this->assertCount( 1, $this->cli->event_rows( array( 'status' => 'scheduled', 'hook' => 'handled' ), $now ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
	}

	public function test_events_limit_keeps_the_soonest(): void {
		$now = time();
		foreach ( array( 300, 100, 200 ) as $offset ) {
			wp_schedule_single_event( $now + $offset, 'perfcron_test_handled', array( $offset ) );
		}

		$rows = $this->cli->event_rows( array( 'limit' => 2 ), $now );

		$this->assertSame( array( $now + 100, $now + 200 ), array_column( $rows, 'next_run' ) );
		$this->assertCount( 3, $this->cli->event_rows( array( 'limit' => 0 ), $now ) );
	}

	public function test_events_marks_paused_events(): void {
		wp_schedule_single_event( time() + 100, 'perfcron_test_handled', array( 'p' ) );
		update_option( 'perfcron_paused_hooks', array( CronReader::pause_key( 'perfcron_test_handled', array( 'p' ) ) ) );

		$this->assertSame( 'paused', $this->cli->event_rows( array(), time() )[0]['status'] );
	}

	public function test_events_rejects_an_unknown_status_or_owner_or_limit(): void {
		foreach ( array( array( 'status' => 'late' ), array( 'owner' => 'wizard' ), array( 'limit' => '-3' ), array( 'limit' => 'x' ) ) as $filters ) {
			try {
				$this->cli->event_rows( $filters, time() );
				$this->fail( 'Expected InvalidArgumentException for ' . wp_json_encode( $filters ) );
			} catch ( InvalidArgumentException $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
		}
	}

	public function test_events_does_not_change_the_cron_array(): void {
		wp_schedule_single_event( time() + 100, 'perfcron_test_handled' );
		$before = _get_cron_array();

		$this->cli->event_rows( array(), time() );
		$this->cli->status_data( time() );

		$this->assertSame( $before, _get_cron_array() );
	}
}
