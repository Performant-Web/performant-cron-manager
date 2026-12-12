<?php
/**
 * SPEC §9 #14 (Cli): wp performant-cron status and events.
 *
 * WP-CLI isn't loaded under PHPUnit, so tests/phpunit/doubles stands in for WP_CLI and its
 * Formatter: the tests check what each command hands WP-CLI to print, and its exit code.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Cli;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\OwnerResolver;
use WP_CLI;
use WP_CLI\ExitException;
use WP_CLI\Formatter;
use WP_UnitTestCase;

/**
 * Covers Cli.
 */
class CliTest extends WP_UnitTestCase {

	/**
	 * Run log the commands read.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	public function set_up() {
		parent::set_up();
		global $wpdb;
		WP_CLI::reset();
		Formatter::$last = null;
		_set_cron_array( array() );
		delete_option( 'perfcron_paused_hooks' );
		remove_all_actions( 'perfcron_test_handled' );
		add_action( 'perfcron_test_handled', static function (): void {} );
		// A real table, as in RunLogTest: DDL commits, so tear_down drops it.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log = new RunLog( $wpdb );
		$this->log->create_table();
	}

	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'perfcron_diagnosis_checks' );
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * Keep only the last-tick check, so DISABLE_WP_CRON on the test site doesn't decide the verdict.
	 */
	private function only_last_tick_check(): void {
		add_filter(
			'perfcron_diagnosis_checks',
			static fn( array $checks ): array => array_values( array_filter( $checks, static fn( $check ): bool => $check instanceof \Performant\CronManager\Diagnosis\LastTickCheck ) )
		);
	}

	private function cli(): Cli {
		return new Cli( new CronReader(), new OwnerResolver(), $this->log );
	}

	/**
	 * Run `wp performant-cron status` and return the item it printed and its exit code.
	 *
	 * @param array<string, string> $assoc_args Options.
	 * @return array{0: array<string, mixed>, 1: int}
	 */
	private function status( array $assoc_args = array() ): array {
		$code = 0;
		try {
			$this->cli()->status( array(), $assoc_args );
		} catch ( ExitException $exit ) {
			$code = (int) $exit->getCode();
		}
		$this->assertNotNull( Formatter::$last, 'status printed nothing' );
		return array( (array) Formatter::$last->item, $code );
	}

	/**
	 * Run `wp performant-cron events` and return the rows it printed.
	 *
	 * @param array<string, string> $assoc_args Options.
	 * @return array<int, array<string, mixed>>
	 */
	private function events( array $assoc_args = array() ): array {
		$this->cli()->events( array(), $assoc_args );
		$this->assertNotNull( Formatter::$last, 'events printed nothing' );
		return (array) Formatter::$last->items;
	}

	public function test_registers_one_command_whose_only_subcommands_are_the_public_methods(): void {
		Cli::register( $this->cli() );

		$this->assertInstanceOf( Cli::class, WP_CLI::$commands['performant-cron'] );
		// WP-CLI turns every public, non-static method into a subcommand.
		$subcommands = array();
		foreach ( ( new \ReflectionClass( Cli::class ) )->getMethods( \ReflectionMethod::IS_PUBLIC ) as $method ) {
			if ( ! $method->isStatic() && ! str_starts_with( $method->getName(), '__' ) ) {
				$subcommands[] = $method->getName();
			}
		}
		sort( $subcommands );
		$this->assertSame( array( 'events', 'status' ), $subcommands );
	}

	public function test_status_of_a_healthy_site(): void {
		$this->only_last_tick_check();
		$tick = time() - 3 * MINUTE_IN_SECONDS;
		update_option( 'perfcron_last_tick', $tick );
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'perfcron_test_handled' );

		list( $item, $code ) = $this->status( array( 'format' => 'json' ) );

