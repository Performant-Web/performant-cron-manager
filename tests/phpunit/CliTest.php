<?php
/**
 * SPEC §7, §9 #14 (Cli): what `wp performant-cron status` and `events` report.
 *
 * The commands themselves only format these arrays through WP-CLI; tests/e2e/cli.spec.ts runs them for real.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Cli;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\OwnerResolver;
use WP_UnitTestCase;

/**
 * Covers Cli's report and rows.
 */
class CliTest extends WP_UnitTestCase {

	private const NOW = 1_800_000_000;

	/**
	 * Run log the command reads.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Requests the code under test tried to send.
	 *
	 * @var int
	 */
	private int $http_requests = 0;

	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->log = new RunLog( $wpdb );
		// A real table (see RunLogTest::set_up()).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();

		_set_cron_array( array() );
		delete_option( 'perfcron_paused_hooks' );
		remove_all_actions( 'perfcron_test_handled' );
		add_action( 'perfcron_test_handled', static function (): void {} );
		$this->http_requests = 0;
		add_filter(
			'pre_http_request',
			function () {
				++$this->http_requests;
				return new \WP_Error( 'blocked', 'No HTTP in CliTest.' );
			}
		);
	}

	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
		$this->log->drop_table();
	}

	private function cli(): Cli {
		return new Cli( new CronReader(), new OwnerResolver(), $this->log );
	}

	public function test_status_is_pass_when_cron_ran_recently_and_counts_events(): void {
		update_option( 'perfcron_last_tick', self::NOW - 180 );
		wp_schedule_single_event( self::NOW + 600, 'perfcron_test_handled', array( 'later' ) );
		wp_schedule_single_event( self::NOW - 600, 'perfcron_test_handled', array( 'late' ) );
		wp_schedule_single_event( self::NOW + 900, 'perfcron_test_handled', array( 'held' ) );
		wp_schedule_single_event( self::NOW + 60, 'perfcron_test_nobody' );
		update_option( 'perfcron_paused_hooks', array( CronReader::pause_key( 'perfcron_test_handled', array( 'held' ) ) ) );

		$report = $this->cli()->report( self::NOW );

		$this->assertSame( 'pass', $report['status'] );
		$this->assertSame( self::NOW - 180, $report['last_tick'] );
		$this->assertSame( human_time_diff( self::NOW - 180, self::NOW ) . ' ago', $report['last_tick_ago'] );
		$this->assertSame( wp_date( 'Y-m-d H:i:s T', self::NOW - 180 ), $report['last_tick_local'] );
		$this->assertSame( 2, $report['stopped_after_hours'] );
		// The WordPress test suite sets DISABLE_WP_CRON; with a recent run that still passes.
		$this->assertSame( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON, $report['disable_wp_cron'] );
		$this->assertSame( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON, $report['alternate_wp_cron'] );
		$this->assertSame( 4, $report['events'] );
		$this->assertSame( 1, $report['overdue'] );
		$this->assertSame( 1, $report['paused'] );
		$this->assertSame( 1, $report['orphaned'] );
		$this->assertSame( 0, $report['failed_24h'] );
		$this->assertSame( 'ok', $report['run_log'] );
		$this->assertSame( array(), $report['problems'] );
		$this->assertSame( 0, Cli::exit_code( $report ) );
	}

	public function test_status_never_sends_the_spawn_request(): void {
		$this->cli()->report( self::NOW );
		$this->assertSame( 0, $this->http_requests, 'status must stay read-only and fast: the spawn test runs cron (that is `diagnose`).' );
	}

	public function test_no_tick_yet_is_a_warning_with_the_cause_and_fix(): void {
		delete_option( 'perfcron_last_tick' );

		$report = $this->cli()->report( self::NOW );

		$this->assertSame( 0, $report['last_tick'] );
		$this->assertSame( 'never', $report['last_tick_ago'] );
		$this->assertSame( '', $report['last_tick_local'] );
		$problem = $this->problem( $report, 'last_tick' );
		$this->assertSame( 'warn', $problem['status'] );
		$this->assertNotSame( '', $problem['cause'] );
		$this->assertNotSame( '', $problem['fix'] );
		if ( ! $report['disable_wp_cron'] ) {
			$this->assertSame( 'warn', $report['status'] );
			$this->assertSame( 0, Cli::exit_code( $report ), 'A warning is not a failure.' );
		}
	}

	public function test_stopped_cron_fails_and_exits_non_zero(): void {
		update_option( 'perfcron_last_tick', self::NOW - 3 * HOUR_IN_SECONDS );

		$report = $this->cli()->report( self::NOW );

		$this->assertSame( 'fail', $report['status'] );
		$this->assertSame( 'fail', $this->problem( $report, 'last_tick' )['status'] );
		$this->assertStringContainsString( 'Cron has not run for 3 hours', $this->problem( $report, 'last_tick' )['cause'] );
		$this->assertSame( 1, Cli::exit_code( $report ) );
	}

	public function test_counts_failures_in_the_last_24_hours(): void {
		update_option( 'perfcron_last_tick', self::NOW - 60 );
		$this->log->record( $this->failed_row( self::NOW - HOUR_IN_SECONDS ) );
		$this->log->record( $this->failed_row( self::NOW - 2 * DAY_IN_SECONDS ) );

		$this->assertSame( 1, $this->cli()->report( self::NOW )['failed_24h'] );
	}

	public function test_a_missing_run_log_is_reported_not_hidden(): void {
		update_option( 'perfcron_last_tick', self::NOW - 60 );
		$this->log->drop_table();

		$report = $this->cli()->report( self::NOW );

		$this->assertSame( 'missing', $report['run_log'] );
		$this->assertNull( $report['failed_24h'] );
		$this->assertSame( 'warn', $report['status'] );
		$this->assertSame( array( 'run_log' ), array_column( $report['problems'], 'check' ) );
	}

	public function test_rows_have_owner_status_times_and_recurrence(): void {
		wp_schedule_event( self::NOW + 3600, 'hourly', 'perfcron_test_handled', array( 'x' ) );
		wp_schedule_single_event( self::NOW - 600, 'perfcron_test_nobody' );

		$rows = array_column( $this->cli()->rows( array(), self::NOW ), null, 'hook' );

		$handled = $rows['perfcron_test_handled'];
		$this->assertSame( 'scheduled', $handled['status'] );
		$this->assertSame( 'plugin', $handled['owner_type'] );
		$this->assertStringStartsWith( 'Plugin: ', $handled['owner'] );
		$this->assertSame( 'hourly', $handled['schedule'] );
		$this->assertSame( 'Once Hourly', $handled['recurrence'] );
		$this->assertSame( 3600, $handled['interval'] );
		$this->assertSame( self::NOW + 3600, $handled['timestamp'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW + 3600 ), $handled['next_run_gmt'] );
		$this->assertSame( wp_date( 'Y-m-d H:i:s', self::NOW + 3600 ), $handled['next_run'] );
		$this->assertSame( 'in 1 hour', $handled['next_run_relative'] );
		$this->assertSame( array( 'x' ), $handled['args'] );
		$this->assertNotSame( '', $handled['key'] );

		$orphan = $rows['perfcron_test_nobody'];
		$this->assertSame( 'orphaned', $orphan['status'] );
		$this->assertSame( 'orphaned', $orphan['owner_type'] );
		$this->assertSame( 'Once', $orphan['recurrence'] );
		$this->assertSame( '', $orphan['schedule'] );
		$this->assertSame( human_time_diff( self::NOW - 600, self::NOW ) . ' ago', $orphan['next_run_relative'] );
	}

	public function test_a_schedule_whose_plugin_is_gone_shows_its_interval(): void {
		_set_cron_array(
			array(
				self::NOW + 60 => array(
					'perfcron_test_handled' => array(
						md5( serialize( array() ) ) => array( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
							'schedule' => 'gone_schedule',
							'interval' => 900,
							'args'     => array(),
						),
					),
				),
			)
		);

		$this->assertSame( 'Every 900 seconds', $this->cli()->rows( array(), self::NOW )[0]['recurrence'] );
	}

	public function test_rows_filter_by_status_owner_type_or_slug_and_search(): void {
		wp_schedule_single_event( self::NOW + 60, 'perfcron_test_handled' );
		wp_schedule_single_event( self::NOW + 61, 'perfcron_test_nobody' );
		wp_schedule_single_event( self::NOW + 62, 'wp_version_check' );
		$cli  = $this->cli();
		$hook = static fn( array $filters ) => array_column( $cli->rows( $filters, self::NOW ), 'hook' );

		$this->assertSame( array( 'perfcron_test_nobody' ), $hook( array( 'status' => 'orphaned' ) ) );
		$this->assertSame( array( 'wp_version_check' ), $hook( array( 'owner' => 'core' ) ) );
		$this->assertSame( array( 'perfcron_test_nobody' ), $hook( array( 'owner' => 'orphaned' ) ) );
		$this->assertSame( array( 'perfcron_test_nobody' ), $hook( array( 'search' => 'NOBODY' ) ) );
		$this->assertCount( 3, $hook( array() ) );

		// The test callback lives in this test file, under the plugin's own folder.
		$slug = $cli->rows( array( 'search' => 'handled' ), self::NOW )[0]['owner_slug'];
		$this->assertSame( array( 'perfcron_test_handled' ), $hook( array( 'owner' => strtoupper( $slug ) ) ) );
	}

	public function test_a_warning_alone_exits_zero(): void {
		$this->assertSame( 0, Cli::exit_code( array( 'status' => 'warn' ) ) );
		$this->assertSame( 0, Cli::exit_code( array( 'status' => 'pass' ) ) );
		$this->assertSame( 0, Cli::exit_code( array( 'status' => 'error' ) ), 'A check that could not run says nothing about cron.' );
		$this->assertSame( 1, Cli::exit_code( array( 'status' => 'fail' ) ) );
	}

	/**
	 * The problem a check reported.
	 *
	 * @param array<string, mixed> $report Report.
	 * @param string               $check  Check id.
	 * @return array<string, string>
	 */
	private function problem( array $report, string $check ): array {
		$problems = array_column( $report['problems'], null, 'check' );
		$this->assertArrayHasKey( $check, $problems );
		return $problems[ $check ];
	}

	/**
	 * A failed run log row.
	 *
	 * @param int $started Start time.
	 * @return array<string, mixed>
	 */
	private function failed_row( int $started ): array {
		return array(
			'run_id'     => 'abcdef0123456789',
			'hook'       => 'perfcron_test_handled',
			'owner'      => 'performant-cron-manager',
			'started_at' => gmdate( 'Y-m-d H:i:s', $started ),
			'status'     => 'failed',
			'error'      => 'boom',
			'context'    => 'cron',
		);
	}
}
