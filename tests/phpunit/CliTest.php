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
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\OwnerResolver;
use WP_UnitTestCase;

/**
 * The commands are thin renderers; these tests pin what they report.
 */
class CliTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
		delete_option( 'perfcron_last_tick' );
		remove_all_actions( 'perfcron_test_handled' );
		add_action( 'perfcron_test_handled', static function (): void {} );
	}

	private function cli(): Cli {
		global $wpdb;
		return new Cli( new CronReader(), new OwnerResolver(), new RunLog( $wpdb ) );
	}

	public function test_events_lists_soonest_first_with_owner_status_and_utc_time(): void {
		$later = time() + 7200;
		wp_schedule_event( $later, 'hourly', 'perfcron_test_handled', array( 'x' ) );
		wp_schedule_single_event( time() - 600, 'perfcron_test_nobody' );

		$report = $this->cli()->events_report( array() );

		$this->assertSame( 2, $report['total'] );
		$this->assertSame( array( 'perfcron_test_nobody', 'perfcron_test_handled' ), array_column( $report['rows'], 'hook' ) );
		$this->assertSame( 'orphaned', $report['rows'][0]['status'] );
		$this->assertSame( 'orphaned', $report['rows'][0]['owner'] );
		$this->assertSame( 'scheduled', $report['rows'][1]['status'] );
		$this->assertSame( 'hourly', $report['rows'][1]['schedule'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $later ), $report['rows'][1]['next_run_gmt'] );
		$this->assertSame( $later, $report['rows'][1]['next_run'] );
		$this->assertSame( array( 'x' ), $report['rows'][1]['args'] );
		$this->assertStringContainsString( 'ago', $report['rows'][0]['next_run_relative'] );
		$this->assertStringStartsWith( 'in ', $report['rows'][1]['next_run_relative'] );
	}

	public function test_one_off_events_have_no_schedule(): void {
		wp_schedule_single_event( time() + 60, 'perfcron_test_handled' );
		$report = $this->cli()->events_report( array() );
		$this->assertSame( 'once', $report['rows'][0]['schedule'] );
	}

	public function test_events_filters_by_status_owner_and_hook(): void {
		wp_schedule_single_event( time() + 60, 'perfcron_test_handled' );
		wp_schedule_single_event( time() - 60, 'perfcron_test_handled', array( 'late' ) );
		wp_schedule_single_event( time() + 60, 'perfcron_test_nobody' );

		$this->assertSame( 1, $this->cli()->events_report( array( 'status' => 'overdue' ) )['total'] );
		$this->assertSame( 1, $this->cli()->events_report( array( 'owner' => 'orphaned' ) )['total'] );
		$this->assertSame( 2, $this->cli()->events_report( array( 'hook' => 'HANDLED' ) )['total'] );
		$this->assertSame( 0, $this->cli()->events_report( array( 'hook' => 'nothing_like_this' ) )['total'] );
	}

	public function test_limit_trims_rows_but_total_counts_every_match(): void {
		for ( $i = 1; $i <= 3; $i++ ) {
			wp_schedule_single_event( time() + $i * 60, 'perfcron_test_handled', array( $i ) );
		}
		$report = $this->cli()->events_report( array( 'limit' => 2 ) );
		$this->assertSame( 3, $report['total'] );
		$this->assertCount( 2, $report['rows'] );
	}

	public function test_rejects_unknown_status_owner_and_bad_limit(): void {
		foreach ( array( array( 'status' => 'sleeping' ), array( 'owner' => 'aliens' ), array( 'limit' => '0' ), array( 'limit' => 'abc' ) ) as $filters ) {
			try {
				$this->cli()->events_report( $filters );
				$this->fail( 'Expected InvalidArgumentException for ' . wp_json_encode( $filters ) );
			} catch ( InvalidArgumentException $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
		}
	}

	public function test_status_reports_counts_next_event_and_last_tick(): void {
		update_option( 'perfcron_last_tick', time() - 180 );
		wp_schedule_single_event( time() - 60, 'perfcron_test_handled', array( 'late' ) );
		wp_schedule_single_event( time() + 600, 'perfcron_test_nobody' );

		$status = $this->cli()->status_report();

		$this->assertSame( 2, $status['events'] );
		$this->assertSame( 1, $status['overdue'] );
		$this->assertSame( 1, $status['orphaned'] );
		$this->assertSame( 0, $status['paused'] );
		$this->assertEqualsWithDelta( time() - 180, $status['last_tick'], 2 );
		$this->assertSame( 'pass', $status['verdict'] );
		$this->assertSame( 'perfcron_test_handled', $status['next_event']['hook'] );
	}

	public function test_status_fails_when_cron_has_stopped_and_names_the_cause(): void {
		update_option( 'perfcron_last_tick', time() - 10 * HOUR_IN_SECONDS );

		$status = $this->cli()->status_report();

		$this->assertSame( 'fail', $status['verdict'] );
		$failing = array_values( array_filter( $status['checks'], static fn( array $c ) => 'fail' === $c['status'] ) );
		$this->assertNotEmpty( $failing );
		$this->assertNotSame( '', $failing[0]['cause'] );
		$this->assertNotSame( '', $failing[0]['fix'] );
	}

	public function test_status_without_any_tick_or_events(): void {
		$status = $this->cli()->status_report();
		$this->assertSame( 0, $status['last_tick'] );
		$this->assertNull( $status['last_tick_gmt'] );
		$this->assertNull( $status['next_event'] );
		$this->assertContains( $status['verdict'], array( 'warn', 'fail' ), 'No tick on record is never a pass.' );
	}

	public function test_status_makes_no_http_request(): void {
		$calls = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$calls ) {
				++$calls;
				return $pre;
			}
		);
		$this->cli()->status_report();
		$this->assertSame( 0, $calls, 'status must stay fast: the loopback test belongs to diagnose.' );
	}
}
