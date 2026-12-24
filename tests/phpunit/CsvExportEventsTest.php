<?php
/**
 * SPEC §8 F11 part 2: the Events list's CSV export, with the filters the screen shows.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

// phpcs:disable WordPress.WP.AlternativeFunctions -- in-memory streams, not files.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Cli\EventRows;
use Performant\CronManager\Cli\LogRows;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\CsvExport;
use Performant\CronManager\OwnerResolver;
use WPDieException;
use WP_UnitTestCase;

/**
 * Covers CsvExport::serve() with what=events.
 */
class CsvExportEventsTest extends WP_UnitTestCase {

	/**
	 * Run log the Last run cells read.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->log = new RunLog( $wpdb );
		// A real table, as in CsvExportTest: SHOW TABLES misses the suite's temporary tables.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		_set_cron_array( array() );
		add_action( 'perfcron_test_handled', static function (): void {} );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( CsvExport::ACTION );
	}

	public function tear_down() {
		unset( $_REQUEST['_wpnonce'] );
		_set_cron_array( array() );
		remove_all_actions( 'perfcron_test_handled' );
		parent::tear_down();
		$this->log->drop_table();
		$this->log->create_table();
	}

	/**
	 * Run the events export and return what it wrote.
	 *
	 * @param array<string, string> $params Query parameters.
	 */
	private function export( array $params = array() ): string {
		$owners = new OwnerResolver();
		$output = fopen( 'php://temp/maxmemory:65536', 'w+' );
		( new CsvExport( new LogRows( $this->log, $owners ), new EventRows( new CronReader(), $owners ), $this->log ) )
			->serve( $params + array( 'what' => 'events' ), $output );
		rewind( $output );
		$csv = (string) stream_get_contents( $output );
		fclose( $output );
		return $csv;
	}

