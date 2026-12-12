<?php
/**
 * SPEC §8 F1, §9 #14 (wp performant-cron status): the overview rows, the overall status and the exit code.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\CronReader;
use Performant\CronManager\EventTable;
use Performant\CronManager\Diagnosis\Diagnosis;
use Performant\CronManager\Diagnosis\LastTickCheck;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\StatusReport;
use Performant\CronManager\TickRecorder;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers StatusReport, the data behind `wp performant-cron status`.
 */
class StatusReportTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
		delete_option( TickRecorder::LAST_TICK_OPTION );
		delete_option( 'perfcron_paused_hooks' );
		add_action( 'perfcron_test_handled', static function (): void {} );
	}

	public function tear_down() {
		remove_all_actions( 'perfcron_test_handled' );
		remove_all_filters( 'pre_http_request' );
		_set_cron_array( array() );
		delete_option( TickRecorder::LAST_TICK_OPTION );
		delete_option( 'perfcron_paused_hooks' );
		parent::tear_down();
	}

	/**
	 * Build the report with the given checks, or the last-tick check alone. Only that check is
	 * injected, because the test suite defines DISABLE_WP_CRON, which would fail every no-tick case.
	 *
	 * @param Diagnosis|null $diagnosis Checks to use.
	 * @return array{status: string, rows: array<int, array{item: string, value: int|string}>}
	 */
	private function report( ?Diagnosis $diagnosis = null ): array {
		$now = time();

		$diagnosis ??= new Diagnosis( new LastTickCheck( (int) get_option( TickRecorder::LAST_TICK_OPTION, 0 ), $now, 2 * HOUR_IN_SECONDS ) );
		return ( new StatusReport( new EventTable( new CronReader(), new OwnerResolver() ), $diagnosis, $now ) )->build();
	}

	/**
	 * Values by item name.
	 *
	 * @param array{status: string, rows: array<int, array{item: string, value: int|string}>} $report Report.
	 * @return array<string, int|string>
	 */
	private function values( array $report ): array {
		return array_column( $report['rows'], 'value', 'item' );
	}

	public function test_a_healthy_site_passes_and_exits_zero(): void {
		update_option( TickRecorder::LAST_TICK_OPTION, time() - 60 );

		$report = $this->report();
		$values = $this->values( $report );

		$this->assertSame( 'pass', $report['status'] );
		$this->assertSame( '1 minute ago', $values['last_run'] );
		$this->assertSame( 'pass', $values['check:last_tick'] );
		$this->assertArrayNotHasKey( 'cause:last_tick', $values );
		$this->assertSame( 0, StatusReport::exit_code( $report['status'] ) );
	}

	public function test_a_stale_tick_fails_with_cause_and_fix_and_exits_one(): void {
		update_option( TickRecorder::LAST_TICK_OPTION, time() - 3 * HOUR_IN_SECONDS );

		$report = $this->report();
		$values = $this->values( $report );

		$this->assertSame( 'fail', $report['status'] );
		$this->assertSame( 'fail', $values['check:last_tick'] );
		$this->assertNotEmpty( $values['cause:last_tick'] );
		$this->assertNotEmpty( $values['fix:last_tick'] );
		$this->assertSame( 1, StatusReport::exit_code( $report['status'] ) );
	}

	public function test_no_recorded_tick_warns_and_exits_zero(): void {
		$report = $this->report();
		$values = $this->values( $report );

		$this->assertSame( 'warn', $report['status'] );
		$this->assertSame( 'never recorded', $values['last_run'] );
		$this->assertSame( 0, StatusReport::exit_code( $report['status'] ) );
	}

	public function test_counts_events_by_status(): void {
		update_option( TickRecorder::LAST_TICK_OPTION, time() - 60 );
		wp_schedule_single_event( time() + 600, 'perfcron_test_handled', array( 'later' ) );
		wp_schedule_single_event( time() - 600, 'perfcron_test_handled', array( 'late' ) );
		wp_schedule_single_event( time() - 600, 'perfcron_test_nobody' );

		$values = $this->values( $this->report() );

		$this->assertSame( 3, $values['events'] );
		$this->assertSame( 1, $values['events_scheduled'] );
		$this->assertSame( 1, $values['events_overdue'] );
		$this->assertSame( 0, $values['events_paused'] );
		$this->assertSame( 1, $values['events_orphaned'] );
	}

	public function test_passing_checks_list_no_cause_or_fix(): void {
		update_option( TickRecorder::LAST_TICK_OPTION, time() - 60 );

		$values = $this->values( $this->report() );

		$this->assertArrayNotHasKey( 'cause:last_tick', $values );
		$this->assertArrayNotHasKey( 'fix:last_tick', $values );
	}

	public function test_the_status_check_makes_no_http_request(): void {
		// A stale tick makes the spawn test the thing to avoid: `status` must not run it.
		update_option( TickRecorder::LAST_TICK_OPTION, time() - 3 * HOUR_IN_SECONDS );
		$calls = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$calls ) {
				++$calls;
				return new WP_Error( 'perfcron_test', 'no network in tests' );
			}
		);

		$this->report( Diagnosis::for_site( false ) );

		$this->assertSame( 0, $calls );
	}

	public function test_only_a_failing_site_exits_non_zero(): void {
		$this->assertSame( 0, StatusReport::exit_code( 'pass' ) );
		$this->assertSame( 0, StatusReport::exit_code( 'warn' ) );
		$this->assertSame( 0, StatusReport::exit_code( 'error' ) );
		$this->assertSame( 1, StatusReport::exit_code( 'fail' ) );
	}
}
