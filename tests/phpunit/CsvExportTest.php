<?php
/**
 * SPEC §8 F11: the run log's CSV export, streamed in batches.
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
 * Covers CsvExport::serve().
 */
class CsvExportTest extends WP_UnitTestCase {

	/**
	 * Run log the export reads.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->log = new RunLog( $wpdb );
		// A real table, as in RunLogTest: SHOW TABLES misses the suite's temporary tables before MariaDB 11.2.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( CsvExport::ACTION );
	}

	public function tear_down() {
		unset( $_REQUEST['_wpnonce'] );
		parent::tear_down();
		$this->log->drop_table();
		$this->log->create_table();
	}

	/**
	 * Store rows, the first given the newest.
	 *
	 * @param int    $count  Rows.
	 * @param string $status Status.
	 * @param int    $start  Start of the newest row, Unix time.
	 */
	private function add( int $count, string $status = 'ok', int $start = 0 ): void {
		$start = $start ? $start : time();
		$rows  = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$rows[] = array(
				'run_id'      => 'abcdef0123456789',
				'hook'        => "hook_{$status}_{$i}",
				'owner'       => 'my-plugin',
				'started_at'  => gmdate( 'Y-m-d H:i:s', $start - $i ),
				'duration_ms' => 15,
				'peak_mem_kb' => 4096,
				'status'      => $status,
				'error'       => 'failed' === $status ? "=Boom, \"quoted\"\nline 2" : null,
				'context'     => 'cron',
			);
		}
		$this->log->record_many( $rows );
	}

	/**
	 * Run the export and return what it wrote.
	 *
	 * @param array<string, string> $params Query parameters.
	 */
	private function export( array $params = array() ): string {
		$output = fopen( 'php://temp/maxmemory:65536', 'w+' );
		( new CsvExport( new LogRows( $this->log, new OwnerResolver() ), new EventRows( new CronReader(), new OwnerResolver() ), $this->log ) )->serve( $params + array( 'what' => 'log' ), $output );
		rewind( $output );
		$csv = (string) stream_get_contents( $output );
		fclose( $output );
		return $csv;
	}

	/**
	 * The CSV's rows, parsed, header first.
	 *
	 * @param string $csv CSV without the BOM.
	 * @return array<int, array<int, string>>
	 */
	private function parse( string $csv ): array {
		$handle = fopen( 'php://memory', 'w+' );
		fwrite( $handle, $csv );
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
	private function die_code( array $params = array() ): int {
		try {
			$this->export( $params );
		} catch ( WPDieException $e ) {
			return (int) $e->getCode();
		}
		$this->fail( 'The export did not stop.' );
	}

	public function test_bom_header_and_rows_newest_first(): void {
		$this->add( 2, 'ok', time() - 600 );
		$this->add( 1, 'failed', time() );

		$csv = $this->export();

		$this->assertStringStartsWith( "\xEF\xBB\xBF", $csv );
		$rows = $this->parse( substr( $csv, 3 ) );
		$this->assertSame( array( 'Started', 'Hook', 'Owner', 'Status', 'Duration (ms)', 'Peak memory (KB)', 'Ran from', 'Error' ), array_slice( $rows[0], 0, 8 ) );
		$this->assertCount( 4, $rows );
		$this->assertSame( array( 'hook_failed_0', 'my-plugin', 'Failed', '15', '4096', 'Cron', "'=Boom, \"quoted\"\nline 2" ), array_slice( $rows[1], 1, 7 ) );
		$this->assertSame( 'hook_ok_0', $rows[2][1] );
		$this->assertSame( 'hook_ok_1', $rows[3][1] );
		$this->assertSame( 'Succeeded', $rows[2][3] );
		$this->assertSame( '', $rows[2][7] );
	}

	public function test_activity_counts_follow_the_v01_columns(): void {
		$this->log->record(
			array(
				'run_id'      => 'abcdef0123456789',
				'hook'        => 'hook_active',
				'owner'       => 'my-plugin',
				'started_at'  => gmdate( 'Y-m-d H:i:s', time() ),
				'duration_ms' => 15,
				'peak_mem_kb' => 4096,
				'status'      => 'ok',
				'error'       => null,
				'context'     => 'cron',
				'http_count'  => 3,
				'http_failed' => 1,
				'mail_count'  => 2,
				'mail_failed' => 0,
				'query_count' => 41,
			)
		);
		$this->add( 1, 'ok', time() - 600 );

		$rows = $this->parse( substr( $this->export(), 3 ) );

		$this->assertSame( array( 'Started', 'Hook', 'Owner', 'Status', 'Duration (ms)', 'Peak memory (KB)', 'Ran from', 'Error', 'HTTP requests', 'HTTP failed', 'Emails', 'Emails failed', 'Queries' ), $rows[0] );
		$this->assertSame( array( '3', '1', '2', '0', '41' ), array_slice( $rows[1], 8 ) );
		$this->assertSame( array( '', '', '', '', '' ), array_slice( $rows[2], 8 ) );
	}

	public function test_activity_cells_hold_counts_only_and_no_address(): void {
		$this->log->record(
			array(
				'run_id'      => 'abcdef0123456789',
				'hook'        => 'hook_mailer',
				'owner'       => 'my-plugin',
				'started_at'  => gmdate( 'Y-m-d H:i:s', time() ),
				'duration_ms' => 15,
				'peak_mem_kb' => 4096,
				'status'      => 'ok',
				'error'       => null,
				'context'     => 'cron',
				'http_count'  => 0,
				'http_failed' => 0,
				'mail_count'  => 1,
				'mail_failed' => 0,
				'query_count' => 7,
			)
		);

		$csv = $this->export();

		$this->assertStringNotContainsString( 'someone@example.com', $csv );
		$this->assertSame( array( '0', '0', '1', '0', '7' ), array_slice( $this->parse( substr( $csv, 3 ) )[1], 8 ) );
	}

	public function test_status_filter_gives_only_those_rows(): void {
		$this->add( 3, 'ok' );
		$this->add( 2, 'failed', time() - 600 );

		$rows = $this->parse( substr( $this->export( array( 'status' => 'failed' ) ), 3 ) );

		$this->assertSame( array( 'hook_failed_0', 'hook_failed_1' ), array_column( array_slice( $rows, 1 ), 1 ) );
	}

	public function test_no_rows_gives_the_header_only(): void {
		$rows = $this->parse( substr( $this->export( array( 'hook' => 'nothing_here' ) ), 3 ) );

		$this->assertCount( 1, $rows );
	}

	public function test_rows_are_read_in_batches_of_500(): void {
		$this->add( 1200 );
		$table   = $this->log->table();
		$queries = 0;
		$count   = static function ( string $sql ) use ( $table, &$queries ): string {
			if ( str_starts_with( $sql, "SELECT * FROM {$table}" ) ) {
				++$queries;
			}
			return $sql;
		};
		add_filter( 'query', $count );

		$rows = $this->parse( substr( $this->export(), 3 ) );

		remove_filter( 'query', $count );
		$this->assertSame( 3, $queries );
		$this->assertCount( 1201, $rows );
		$this->assertSame( 'hook_ok_0', $rows[1][1] );
		$this->assertSame( 'hook_ok_1199', $rows[1200][1] );
	}

	public function test_started_is_site_time_with_the_offset(): void {
		update_option( 'timezone_string', 'America/Toronto' );
		$this->add( 1, 'ok', (int) strtotime( '2026-12-17 14:30:00 UTC' ) );

		$rows = $this->parse( substr( $this->export(), 3 ) );

		$this->assertSame( '2026-12-17T09:30:00-05:00', $rows[1][0] );
	}

	public function test_ten_thousand_rows_stay_within_8_mb(): void {
		$this->add( 10000 );
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage();
		}
		$start = memory_get_peak_usage();

		$csv = $this->export();

		$this->assertSame( 10001, substr_count( $csv, "\n" ) );
		$this->assertLessThan( 8 * MB_IN_BYTES, memory_get_peak_usage() - $start - strlen( $csv ) );
	}

	public function test_missing_table_is_409_and_no_csv(): void {
		$this->log->drop_table();

		$this->expectOutputString( '' );
		$this->assertSame( 409, $this->die_code() );
	}

	public function test_subscriber_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( 403, $this->die_code() );
	}

	public function test_bad_nonce_is_refused(): void {
		$_REQUEST['_wpnonce'] = 'bad';

		$this->assertSame( 403, $this->die_code() );
	}

	public function test_unknown_export_or_status_is_400(): void {
		$this->assertSame( 400, $this->die_code( array( 'what' => 'nope' ) ) );
		$this->assertSame( 400, $this->die_code( array( 'status' => 'nope' ) ) );
	}
}
