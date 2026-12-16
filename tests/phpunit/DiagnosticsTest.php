<?php
/**
 * SPEC §9 component 16: Cron Manager's sections of the Copy diagnostics block.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\ActionSchedulerAdapter;
use Performant\CronManager\Cli\StatusReport;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\Diagnostics;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\Plugin;
use Performant\CronManager\Tests\Fixtures\Builder;
use WP_Error;
use WP_UnitTestCase;

require_once __DIR__ . '/../fixtures/Builder.php';

/**
 * Covers Diagnostics.
 */
class DiagnosticsTest extends WP_UnitTestCase {

	private const SECTIONS = array( 'Settings', 'Cron', 'Action Scheduler', 'Problems', 'Last 20 log rows' );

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
		delete_option( 'perfcron_settings' );
		update_option( 'perfcron_last_tick', time() - 60 );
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
	 * The run log, on a prefix with no tables when $table_exists is false.
	 *
	 * @param bool $table_exists Whether the table exists.
	 */
	private function log( bool $table_exists = true ): RunLog {
		global $wpdb;
		$db = $wpdb;
		if ( ! $table_exists ) {
			$db         = clone $wpdb;
			$db->prefix = 'perfcron_missing_';
		}
		return new RunLog( $db );
	}

	/**
	 * Build the block.
	 *
	 * @param RunLog|null                 $log     Run log (default: the real table).
	 * @param ActionSchedulerAdapter|null $adapter Adapter (default: real detection).
	 */
	private function text( ?RunLog $log = null, ?ActionSchedulerAdapter $adapter = null ): string {
		$log  ??= $this->log();
		$status = new StatusReport( new CronReader(), new OwnerResolver(), $log );
		return ( new Diagnostics( $status, $adapter ?? new ActionSchedulerAdapter(), $log, Plugin::settings() ) )->text();
	}

	/**
	 * The lines of one section, by title.
	 *
	 * @param string $text  Block.
	 * @param string $title Section title.
	 * @return string[]
	 */
	private function section( string $text, string $title ): array {
		$parts = explode( "\n-- {$title} --\n", $text, 2 );
		$this->assertCount( 2, $parts, "Section {$title} is missing" );
		return explode( "\n", explode( "\n\n", $parts[1], 2 )[0] );
	}

	/**
	 * The Cron section lines a fresh StatusReport gives now.
	 *
	 * @return string[]
	 */
	private function expected_cron_lines(): array {
		$fields = ( new StatusReport( new CronReader(), new OwnerResolver(), $this->log() ) )->build()['fields'];
		$lines  = array();
		foreach ( $fields as $key => $value ) {
			if ( is_bool( $value ) ) {
				$value = $value ? 'yes' : 'no';
			} elseif ( is_array( $value ) ) {
				$value = implode( ', ', $value );
			}
			$lines[] = $key . ': ' . ( null === $value || '' === $value ? 'none' : $value );
		}
		return $lines;
	}

	public function test_sections_are_in_order_and_cron_matches_status_report(): void {
		wp_schedule_single_event( time() + 300, 'perfcron_diag_event' );
		// Each build reads time() once; the block's own read lies between these two, so it matches one of them (#254).
		$before = $this->expected_cron_lines();
		$text   = $this->text();
		$after  = $this->expected_cron_lines();

		$positions = array_map( static fn( string $title ) => strpos( $text, "\n-- {$title} --\n" ), self::SECTIONS );
		$this->assertNotContains( false, $positions );
		$sorted = $positions;
		sort( $sorted );
		$this->assertSame( $sorted, $positions );

		$section = $this->section( $text, 'Cron' );
		$this->assertContains(
			$section,
			array( $before, $after ),
			"Cron section:\n" . implode( "\n", $section ) . "\n\nStatusReport before:\n" . implode( "\n", $before ) . "\n\nStatusReport after:\n" . implode( "\n", $after )
		);
	}

	public function test_settings_never_print_the_alert_email(): void {
		Plugin::settings()->update( array( 'alert_email' => 'owner@example.com' ) );
		$settings = $this->section( $this->text(), 'Settings' );
		$joined   = implode( "\n", $settings );
		$this->assertStringNotContainsString( 'owner@example.com', $joined );
		$this->assertStringNotContainsString( '[email]', $joined );
		$this->assertContains( 'alert_email: custom', $settings );
		$this->assertContains( 'stopped_after_hours: 2', $settings );
		$this->assertContains( 'perfcron_db_version: ' . PERFCRON_DB_VERSION, $settings );

		Plugin::settings()->update( array( 'alert_email' => '' ) );
		$this->assertContains( 'alert_email: site admin email', $this->section( $this->text(), 'Settings' ) );
	}