		$this->assertSame( 0, $code );
		$this->assertSame( 'pass', $item['status'] );
		$this->assertSame( 'Cron ran ' . human_time_diff( $tick ) . ' ago', $item['summary'] );
		$this->assertSame( '', $item['fix'] );
		$this->assertSame( $tick, $item['last_tick'] );
		$this->assertSame( human_time_diff( $tick ) . ' ago', $item['last_tick_ago'] );
		$this->assertSame( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON, $item['disable_wp_cron'] );
		$this->assertSame( 1, $item['events'] );
		$this->assertSame( 0, $item['overdue'] );
		$this->assertSame( '', $item['oldest_overdue'] );
		$this->assertSame( 'perfcron_test_handled in ' . human_time_diff( time() + HOUR_IN_SECONDS ), $item['next_event'] );
		$this->assertSame( 'ok', $item['run_log'] );
		$this->assertSame( 0, $item['failures_24h'] );
	}

	public function test_status_exits_1_and_says_why_when_cron_has_stopped(): void {
		$this->only_last_tick_check();
		update_option( 'perfcron_last_tick', time() - 3 * HOUR_IN_SECONDS );

		list( $item, $code ) = $this->status();

		$this->assertSame( 1, $code, 'A script or monitor can tell cron is broken from the exit code.' );
		$this->assertSame( 'fail', $item['status'] );
		$this->assertStringContainsString( 'Cron has not run for 3 hours', $item['summary'] );
		$this->assertStringContainsString( 'loopback', $item['fix'] );
	}

	public function test_status_never_makes_a_request(): void {
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'blocked', 'no' );
			}
		);
		update_option( 'perfcron_last_tick', time() - 60 );

		$this->status();

		$this->assertSame( 0, $requests, 'The spawn test (a loopback request) belongs to diagnose, not status.' );
	}

	public function test_status_counts_overdue_paused_and_orphaned_events(): void {
		update_option( 'perfcron_last_tick', time() - 60 );
		wp_schedule_single_event( time() - 2 * HOUR_IN_SECONDS, 'perfcron_test_handled', array( 'late' ) );
		wp_schedule_single_event( time() - 600, 'perfcron_test_handled', array( 'less late' ) );
		wp_schedule_single_event( time() + 600, 'perfcron_test_handled', array( 'held' ) );
		wp_schedule_single_event( time() + 900, 'perfcron_test_nobody' );
		update_option( 'perfcron_paused_hooks', array( CronReader::pause_key( 'perfcron_test_handled', array( 'held' ) ) ), false );

		list( $item ) = $this->status( array( 'format' => 'json' ) );

		$this->assertSame( 4, $item['events'] );
		$this->assertSame( 2, $item['overdue'] );
		$this->assertSame( 1, $item['paused'] );
		$this->assertSame( 1, $item['orphaned'] );
		$this->assertSame( 'perfcron_test_handled, ' . human_time_diff( time() - 2 * HOUR_IN_SECONDS ) . ' late', $item['oldest_overdue'] );
	}

	public function test_status_counts_runs_and_failures_of_the_last_24_hours(): void {
		update_option( 'perfcron_last_tick', time() - 60 );
		$row = array(
			'run_id'     => 'abcdef0123456789',
			'hook'       => 'perfcron_test_handled',
			'started_at' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			'status'     => 'ok',
			'context'    => 'cron',
		);
		$this->log->record( $row );
		$this->log->record( array_merge( $row, array( 'status' => 'failed' ) ) );
		$this->log->record( array_merge( $row, array( 'status' => 'failed' ) ) );
		$this->log->record(
			array_merge(
				$row,
				array(
					'status'     => 'failed',
					'started_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ),
				)
			)
		);

		list( $item ) = $this->status( array( 'format' => 'json' ) );

		$this->assertSame( 3, $item['runs_24h'] );
		$this->assertSame( 2, $item['failures_24h'] );
	}

	public function test_status_says_so_when_the_run_log_table_is_missing(): void {
		update_option( 'perfcron_last_tick', time() - 60 );
		$this->log->drop_table();

		list( $item, $code ) = $this->status( array( 'format' => 'json' ) );

		$this->assertSame( 0, $code, 'Cron itself still works.' );
		$this->assertSame( 'missing', $item['run_log'] );
		$this->assertNull( $item['failures_24h'] );
		$this->assertContains( array( 'warning', 'Run log unavailable: table missing. Deactivate and activate the plugin to create it again.' ), WP_CLI::$messages );
	}

	public function test_status_table_shows_yes_and_no_instead_of_1_and_blank(): void {
		$this->only_last_tick_check();
		update_option( 'perfcron_last_tick', 0 );

		list( $item, $code ) = $this->status();

		$this->assertSame( 0, $code, 'No tick yet is a warning, not a failure.' );
		$this->assertSame( 'warn', $item['status'] );
		$this->assertSame( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'yes' : 'no', $item['disable_wp_cron'] );
		$this->assertSame( 'never', $item['last_tick_ago'] );
		$this->assertSame( 0, $item['last_tick'] );
	}

	public function test_status_passes_field_and_format_to_wp_cli(): void {
		update_option( 'perfcron_last_tick', time() - 60 );

		$this->status(
			array(
				'field'  => 'status',
				'format' => 'json',
			)
		);

		$this->assertSame( 'status', Formatter::$last->args['field'] );
		$this->assertSame( 'json', Formatter::$last->args['format'] );
	}

	public function test_events_lists_every_event_with_owner_status_and_times(): void {
		$next = time() + HOUR_IN_SECONDS;
		wp_schedule_event( $next, 'hourly', 'perfcron_test_handled', array( 'x' ) );
		$past = time() - 600;
		wp_schedule_single_event( $past, 'perfcron_test_nobody' );

		$rows = $this->events();

		$this->assertSame( array( 'hook', 'owner', 'recurrence', 'next_run', 'next_run_relative', 'status', 'args' ), Formatter::$last->args['fields'] );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'perfcron_test_nobody', $rows[0]['hook'], 'Soonest first.' );
		$this->assertSame( 'orphaned', $rows[0]['status'] );
		$this->assertSame( 'Non-repeating', $rows[0]['recurrence'] );
		$this->assertSame( human_time_diff( $past ) . ' ago', $rows[0]['next_run_relative'] );

		$this->assertSame( 'scheduled', $rows[1]['status'] );
		$this->assertSame( 'plugin', $rows[1]['owner_type'] );
		$this->assertStringStartsWith( 'Plugin: ', $rows[1]['owner'] );
		$this->assertSame( 'Once Hourly', $rows[1]['recurrence'] );
		$this->assertSame( 'hourly', $rows[1]['schedule'] );
		$this->assertSame( HOUR_IN_SECONDS, $rows[1]['interval'] );
		$this->assertSame( $next, $rows[1]['timestamp'] );
		$this->assertSame( wp_date( 'Y-m-d H:i:s T', $next ), $rows[1]['next_run'] );
		$this->assertSame( 'in ' . human_time_diff( $next ), $rows[1]['next_run_relative'] );
		$this->assertSame( array( 'x' ), $rows[1]['args'] );
		$this->assertStringContainsString( ':perfcron_test_handled:', $rows[1]['key'] );
	}

	public function test_events_filters_by_status_owner_and_search(): void {
		wp_schedule_single_event( time() - 600, 'perfcron_test_handled', array( 'late' ) );
		wp_schedule_single_event( time() + 600, 'perfcron_test_handled', array( 'soon' ) );
		wp_schedule_single_event( time() + 900, 'perfcron_test_nobody' );

		$this->assertSame( array( array( 'late' ) ), array_column( $this->events( array( 'status' => 'overdue' ) ), 'args' ) );
		$this->assertSame( array( 'perfcron_test_nobody' ), array_column( $this->events( array( 'owner' => 'orphaned' ) ), 'hook' ) );
		$this->assertCount( 1, $this->events( array( 'search' => 'NOBODY' ) ), 'Search ignores case.' );
		$this->assertSame( array(), $this->events( array( 'search' => 'nothing_like_this' ) ) );
	}

	public function test_events_passes_fields_and_format_to_wp_cli(): void {
		wp_schedule_single_event( time() + 600, 'perfcron_test_handled' );

		$this->events(
			array(
				'fields' => 'hook,timestamp',
				'format' => 'csv',
			)
		);

		$this->assertSame( array( 'hook', 'timestamp' ), Formatter::$last->args['fields'] );
		$this->assertSame( 'csv', Formatter::$last->args['format'] );
	}

	public function test_events_rejects_an_unknown_status_or_owner(): void {
		foreach ( array( array( 'status' => 'late' ), array( 'owner' => 'someone' ) ) as $assoc_args ) {
			try {
				$this->events( $assoc_args );
				$this->fail( 'An unknown filter value must not list everything.' );
			} catch ( ExitException $exit ) {
				$this->assertSame( 1, $exit->getCode() );
			}
		}
	}
}