	/**
	 * The CSV's rows, parsed, header first, without the BOM.
	 *
	 * @param string $csv CSV with the BOM.
	 * @return array<int, array<int, string>>
	 */
	private function parse( string $csv ): array {
		$handle = fopen( 'php://memory', 'w+' );
		fwrite( $handle, substr( $csv, 3 ) );
		rewind( $handle );
		$rows = array();
		while ( false !== ( $row = fgetcsv( $handle, 0, ',', '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$rows[] = $row;
		}
		fclose( $handle );
		return $rows;
	}

	/**
	 * The status code of the wp_die() the export ends with.
	 *
	 * @param array<string, string> $params Query parameters.
	 */
	private function die_code( array $params ): int {
		try {
			$this->export( $params );
		} catch ( WPDieException $e ) {
			return (int) $e->getCode();
		}
		$this->fail( 'The export did not stop.' );
	}

	/**
	 * Put one event in the cron array, as wp_schedule_event() would.
	 *
	 * @param string            $hook  Hook.
	 * @param int               $when  Next run, Unix time.
	 * @param array<int, mixed> $args  Arguments.
	 * @param string|false      $sched Recurrence key, or false.
	 */
	private function event( string $hook, int $when, array $args = array(), $sched = false ): void {
		$cron = _get_cron_array();
		$key  = md5( (string) wp_json_encode( $args ) );
		$item = array(
			'schedule' => $sched,
			'args'     => $args,
		);
		if ( $sched ) {
			$item['interval'] = HOUR_IN_SECONDS;
		}
		$cron[ $when ][ $hook ] = ( $cron[ $when ][ $hook ] ?? array() ) + array( $key => $item );
		ksort( $cron );
		_set_cron_array( $cron );
	}

	public function test_header_and_one_row_per_event_with_args(): void {
		$when = time() + 3600;
		$this->event( 'perfcron_test_handled', $when, array( 'a/b' ), 'hourly' );
		$this->event( 'perfcron_test_handled', $when + 60, array( 'é' ) );

		$rows = $this->parse( $this->export() );

		$this->assertSame( array( 'Hook', 'Owner', 'Also', 'Recurrence', 'Next run', 'Arguments', 'Status', 'Last run', 'Last error' ), $rows[0] );
		$this->assertCount( 3, $rows );
		$this->assertSame( 'perfcron_test_handled', $rows[1][0] );
		$this->assertSame( '["a/b"]', $rows[1][5] );
		$this->assertSame( 'Once Hourly', $rows[1][3] ); // WordPress's own display name for hourly.
		$this->assertSame( 'Once', $rows[2][3] );
		$this->assertSame( '["é"]', $rows[2][5] );
	}

	public function test_formula_guard_applies_to_hook_names(): void {
		$this->event( '=cmd|\' /C calc\'!A0', time() + 3600 );

		$rows = $this->parse( $this->export() );

		$this->assertSame( "'=cmd|' /C calc'!A0", $rows[1][0] );
	}

	public function test_next_run_is_iso_8601_in_site_time(): void {
		update_option( 'timezone_string', 'America/Toronto' );
		$this->event( 'perfcron_test_handled', (int) strtotime( '2027-01-10 14:30:00 UTC' ) );

		$rows = $this->parse( $this->export() );

		$this->assertSame( '2027-01-10T09:30:00-05:00', $rows[1][4] );
	}

	public function test_status_filter_gives_only_those_events(): void {
		$this->event( 'perfcron_test_handled', time() + 3600 );
		$this->event( 'perfcron_test_handled', time() - 3600, array( 'late' ) );

		$rows = $this->parse( $this->export( array( 'status' => 'overdue' ) ) );

		$this->assertCount( 2, $rows );
		$this->assertSame( 'Overdue', $rows[1][6] );
	}

	public function test_owner_filter_by_type(): void {
		$this->event( 'wp_version_check', time() + 3600 );
		$this->event( 'perfcron_test_handled', time() + 3600 );

		$rows = $this->parse( $this->export( array( 'owner' => 'core' ) ) );

		$this->assertSame( array( 'wp_version_check' ), array_column( array_slice( $rows, 1 ), 0 ) );
	}

	public function test_search_filter_matches_hooks(): void {
		$this->event( 'perfcron_test_handled', time() + 3600 );
		$this->event( 'wp_version_check', time() + 3600 );

		$rows = $this->parse( $this->export( array( 'search' => 'VERSION' ) ) );

		$this->assertSame( array( 'wp_version_check' ), array_column( array_slice( $rows, 1 ), 0 ) );
	}

	public function test_last_run_and_error_come_from_the_log(): void {
		$this->event( 'perfcron_test_handled', time() + 3600 );
		$this->log->record_many(
			array(
				array(
					'run_id'      => 'abcdef0123456789',
					'hook'        => 'perfcron_test_handled',
					'owner'       => 'core',
					'started_at'  => gmdate( 'Y-m-d H:i:s', time() - 60 ),
					'duration_ms' => 15,
					'peak_mem_kb' => 4096,
					'status'      => 'failed',
					'error'       => "Boom\nstack trace",
					'context'     => 'cron',
				),
			)
		);

		$rows = $this->parse( $this->export() );

		$this->assertSame( 'Failed', $rows[1][7] );
		$this->assertSame( 'Boom', $rows[1][8] );
	}

	public function test_missing_log_table_still_exports_with_empty_last_run(): void {
		$this->event( 'perfcron_test_handled', time() + 3600 );
		$this->log->drop_table();

		$rows = $this->parse( $this->export() );

		$this->assertCount( 2, $rows );
		$this->assertSame( array( '', '' ), array_slice( $rows[1], 7, 2 ) );
	}

	public function test_invalid_status_or_owner_is_400(): void {
		$this->assertSame( 400, $this->die_code( array( 'status' => 'nope' ) ) );
		$this->assertSame( 400, $this->die_code( array( 'owner' => 'nope' ) ) );
	}

	public function test_last_run_is_read_once_per_500_events(): void {
		$when = time() + 3600;
		for ( $i = 0; $i < 1200; $i++ ) {
			$this->event( 'perfcron_test_handled', $when + $i, array( $i ) );
		}
		$table   = $this->log->table();
		$queries = 0;
		$count   = static function ( string $sql ) use ( $table, &$queries ): string {
			if ( str_starts_with( $sql, 'SELECT l.hook, l.status' ) && str_contains( $sql, $table ) ) {
				++$queries;
			}
			return $sql;
		};
		add_filter( 'query', $count );

		$rows = $this->parse( $this->export() );

		remove_filter( 'query', $count );
		$this->assertCount( 1201, $rows );
		$this->assertLessThanOrEqual( 3, $queries );
	}

	/**
	 * Build the cron array in one pass: event() re-sorts it on every call, too slow at 10,000.
	 *
	 * @param int $count Events to add, each with its own arguments and time.
	 */
	private function fill_cron( int $count ): void {
		$cron = array();
		$when = time() + 3600;
		for ( $i = 0; $i < $count; $i++ ) {
			$args = array( $i );
			$key  = md5( (string) wp_json_encode( $args ) );
			$cron[ $when + $i ]['perfcron_test_handled'][ $key ] = array(
				'schedule' => false,
				'args'     => $args,
			);
		}
		_set_cron_array( $cron );
	}

	public function test_ten_thousand_events_take_at_most_20_log_queries_and_16_mb(): void {
		$this->fill_cron( 10000 );
		$table   = $this->log->table();
		$queries = 0;
		$count   = static function ( string $sql ) use ( $table, &$queries ): string {
			if ( str_starts_with( $sql, 'SELECT l.hook, l.status' ) && str_contains( $sql, $table ) ) {
				++$queries;
			}
			return $sql;
		};
		add_filter( 'query', $count );
		$owners = new OwnerResolver();
		$output = fopen( 'php://temp/maxmemory:65536', 'w+' );
		// Measured around serve() alone: reading the CSV back afterwards is not the export's cost.
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage();
		}
		$before = memory_get_usage();
		( new CsvExport( new LogRows( $this->log, $owners ), new EventRows( new CronReader(), $owners ), $this->log ) )
			->serve( array( 'what' => 'events' ), $output );
		$added = memory_get_peak_usage() - $before;
		remove_filter( 'query', $count );

		rewind( $output );
		$lines = substr_count( (string) stream_get_contents( $output ), "\n" );
		fclose( $output );

		$this->assertSame( 10001, $lines );
		$this->assertLessThanOrEqual( 20, $queries );
		if ( ! function_exists( 'memory_reset_peak_usage' ) ) {
			// Before PHP 8.2 the peak so far is counted too, so the figure overstates; the bound is not checked.
			$this->markTestSkipped( 'Memory bound not checked: memory_reset_peak_usage() needs PHP 8.2+.' );
		}
		$this->assertLessThan( 16 * MB_IN_BYTES, $added );
	}
}