	public function test_prints_the_newest_twenty_log_rows_newest_first_with_paths_masked(): void {
		$log  = $this->log();
		$base = time() - 3600;
		for ( $i = 1; $i <= 25; $i++ ) {
			$log->record(
				array(
					'hook'        => "perfcron_diag_{$i}",
					'started_at'  => gmdate( 'Y-m-d H:i:s', $base + $i ),
					'duration_ms' => $i,
					'peak_mem_kb' => 100 + $i,
					'status'      => 25 === $i ? 'error' : 'ok',
					'context'     => 'cron',
					'error'       => 25 === $i ? 'Uncaught Exception in ' . ABSPATH . "wp-content/plugins/x/x.php:12\nStack trace: #0" : null,
				)
			);
		}
		$rows = $this->section( $this->text(), 'Last 20 log rows' );

		$this->assertCount( 20, $rows );
		$this->assertSame(
			gmdate( 'Y-m-d H:i:s', $base + 25 ) . ' UTC | perfcron_diag_25 | error | 25 ms | 125 KB | cron | Uncaught Exception in <ABSPATH>/wp-content/plugins/x/x.php:12',
			$rows[0]
		);
		$this->assertStringContainsString( '| perfcron_diag_6 |', $rows[19] );
		$this->assertStringNotContainsString( 'perfcron_diag_5 ', implode( "\n", $rows ) );
	}

	public function test_empty_log_says_so(): void {
		$this->assertSame( array( 'No runs logged yet' ), $this->section( $this->text(), 'Last 20 log rows' ) );
	}

	public function test_missing_table_is_reported_not_hidden(): void {
		$text = $this->text( $this->log( false ) );
		$this->assertSame( array( 'Run log unavailable: table missing' ), $this->section( $text, 'Last 20 log rows' ) );
		$this->assertContains( 'run_log: missing', $this->section( $text, 'Cron' ) );
		$this->assertStringStartsWith( 'Run log (warn): Run log unavailable', $this->section( $text, 'Problems' )[0] );
	}

	public function test_problems_list_failed_checks_or_none(): void {
		$this->assertSame( array( 'None' ), $this->section( $this->text(), 'Problems' ) );

		delete_option( 'perfcron_last_tick' );
		wp_schedule_single_event( time() - 3 * HOUR_IN_SECONDS, 'perfcron_diag_overdue' );
		$problems = $this->section( $this->text(), 'Problems' );
		$this->assertNotSame( array( 'None' ), $problems );
		foreach ( $problems as $i => $line ) {
			if ( str_starts_with( $line, '*/5 * * * * wget ' ) ) {
				// #235: the server cron line on its own (its URL redacted), after the fix that points to it.
				$this->assertStringContainsString( ' Fix: ', $problems[ $i - 1 ] );
				continue;
			}
			$this->assertMatchesRegularExpression( '/^.+ \((warn|fail|error)\): .+/', $line );
			$this->assertStringNotContainsString( 'wget', $line );
		}
	}

	public function test_action_scheduler_absent_and_present(): void {
		$absent = $this->section( $this->text( null, new ActionSchedulerAdapter( static fn(): bool => false ) ), 'Action Scheduler' );
		$this->assertSame( array( 'present: no' ), $absent );

		$adapter  = new ActionSchedulerAdapter();
		$expected = array( 'present: yes' );
		foreach ( $adapter->counts() as $status => $count ) {
			$expected[] = "{$status}: {$count}";
		}
		$expected[] = 'past due: ' . $adapter->past_due_count();
		$this->assertSame( $expected, $this->section( $this->text( null, $adapter ), 'Action Scheduler' ) );
	}

	public function test_no_http_and_fast_on_the_large_fixture(): void {
		$builder = new Builder();
		$builder->cron_events( 10000 );
		$start   = microtime( true );
		$text    = $this->text();
		$elapsed = microtime( true ) - $start;
		$builder->reset();

		$this->assertContains( 'events: 10000', $this->section( $text, 'Cron' ) );
		$this->assertSame( 0, $this->requests );
		$this->assertLessThan( 1.0, $elapsed );
	}
}
