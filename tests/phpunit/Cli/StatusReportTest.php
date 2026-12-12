<?php
/**
 * SPEC §9 #14 (Cli), §8 F1: the verdict and facts `wp performant-cron status` prints.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests\Cli;

use Performant\CronManager\Cli\StatusReport;
use Performant\CronManager\CronReader;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Diagnosis\Diagnosis;
use Performant\CronManager\Diagnosis\LastTickCheck;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\TickRecorder;
use WP_UnitTestCase;

/**
 * Covers the status verdict, its exit codes, the event counts and the run-log facts.
 */
class StatusReportTest extends WP_UnitTestCase {

	private const NOW         = 1_800_000_000;
	private const STALE_AFTER = 2 * HOUR_IN_SECONDS;

	/**
	 * Run log under test.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Start each test with a fresh table, as RunLogTest does.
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
		delete_option( TickRecorder::LAST_TICK_OPTION );
		delete_option( 'perfcron_paused_hooks' );
	}

	public function tear_down() {
		_set_cron_array( array() );
		delete_option( TickRecorder::LAST_TICK_OPTION );
		delete_option( 'perfcron_paused_hooks' );
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * The report for the stored last tick, with the real last-tick check.
	 *
	 * @return array<string, mixed>
	 */
	private function report(): array {
		$last_tick = (int) get_option( TickRecorder::LAST_TICK_OPTION, 0 );
		$diagnosis = new Diagnosis( new LastTickCheck( $last_tick, self::NOW, self::STALE_AFTER ) );
		return ( new StatusReport( new CronReader(), new OwnerResolver(), $this->log, $diagnosis ) )->build( self::NOW );
	}

	/**
	 * A run-log row with sensible defaults.
	 *
	 * @param string $status  ok or failed.
	 * @param int    $started Unix time.
	 */
	private function log_row( string $status, int $started ): void {
		$this->log->record(
			array(
				'run_id'      => 'abcdef0123456789',
				'hook'        => 'my_hook',
				'owner'       => 'my-plugin',
				'started_at'  => gmdate( 'Y-m-d H:i:s', $started ),
				'duration_ms' => 12,
				'peak_mem_kb' => 2048,
				'status'      => $status,
				'error'       => 'failed' === $status ? 'boom' : null,
				'context'     => 'cron',
			)
		);
	}

	/**
	 * A recent tick and nothing overdue: pass, exit 0, the tick in both forms.
	 */
	public function test_recent_tick_passes_with_exit_code_zero(): void {
		update_option( TickRecorder::LAST_TICK_OPTION, self::NOW - 60 );

		$report = $this->report();

		$this->assertSame( 'pass', $report['status'] );
		$this->assertSame( 0, StatusReport::exit_code( $report['status'] ) );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW - 60 ), $report['last_tick_gmt'] );
		$this->assertSame( human_time_diff( self::NOW - 60, self::NOW ) . ' ago', $report['last_tick_relative'] );
	}

	/**
	 * A tick older than the stale threshold: fail, exit 2, and the last-tick check says so.
	 */
	public function test_stale_tick_fails_with_exit_code_two(): void {
		update_option( TickRecorder::LAST_TICK_OPTION, self::NOW - 3 * HOUR_IN_SECONDS );

		$report = $this->report();

		$this->assertSame( 'fail', $report['status'] );
		$this->assertSame( 2, StatusReport::exit_code( $report['status'] ) );
		$this->assertContains( 'last_tick', array_column( $report['checks'], 'id' ) );
	}

	/**
	 * No tick recorded yet: warn, exit 1, and the time reads "never".
	 */
	public function test_no_tick_recorded_warns_with_exit_code_one(): void {
		$report = $this->report();

		$this->assertSame( 'warn', $report['status'] );
		$this->assertSame( 1, StatusReport::exit_code( $report['status'] ) );
		$this->assertNull( $report['last_tick_gmt'] );
		$this->assertSame( 'never', $report['last_tick_relative'] );
	}

	/**
	 * Paused wins over orphaned, so the paused single event counts once, as paused.
	 */
	public function test_counts_events_by_status(): void {
		_set_cron_array(
			array(
				self::NOW - 60   => array(
					'perfcron_test_due' => array(
						'sig-due' => array(
							'schedule' => false,
							'args'     => array(),
						),
					),
				),
				self::NOW + 3600 => array(
					'perfcron_test_once' => array(
						'sig-once' => array(
							'schedule' => false,
							'args'     => array(),
						),
					),
				),
			)
		);
		update_option( 'perfcron_paused_hooks', array( CronReader::pause_key( 'perfcron_test_once', array() ) ) );

		$events = $this->report()['events'];

		$this->assertSame(
			array(
				'total'     => 2,
				'scheduled' => 0,
				'overdue'   => 0,
				'paused'    => 1,
				'orphaned'  => 1,
			),
			$events
		);
	}

	/**
	 * Only failed runs from the last 24 hours count.
	 */
	public function test_counts_failed_runs_in_the_last_day(): void {
		$this->log_row( 'failed', self::NOW - HOUR_IN_SECONDS );
		$this->log_row( 'failed', self::NOW - 2 * DAY_IN_SECONDS );
		$this->log_row( 'ok', self::NOW - 60 );

		$this->assertSame( 1, $this->report()['failed_runs_24h'] );
	}

	/**
	 * A missing run-log table is reported as a failure, never hidden (SPEC §6.7).
	 */
	public function test_missing_run_log_table_fails_and_says_how_to_fix_it(): void {
		update_option( TickRecorder::LAST_TICK_OPTION, self::NOW - 60 );
		$this->log->drop_table();

		$report = $this->report();

		$this->assertSame( 'fail', $report['status'] );
		$this->assertNull( $report['failed_runs_24h'] );
		$check = array_values( array_filter( $report['checks'], static fn( array $c ) => 'run_log' === $c['id'] ) )[0];
		$this->assertSame( 'fail', $check['status'] );
		$this->assertNotSame( '', $check['fix'] );
	}

	/**
	 * Exit codes: 0 pass, 1 warn, 2 for fail and for a check that could not run.
	 */
	public function test_exit_codes(): void {
		$this->assertSame( 0, StatusReport::exit_code( 'pass' ) );
		$this->assertSame( 1, StatusReport::exit_code( 'warn' ) );
		$this->assertSame( 2, StatusReport::exit_code( 'fail' ) );
		$this->assertSame( 2, StatusReport::exit_code( 'error' ) );
	}
}
