<?php
/**
 * SPEC §9 #14 (Cli): what `wp performant-cron status` reports.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests\Cli;

use Performant\CronManager\Cli\StatusReport;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\OwnerResolver;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Cli\StatusReport.
 */
class StatusReportTest extends WP_UnitTestCase {

	/**
	 * HTTP requests seen during the test.
	 *
	 * @var int
	 */
	private int $requests = 0;

	public function set_up() {
		parent::set_up();
		global $wpdb;
		// A real table, as in RunLogTest: SHOW TABLES misses the test suite's temporary tables on MySQL.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		( new RunLog( $wpdb ) )->create_table();
		_set_cron_array( array() );
		delete_option( 'perfcron_last_tick' );
		remove_all_actions( 'perfcron_test_handled' );
		add_action( 'perfcron_test_handled', '__return_null' );
		$this->requests = 0;
		add_filter(
			'pre_http_request',
			function () {
				++$this->requests;
				return new WP_Error( 'blocked', 'No HTTP in this test.' );
			}
		);
	}

	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
		// After the rollback: DROP TABLE commits, which would keep the test's writes.
		global $wpdb;
		( new RunLog( $wpdb ) )->drop_table();
	}

	/**
	 * Build the report with a run log whose table may be missing.
	 *
	 * @param bool $table_exists Whether the run log table exists.
	 * @return array{fields: array<string, mixed>, problems: array<int, array<string, mixed>>}
	 */
	private function report( bool $table_exists = true ): array {
		global $wpdb;
		$db = $wpdb;
		if ( ! $table_exists ) {
			// Same connection, a prefix with no tables: the table is "missing" without dropping the real one.
			$db         = clone $wpdb;
			$db->prefix = 'perfcron_missing_';
		}
		return ( new StatusReport( new CronReader(), new OwnerResolver(), new RunLog( $db ) ) )->build();
	}

	public function test_healthy_site_passes_with_tick_and_event_counts(): void {
		$tick = time() - 180;
		update_option( 'perfcron_last_tick', $tick );
		wp_schedule_single_event( time() + 300, 'perfcron_test_handled' );
		wp_schedule_single_event( time() - HOUR_IN_SECONDS, 'perfcron_test_handled', array( 'late' ) );
		wp_schedule_single_event( time() + 600, 'perfcron_test_nobody' );

		$report = $this->report();
		$fields = $report['fields'];

		$this->assertSame( 'pass', $fields['status'] );
		$this->assertSame( wp_date( 'Y-m-d H:i:s T', $tick ), $fields['last_tick'] );
		$this->assertSame( '3 minutes ago', $fields['last_tick_relative'] );
		$this->assertEqualsWithDelta( 180, $fields['last_tick_age'], 2 );
		// The WordPress test suite defines DISABLE_WP_CRON; a recent tick means a server cron runs it.
		$this->assertSame( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON, $fields['disable_wp_cron'] );
		$this->assertFalse( $fields['alternate_wp_cron'] );
		$this->assertSame( 3, $fields['events'] );
		$this->assertSame( 1, $fields['overdue'] );
		$this->assertSame( 0, $fields['paused'] );
		$this->assertSame( 1, $fields['orphaned'] );
		$this->assertSame( 'perfcron_test_handled (in 5 minutes)', $fields['next_event'], 'The next event still to come, not the overdue one.' );
		$this->assertSame( 'ok', $fields['run_log'] );
		$this->assertSame( array(), $fields['problems'] );
		$this->assertSame( array(), $report['problems'] );
	}

	public function test_never_ran_is_a_problem_with_its_cause_and_fix(): void {
		$report = $this->report();

		$this->assertNotSame( 'pass', $report['fields']['status'] );
		$this->assertSame( 'never', $report['fields']['last_tick'] );
		$this->assertSame( 'never', $report['fields']['last_tick_relative'] );
		$this->assertNull( $report['fields']['last_tick_age'] );
		$this->assertSame( '', $report['fields']['next_event'] );
		$this->assertContains( 'last_tick', $report['fields']['problems'] );
		$by_id = array_column( $report['problems'], null, 'id' );
		$this->assertSame( 'warn', $by_id['last_tick']['status'] );
		$this->assertNotSame( '', $by_id['last_tick']['cause'] );
		$this->assertNotSame( '', $by_id['last_tick']['fix'] );
	}

	public function test_stopped_cron_fails(): void {
		update_option( 'perfcron_last_tick', time() - 5 * HOUR_IN_SECONDS );

		$report = $this->report();

		$this->assertSame( 'fail', $report['fields']['status'] );
		$this->assertContains( 'last_tick', $report['fields']['problems'] );
		$this->assertSame( $report['fields']['problems'], array_column( $report['problems'], 'id' ) );
	}

	public function test_missing_run_log_table_is_never_hidden(): void {
		update_option( 'perfcron_last_tick', time() - 60 );

		$report = $this->report( false );

		$this->assertSame( 'warn', $report['fields']['status'] );
		$this->assertSame( 'missing', $report['fields']['run_log'] );
		$this->assertSame( array( 'run_log' ), $report['fields']['problems'] );
		$this->assertStringContainsString( 'wp plugin activate performant-cron-manager', $report['problems'][0]['fix'] );
	}

	public function test_status_is_offline_and_read_only(): void {
		update_option( 'perfcron_last_tick', time() - 60 );
		wp_schedule_event( time() + 60, 'hourly', 'perfcron_test_handled' );
		$before = _get_cron_array();

		$this->report();

		$this->assertSame( 0, $this->requests, 'No loopback spawn test: that is `diagnose`.' );
		$this->assertSame( $before, _get_cron_array() );
	}
}
