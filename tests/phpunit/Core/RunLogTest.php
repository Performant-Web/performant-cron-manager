<?php
/**
 * C5 Run-log storage: the perfcron_log table, capped and pruned (SPEC §9 RunLog, §11).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests\Core;

use Performant\CronManager\Core\RunLog\RunLog;
use WP_UnitTestCase;

/**
 * Covers Core\RunLog\RunLog.
 */
class RunLogTest extends WP_UnitTestCase {

	/**
	 * Run log under test.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Start each test with a fresh table. Table DDL commits implicitly, so the test cleans up itself.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->log = new RunLog( $wpdb );
		// A real table, not the test suite's temporary one: SHOW TABLES (RunLog::table_exists())
		// lists temporary tables only on MariaDB 11.2+, so MySQL and older MariaDB missed it.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
	}

	/**
	 * Remove the table and option after each test.
	 */
	public function tear_down() {
		parent::tear_down();
		// After the rollback: DROP TABLE commits, which would keep the test's writes.
		$this->log->drop_table();
	}

	/**
	 * A row with sensible defaults.
	 *
	 * @param array<string, mixed> $overrides Fields to change.
	 * @return array<string, mixed>
	 */
	private function row( array $overrides = array() ): array {
		return array_merge(
			array(
				'run_id'      => 'abcdef0123456789',
				'hook'        => 'my_hook',
				'owner'       => 'my-plugin',
				'started_at'  => gmdate( 'Y-m-d H:i:s' ),
				'duration_ms' => 12,
				'peak_mem_kb' => 2048,
				'status'      => 'ok',
				'error'       => null,
				'context'     => 'cron',
			),
			$overrides
		);
	}

	/**
	 * The table has the SPEC columns and the three indexes, and creating twice is safe.
	 */
	public function test_create_table_has_columns_and_indexes_and_is_idempotent(): void {
		global $wpdb;
		$this->assertTrue( $this->log->create_table() );
		$table   = $wpdb->prefix . 'perfcron_log';
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame(
			array( 'id', 'run_id', 'hook', 'owner', 'started_at', 'duration_ms', 'peak_mem_kb', 'status', 'error', 'context' ),
			$columns
		);
		$keys = array_unique( $wpdb->get_col( "SHOW INDEX FROM {$table}", 2 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		sort( $keys );
		$this->assertSame( array( 'PRIMARY', 'hook_started', 'started_at', 'status_started' ), $keys );
		$this->assertSame( PERFCRON_DB_VERSION, get_option( 'perfcron_db_version' ) );
	}

	/**
	 * The db version option is autoload off.
	 */
	public function test_db_version_option_is_not_autoloaded(): void {
		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'perfcron_db_version' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertContains( $autoload, array( 'no', 'off' ), 'autoload must be off' );
	}

	/**
	 * A missing table is reported, not thrown.
	 */
	public function test_table_exists_reflects_the_table(): void {
		$this->assertTrue( $this->log->table_exists() );
		$this->log->drop_table();
		$this->assertFalse( $this->log->table_exists() );
	}

	/**
	 * Rows come back newest first, limited.
	 */
	public function test_record_and_recent(): void {
		$this->assertTrue(
			$this->log->record(
				$this->row(
					array(
						'hook'       => 'old',
						'started_at' => '2026-01-01 00:00:00',
					)
				)
			)
		);
		$this->assertTrue(
			$this->log->record(
				$this->row(
					array(
						'hook'       => 'new',
						'started_at' => '2026-01-02 00:00:00',
						'status'     => 'error',
						'error'      => 'boom in a.php:3',
					)
				)
			)
		);
		$rows = $this->log->recent( 1 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'new', $rows[0]['hook'] );
		$this->assertSame( 'boom in a.php:3', $rows[0]['error'] );
		$this->assertSame( 2, count( $this->log->recent( 10 ) ) );
	}

	/**
	 * A page of rows, newest first, with the count of every match.
	 */
	public function test_page_filters_pages_and_counts(): void {
		foreach ( array( 'a_one', 'a_two', 'b_one' ) as $i => $hook ) {
			$this->log->record(
				$this->row(
					array(
						'hook'       => $hook,
						'started_at' => gmdate( 'Y-m-d H:i:s', 1_700_000_000 + $i * 60 ),
						'status'     => 'b_one' === $hook ? 'failed' : 'ok',
					)
				)
			);
		}

		$all = $this->log->page( '', '', 1, 2 );
		$this->assertSame( 3, $all['total'] );
		$this->assertSame( array( 'b_one', 'a_two' ), array_column( $all['rows'], 'hook' ) );
		$this->assertSame( array( 'a_one' ), array_column( $this->log->page( '', '', 2, 2 )['rows'], 'hook' ) );

		$this->assertSame( 2, $this->log->page( 'a_', '', 1, 10 )['total'], 'Hook filter is a substring match.' );
		$this->assertSame( 1, $this->log->page( '', 'failed', 1, 10 )['total'] );
		$this->assertSame( 0, $this->log->page( 'a_', 'failed', 1, 10 )['total'] );
		$this->assertSame( 0, $this->log->page( '100%_', '', 1, 10 )['total'], 'LIKE wildcards in the filter are literal.' );
	}

	/**
	 * A missing table gives an empty page, not an error.
	 */
	public function test_page_is_empty_when_the_table_is_missing(): void {
		$this->log->drop_table();
		$this->assertSame(
			array(
				'total' => 0,
				'rows'  => array(),
			),
			$this->log->page( '', '', 1, 10 )
		);
	}

	/**
	 * Cron must not break when the table is gone.
	 */
	public function test_writes_and_reads_fail_quietly_when_table_missing(): void {
		$this->log->drop_table();
		$this->assertFalse( $this->log->record( $this->row() ) );
		$this->assertSame( array(), $this->log->recent( 5 ) );
		$this->assertSame( 0, $this->log->prune() );
	}

	/**
	 * Old rows go first, then the cap keeps the newest.
	 */
	public function test_prune_by_age_then_cap(): void {
		$now = time();
		$this->log->record(
			$this->row(
				array(
					'hook'       => 'ancient',
					'started_at' => gmdate( 'Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS ),
				)
			)
		);
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->log->record(
				$this->row(
					array(
						'hook'       => "h$i",
						'started_at' => gmdate( 'Y-m-d H:i:s', $now - $i * 60 ),
					)
				)
			);
		}
		$deleted = $this->log->prune( 7, 3 );
		$this->assertSame( 3, $deleted, 'one by age, two by cap' );
		$this->assertSame( array( 'h1', 'h2', 'h3' ), array_column( $this->log->recent( 10 ), 'hook' ) );
	}

	/**
	 * Defaults are the free tier: 7 days, 5,000 rows.
	 */
	public function test_defaults_are_the_free_limits(): void {
		$this->assertSame( 7, RunLog::DEFAULT_MAX_AGE_DAYS );
		$this->assertSame( 5000, RunLog::DEFAULT_MAX_ROWS );
	}

	/**
	 * Uninstall helper: drops the table and option unless keep-data is set.
	 */
	public function test_remove_data_respects_keep_data(): void {
		$this->log->remove_data( true );
		$this->assertTrue( $this->log->table_exists() );
		$this->log->remove_data( false );
		$this->assertFalse( $this->log->table_exists() );
		$this->assertFalse( get_option( 'perfcron_db_version' ) );
	}
}
