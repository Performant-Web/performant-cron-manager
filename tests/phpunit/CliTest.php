<?php
/**
 * SPEC §9 component 14: the data behind `wp performant-cron status` and `events`.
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
 * The WP_CLI calls are thin wrappers (checked by hand in wp-env); everything decided lives in plain methods tested here.
 */
class CliTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
		delete_option( 'perfcron_last_tick' );
		delete_option( 'perfcron_paused_hooks' );
		remove_all_actions( 'perfcron_test_handled' );
		add_action( 'perfcron_test_handled', static function (): void {} );
	}

	private function cli(): Cli {
		return new Cli( new CronReader(), new OwnerResolver() );
	}

	public function test_status_is_unknown_before_any_tick_and_does_not_fail(): void {
		$status = $this->cli()->status_report();
		$this->assertSame( 'unknown', $status['state'] );
		$this->assertSame( 'never', $status['last_run'] );
		$this->assertFalse( $this->cli()->status_is_failing( $status ) );
	}

	public function test_status_ok_after_a_recent_tick(): void {
		update_option( 'perfcron_last_tick', time() - 120, true );
		$status = $this->cli()->status_report();
		$this->assertSame( 'ok', $status['state'] );
		$this->assertStringContainsString( '2 minutes ago', $status['last_run'] );
		$this->assertFalse( $this->cli()->status_is_failing( $status ) );
	}

	public function test_status_stopped_when_the_last_tick_is_older_than_the_setting(): void {
		update_option( 'perfcron_last_tick', time() - 5 * HOUR_IN_SECONDS, true );
		$status = $this->cli()->status_report();
		$this->assertSame( 'stopped', $status['state'] );
		$this->assertTrue( $this->cli()->status_is_failing( $status ) );
	}

	public function test_status_counts_events_by_state_and_names_the_next_one(): void {
		wp_schedule_single_event( time() - 3600, 'perfcron_test_handled', array( 'late' ) );
		wp_schedule_single_event( time() + 3600, 'perfcron_test_handled', array( 'held' ) );
		wp_schedule_single_event( time() + 7200, 'perfcron_test_nobody' );
		update_option( 'perfcron_paused_hooks', array( CronReader::pause_key( 'perfcron_test_handled', array( 'held' ) ) ), false );

		$status = $this->cli()->status_report();
		$this->assertSame( 3, $status['events'] );
		$this->assertSame( 1, $status['overdue'] );
		$this->assertSame( 1, $status['paused'] );
		$this->assertSame( 1, $status['orphaned'] );
		$this->assertSame( 'perfcron_test_nobody', $status['next_event'], 'Paused and overdue events are not "next".' );
		$this->assertStringContainsString( 'ago', $status['oldest_overdue'] );
	}

	public function test_status_reports_the_cron_constants(): void {
		$status = $this->cli()->status_report();
		$this->assertSame( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'yes' : 'no', $status['wp_cron_disabled'] );
		$this->assertSame( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ? 'yes' : 'no', $status['alternate_wp_cron'] );
	}

	public function test_events_rows_are_soonest_first_with_owner_and_status(): void {
		wp_schedule_event( time() + 3600, 'hourly', 'perfcron_test_handled', array( 'x' ) );
		wp_schedule_single_event( time() - 600, 'perfcron_test_nobody' );

		$result = $this->cli()->event_rows( array(), 100 );
		$this->assertSame( 2, $result['total'] );
		$this->assertSame( array( 'perfcron_test_nobody', 'perfcron_test_handled' ), array_column( $result['rows'], 'hook' ) );

		$this->assertSame( 'orphaned', $result['rows'][0]['status'] );
		$this->assertSame( 'orphaned', $result['rows'][0]['owner_type'] );
		$this->assertSame( 'plugin', $result['rows'][1]['owner_type'] );
		$this->assertSame( 'scheduled', $result['rows'][1]['status'] );
		$this->assertSame( 'hourly', $result['rows'][1]['schedule'] );
		$this->assertSame( HOUR_IN_SECONDS, $result['rows'][1]['interval'] );
		$this->assertSame( array( 'x' ), $result['rows'][1]['args'] );
		$this->assertSame( '', $result['rows'][0]['schedule'], 'One-off events have no schedule.' );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $result['rows'][1]['next_run_gmt'] );
		$this->assertStringStartsWith( 'in ', $result['rows'][1]['next_run_relative'] );
	}

	public function test_events_filters_by_status_owner_and_hook(): void {
		wp_schedule_single_event( time() + 60, 'perfcron_test_handled' );
		wp_schedule_single_event( time() + 61, 'perfcron_test_nobody' );
		wp_schedule_single_event( time() + 62, 'wp_version_check' );

		$this->assertSame( 1, $this->cli()->event_rows( array( 'status' => 'orphaned' ), 100 )['total'] );
		$this->assertSame( 1, $this->cli()->event_rows( array( 'owner' => 'core' ), 100 )['total'] );
		$this->assertSame( 1, $this->cli()->event_rows( array( 'hook' => 'NOBODY' ), 100 )['total'] );
		$this->assertSame( 0, $this->cli()->event_rows( array( 'status' => 'paused' ), 100 )['total'] );
	}

	public function test_events_limit_caps_rows_but_keeps_the_total_and_zero_means_all(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			wp_schedule_single_event( time() + 60 + $i, 'perfcron_test_handled', array( $i ) );
		}
		$capped = $this->cli()->event_rows( array(), 2 );
		$this->assertSame( 5, $capped['total'] );
		$this->assertCount( 2, $capped['rows'] );
		$this->assertCount( 5, $this->cli()->event_rows( array(), 0 )['rows'] );
	}

	public function test_events_rejects_an_unknown_status_or_owner_naming_the_choices(): void {
		try {
			$this->cli()->event_rows( array( 'status' => 'late' ), 100 );
			$this->fail( 'Expected an exception.' );
		} catch ( InvalidArgumentException $e ) {
			$this->assertStringContainsString( 'overdue', $e->getMessage() );
			$this->assertStringContainsString( 'late', $e->getMessage() );
		}
		$this->expectException( InvalidArgumentException::class );
		$this->cli()->event_rows( array( 'owner' => 'nobody-knows' ), 100 );
	}

	public function test_args_render_as_json_for_text_formats(): void {
		wp_schedule_single_event( time() + 60, 'perfcron_test_handled', array( 'a', 2 ) );
		$row = $this->cli()->event_rows( array(), 100 )['rows'][0];
		$this->assertSame( '["a",2]', Cli::display_row( $row, false )['args'] );
		$this->assertSame( array( 'a', 2 ), Cli::display_row( $row, true )['args'] );
	}
}
