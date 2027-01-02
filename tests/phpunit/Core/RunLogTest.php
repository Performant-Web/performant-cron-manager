<?php
/**
 * C5 Run-log storage: the perfcron_log table, capped and pruned (SPEC §9 RunLog, §11).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests\Core;

use Performant\CronManager\Core\RunLog\LastFailure;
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
		delete_transient( RunLog::FAILURE_TRANSIENT ); // After the commit, so the rollback can't bring it back.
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
			array( 'id', 'run_id', 'hook', 'owner', 'started_at', 'duration_ms', 'peak_mem_kb', 'status', 'error', 'context', 'http_count', 'http_failed', 'mail_count', 'mail_failed', 'query_count' ),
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
	 * Cron must not break when the table is gone.
	 */
	public function test_writes_and_reads_fail_quietly_when_table_missing(): void {
		$this->log->drop_table();
		$this->assertFalse( $this->log->record( $this->row() ) );
		$this->assertSame( array(), $this->log->recent( 5 ) );
		$this->assertSame( 0, $this->log->prune() );
	}

	/**
	 * Run a callback and return the INSERT statements it sent.
	 *
	 * @param callable $run Code to run.
	 * @return string[]
	 */
	private function inserts( callable $run ): array {
		$seen  = array();
		$count = static function ( string $sql ) use ( &$seen ): string {
			if ( str_starts_with( ltrim( $sql ), 'INSERT INTO' ) && str_contains( $sql, 'perfcron_log' ) ) {
				$seen[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $count );
		$run();
		remove_filter( 'query', $count );
		return $seen;
	}

	/**
	 * SPEC §10: a request's rows are written in one statement.
	 */
	public function test_record_many_writes_rows_in_one_query(): void {
		$rows    = array( $this->row( array( 'hook' => 'a' ) ), $this->row( array( 'hook' => 'b' ) ), $this->row( array( 'hook' => 'c' ) ) );
		$written = null;
		$sql     = $this->inserts(
			function () use ( $rows, &$written ) {
				$written = $this->log->record_many( $rows );
			}
		);
		$this->assertSame( 3, $written );
		$this->assertCount( 1, $sql );
		$this->assertEqualsCanonicalizing( array( 'a', 'b', 'c' ), array_column( $this->log->recent( 10 ), 'hook' ) );
	}

	/**
	 * At most 100 rows per statement (STANDARDS §4.4), so one statement stays under max_allowed_packet.
	 */
	public function test_record_many_writes_at_most_100_rows_per_query(): void {
		$rows    = array_map( fn( int $i ): array => $this->row( array( 'hook' => "h$i" ) ), range( 1, 250 ) );
		$written = null;
		$sql     = $this->inserts(
			function () use ( $rows, &$written ) {
				$written = $this->log->record_many( $rows );
			}
		);
		$this->assertSame( 250, $written );
		$this->assertCount( 3, $sql );
		$this->assertCount( 250, $this->log->recent( 500 ) );
	}

	/**
	 * Values are data: quotes, backslashes and multibyte text come back as written; null stays NULL.
	 */
	public function test_record_many_stores_values_exactly(): void {
		$errors = array( "It's \"quoted\"", 'C:\\path\\to\\file.php \\\' %s %d', 'Échec : 失敗しました 🙈', null );
		$rows   = array();
		$now    = time();
		foreach ( $errors as $i => $error ) {
			$rows[] = $this->row(
				array(
					'hook'       => "h$i",
					'error'      => $error,
					'started_at' => gmdate( 'Y-m-d H:i:s', $now - $i ),
				)
			);
		}
		$this->assertSame( 4, $this->log->record_many( $rows ) );
		$this->assertSame( $errors, array_column( $this->log->recent( 10 ), 'error' ) );
	}

	/**
	 * Missing keys get the table's defaults, as record() gives them; unknown keys are ignored.
	 */
	public function test_record_many_fills_missing_keys_with_defaults(): void {
		$this->assertSame(
			1,
			$this->log->record_many(
				array(
					array(
						'hook'       => 'sparse',
						'started_at' => gmdate( 'Y-m-d H:i:s' ),
						'unknown'    => 'x',
					),
				)
			)
		);
		$row = $this->log->recent( 1 )[0];
		$this->assertSame( 'sparse', $row['hook'] );
		$this->assertSame( '', $row['owner'] );
		$this->assertNull( $row['error'] );
	}

	/**
	 * No rows, no query.
	 */
	public function test_record_many_with_no_rows_sends_nothing(): void {
		$written = null;
		$sql     = $this->inserts(
			function () use ( &$written ) {
				$written = $this->log->record_many( array() );
			}
		);
		$this->assertSame( 0, $written );
		$this->assertSame( array(), $sql );
	}

	/**
	 * Cron must not break when the table is gone: 0 rows, and no PHP warning or database error printed.
	 */
	public function test_record_many_returns_zero_when_table_missing(): void {
		$this->log->drop_table();
		$this->expectOutputString( '' );
		$this->assertSame( 0, $this->log->record_many( array( $this->row(), $this->row() ) ) );
	}

	/**
	 * Run a callback with every INSERT into the log broken, as a failing database would.
	 *
	 * @param callable $run Code to run.
	 */
	private function with_broken_inserts( callable $run ): void {
		// The table only: the failure's own transient is named perfcron_log_failure.
		$break = static fn( string $sql ): string => 1 === preg_match( '/^\s*INSERT INTO `?\w*perfcron_log`? \(/', $sql ) ? str_replace( 'VALUES', 'VALUES broken', $sql ) : $sql;
		add_filter( 'query', $break );
		$run();
		remove_filter( 'query', $break );
	}

	/**
	 * SPEC §6.7: a failed write to an existing table is remembered with the database's error.
	 */
	public function test_failed_write_stores_the_failure_with_the_database_error(): void {
		global $wpdb;
		$written = null;
		$this->with_broken_inserts(
			function () use ( &$written ) {
				$written = $this->log->record_many( array( $this->row() ) );
			}
		);
		$this->assertSame( 0, $written );
		$failure = $this->log->last_failure();
		$this->assertNotNull( $failure );
		$this->assertSame( 'write', $failure['during'] );
		$this->assertStringContainsString( 'SQL syntax', $failure['error'] );
		$this->assertEqualsWithDelta( time(), $failure['at'], 5 );
		if ( wp_using_ext_object_cache() ) {
			// With a persistent object cache the transient is not in the options table: there is no row, timeout or autoload flag to read.
			return;
		}
		$this->assertNotFalse( get_option( '_transient_timeout_' . RunLog::FAILURE_TRANSIENT ), 'the transient expires' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reads the stored row's autoload flag.
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", '_transient_' . RunLog::FAILURE_TRANSIENT ) );
		$this->assertContains( $autoload, array( 'no', 'off' ), 'never autoloaded' );
	}

	/**
	 * Single writes remember their failures too.
	 */
	public function test_failed_single_write_stores_the_failure(): void {
		$this->with_broken_inserts(
			function () {
				$this->assertFalse( $this->log->record( $this->row() ) );
			}
		);
		$failure = $this->log->last_failure();
		$this->assertSame( 'write', $failure['during'] ?? null );
		$this->assertStringContainsString( 'SQL syntax', $failure['error'] );
	}

	/**
	 * The stored error is cut to 500 characters. MySQL caps its own messages near 512 bytes, so a
	 * real failure can't reliably exceed 500: the long message goes in directly.
	 */
	public function test_stored_error_is_cut_to_500_characters(): void {
		( new LastFailure() )->remember( 'write', str_repeat( 'é', 900 ) );
		$this->assertSame( str_repeat( 'é', 500 ), $this->log->last_failure()['error'] ?? null );
	}

	/**
	 * A successful write stores nothing.
	 */
	public function test_successful_writes_store_no_failure(): void {
		$this->assertTrue( $this->log->record( $this->row() ) );
		$this->assertSame( 2, $this->log->record_many( array( $this->row(), $this->row() ) ) );
		$this->assertNull( $this->log->last_failure() );
		$this->assertFalse( get_transient( RunLog::FAILURE_TRANSIENT ) );
	}

	/**
	 * A failed table creation is remembered as an activation failure, with the database's error.
	 */
	public function test_failed_create_table_stores_the_failure(): void {
		$this->log->drop_table();
		$break = static fn( string $sql ): string => str_contains( $sql, 'CREATE TABLE' ) && str_contains( $sql, 'perfcron_log' ) ? str_replace( 'CREATE TABLE', 'CREATE TABLE broken', $sql ) : $sql;
		add_filter( 'query', $break );
		ob_start(); // wpdb prints the error when errors are shown, as in the test suite.
		$created = $this->log->create_table();
		ob_end_clean();
		remove_filter( 'query', $break );
		$this->assertFalse( $created );
		$failure = $this->log->last_failure();
		$this->assertSame( 'activate', $failure['during'] ?? null );
		$this->assertStringContainsString( 'SQL syntax', $failure['error'] );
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
	 * The screen's query: filters by hook and status, newest first, one page at a time, with a total.
	 */
	public function test_query_filters_and_pages(): void {
		$now = time();
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->log->record(
				$this->row(
					array(
						'hook'       => $i <= 3 ? 'alpha' : 'beta',
						'status'     => 2 === $i ? 'failed' : 'ok',
						'started_at' => gmdate( 'Y-m-d H:i:s', $now - $i * 60 ),
					)
				)
			);
		}

		$all = $this->log->query( array(), 1, 2 );
		$this->assertSame( 5, $all['total'] );
		$this->assertCount( 2, $all['rows'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $now - 60 ), $all['rows'][0]['started_at'], 'newest first' );

		$page3 = $this->log->query( array(), 3, 2 );
		$this->assertCount( 1, $page3['rows'] );
		$this->assertSame( 'beta', $page3['rows'][0]['hook'] );

		$alpha = $this->log->query( array( 'hook' => 'alpha' ), 1, 50 );
		$this->assertSame( 3, $alpha['total'] );

		$failed = $this->log->query(
			array(
				'hook'   => 'alpha',
				'status' => 'failed',
			),
			1,
			50
		);
		$this->assertSame( 1, $failed['total'] );
		$this->assertSame( 'failed', $failed['rows'][0]['status'] );
	}

	/**
	 * Filter values are data, never SQL.
	 */
	public function test_query_treats_filters_as_values(): void {
		$this->log->record( $this->row() );
		$result = $this->log->query( array( 'hook' => "x' OR '1'='1" ), 1, 50 );
		$this->assertSame( 0, $result['total'] );
		$this->assertSame( array(), $result['rows'] );
	}

	/**
	 * A failed read is null, never an empty page: the Log screen must not say "nothing has run".
	 */
	public function test_query_when_table_missing(): void {
		$this->log->drop_table();
		$this->assertNull( $this->log->query( array(), 1, 50 ) );
	}

	/**
	 * A query error on an existing table is null too, not an empty page.
	 */
	public function test_query_when_the_query_fails(): void {
		$this->log->record( $this->row() );
		$break  = static fn( string $sql ): string => str_contains( $sql, 'perfcron_log WHERE' ) ? str_replace( 'perfcron_log WHERE', 'perfcron_log_gone WHERE', $sql ) : $sql;
		add_filter( 'query', $break );
		$result = $this->log->query( array(), 1, 50 );
		remove_filter( 'query', $break );
		$this->assertNull( $result );
	}

	/**
	 * The hook filter's choices: each logged hook once, sorted. Empty when the table is missing.
	 */
	public function test_hooks_lists_each_logged_hook_once(): void {
		$this->log->record( $this->row( array( 'hook' => 'b_hook' ) ) );
		$this->log->record( $this->row( array( 'hook' => 'a_hook' ) ) );
		$this->log->record( $this->row( array( 'hook' => 'b_hook' ) ) );

		$this->assertSame( array( 'a_hook', 'b_hook' ), $this->log->hooks() );

		$this->log->drop_table();
		$this->assertSame( array(), $this->log->hooks() );
	}

	/**
	 * #186: each cron request's start since a time, oldest first, once per run_id; other contexts are not ticks.
	 */
	public function test_cron_ticks_since_lists_each_cron_run_once_oldest_first(): void {
		$now  = time(); // Once: a second boundary between writing and asserting must not move the expected times.
		$at   = static fn( int $ago ): string => gmdate( 'Y-m-d H:i:s', $now - $ago );
		$rows = array(
			// run_id, seconds ago, context.
			array( 'aaaaaaaaaaaaaaaa', 600, 'cron' ),
			array( 'aaaaaaaaaaaaaaaa', 590, 'cron' ),
			array( 'bbbbbbbbbbbbbbbb', 7200, 'cron' ),
			array( 'cccccccccccccccc', 300, 'cli' ),
			array( 'dddddddddddddddd', 200, 'run_now_inline' ),
			array( 'eeeeeeeeeeeeeeee', 2 * DAY_IN_SECONDS, 'cron' ),
		);
		foreach ( $rows as list( $run_id, $ago, $context ) ) {
			$this->log->record(
				$this->row(
					array(
						'run_id'     => $run_id,
						'started_at' => $at( $ago ),
						'context'    => $context,
					)
				)
			);
		}

		$ticks = $this->log->cron_ticks_since( $now - DAY_IN_SECONDS );

		$this->assertSame( array( strtotime( $at( 7200 ) . ' UTC' ), strtotime( $at( 600 ) . ' UTC' ) ), $ticks );
	}

	/**
	 * A failed read is null, never "no ticks".
	 */
	public function test_cron_ticks_since_is_null_when_table_missing(): void {
		$this->log->drop_table();
		$this->assertNull( $this->log->cron_ticks_since( time() - DAY_IN_SECONDS ) );
	}

	/**
	 * SPEC §9: our own daily perfcron_prune_log event, scheduled once, and it prunes when it runs.
	 */
	public function test_daily_prune_event_is_scheduled_once_and_prunes(): void {
		wp_clear_scheduled_hook( RunLog::PRUNE_HOOK );
		$this->log->schedule_prune();
		$this->log->schedule_prune();
		$event = wp_get_scheduled_event( RunLog::PRUNE_HOOK );
		$this->assertNotFalse( $event );
		$this->assertSame( 'daily', $event->schedule );
		$this->assertCount( 1, array_filter( _get_cron_array(), static fn( $hooks ) => isset( $hooks[ RunLog::PRUNE_HOOK ] ) ) );

		$this->log->record( $this->row( array( 'started_at' => gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS ) ) ) );
		$this->log->record( $this->row() );
		$this->log->hook();
		do_action( RunLog::PRUNE_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- our own hook.
		remove_all_actions( RunLog::PRUNE_HOOK );
		$this->assertCount( 1, $this->log->recent( 10 ) );
		wp_clear_scheduled_hook( RunLog::PRUNE_HOOK );
	}

	/**
	 * Defaults are the free tier: 30 days, 10,000 rows (SPEC §4, §8 F6).
	 */
	public function test_defaults_are_the_free_limits(): void {
		$this->assertSame( 30, RunLog::DEFAULT_MAX_AGE_DAYS );
		$this->assertSame( 10000, RunLog::DEFAULT_MAX_ROWS );
	}

	/**
	 * With the defaults, a 29-day-old row stays and a 31-day-old row goes.
	 */
	public function test_default_prune_keeps_29_days_and_drops_31(): void {
		$now = time();
		$this->log->record(
			$this->row(
				array(
					'hook'       => 'kept',
					'started_at' => gmdate( 'Y-m-d H:i:s', $now - 29 * DAY_IN_SECONDS ),
				)
			)
		);
		$this->log->record(
			$this->row(
				array(
					'hook'       => 'gone',
					'started_at' => gmdate( 'Y-m-d H:i:s', $now - 31 * DAY_IN_SECONDS ),
				)
			)
		);

		$this->assertSame( 1, $this->log->prune() );
		$this->assertSame( array( 'kept' ), array_column( $this->log->recent( 10 ), 'hook' ) );
	}

	/**
	 * With the defaults, 10,005 recent rows are trimmed to exactly 10,000, the oldest going first.
	 */
	public function test_default_cap_keeps_the_newest_10000(): void {
		$now  = time();
		$rows = array();
		for ( $i = 1; $i <= 10005; $i++ ) {
			$rows[] = $this->row(
				array(
					'run_id'     => sprintf( 'r%015d', $i ),
					'hook'       => "h$i",
					'started_at' => gmdate( 'Y-m-d H:i:s', $now - $i ),
				)
			);
		}
		$this->assertSame( 10005, $this->log->record_many( $rows ) );

		$this->assertSame( 5, $this->log->prune() );
		$kept = array_column( $this->log->recent( 20000 ), 'hook' );
		$this->assertCount( 10000, $kept );
		$this->assertSame( 'h1', $kept[0], 'the newest survives' );
		$this->assertNotContains( 'h10005', $kept, 'the oldest goes first' );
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

	/**
	 * #234: the latest row per hook, in one query; hooks with no row are absent.
	 */
	public function test_last_runs_is_the_latest_row_per_hook_in_one_query(): void {
		$this->log->record_many(
			array(
				$this->run_of( 'a', '2026-01-01 00:00:00', 'ok', null ),
				$this->run_of( 'a', '2026-01-02 00:00:00', 'failed', "Boom\nin a.php:3" ),
				$this->run_of( 'b', '2026-01-03 00:00:00', 'skipped', null ),
				$this->run_of( 'b', '2026-01-01 00:00:00', 'failed', 'older' ),
				$this->run_of( 'other', '2026-01-04 00:00:00', 'ok', null ),
				$this->run_of( 'b', '2026-01-05 00:00:00', 'paused', null ), // Our own action, not a run.
			)
		);
		global $wpdb;
		$before = $wpdb->num_queries;
		$last   = $this->log->last_runs( array( 'a', 'b', 'never' ) );
		$this->assertSame( 1, $wpdb->num_queries - $before );

		$this->assertSame( array( 'a', 'b' ), array_keys( $last ) );
		$this->assertSame(
			array(
				'status'           => 'failed',
				'started_at'       => (int) strtotime( '2026-01-02 00:00:00 UTC' ),
				'error_first_line' => 'Boom',
			),
			$last['a']
		);
		$this->assertSame( 'skipped', $last['b']['status'] );
		$this->assertNull( $last['b']['error_first_line'] );
	}

	/**
	 * #234: no hooks sends no query; a missing table gives none, no error.
	 */
	public function test_last_runs_is_empty_with_no_hooks_or_no_table(): void {
		global $wpdb;
		$before = $wpdb->num_queries;
		$this->assertSame( array(), $this->log->last_runs( array() ) );
		$this->assertSame( $before, $wpdb->num_queries );

		$this->log->drop_table();
		$this->assertSame( array(), $this->log->last_runs( array( 'a' ) ) );
	}

	/**
	 * One run of a hook.
	 *
	 * @param string      $hook    Hook.
	 * @param string      $started Start (UTC, MySQL format).
	 * @param string      $status  ok, failed or skipped.
	 * @param string|null $error   Error.
	 * @return array<string, mixed>
	 */
	private function run_of( string $hook, string $started, string $status, ?string $error ): array {
		return $this->row(
			array(
				'hook'       => $hook,
				'started_at' => $started,
				'status'     => $status,
				'error'      => $error,
			)
		);
	}

	public function test_record_many_stores_the_activity_counts_or_null(): void {
		global $wpdb;
		$this->log->record_many(
			array(
				$this->row(
					array(
						'hook'        => 'with_counts',
						'http_count'  => 3,
						'http_failed' => 1,
						'mail_count'  => 2,
						'mail_failed' => 0,
						'query_count' => 70000,
					)
				),
				$this->row( array( 'hook' => 'without' ) ),
			)
		);
		$with = $wpdb->get_row( "SELECT * FROM {$this->log->table()} WHERE hook = 'with_counts'", ARRAY_A ); // phpcs:ignore WordPress.DB
		$none = $wpdb->get_row( "SELECT * FROM {$this->log->table()} WHERE hook = 'without'", ARRAY_A ); // phpcs:ignore WordPress.DB
		$this->assertSame( array( '3', '1', '2', '0', '70000' ), array( $with['http_count'], $with['http_failed'], $with['mail_count'], $with['mail_failed'], $with['query_count'] ) );
		$this->assertNull( $none['http_count'] );
		$this->assertNull( $none['query_count'] );
	}

	public function test_record_many_still_writes_when_the_activity_columns_are_missing(): void {
		global $wpdb;
		$wpdb->query( "ALTER TABLE {$this->log->table()} DROP COLUMN http_count, DROP COLUMN http_failed, DROP COLUMN mail_count, DROP COLUMN mail_failed, DROP COLUMN query_count" ); // phpcs:ignore WordPress.DB
		$this->assertSame( 1, $this->log->record_many( array( $this->row( array( 'hook' => 'still_logged' ) ) ) ) );
		$this->assertSame( 'still_logged', $this->log->recent( 1 )[0]['hook'] );
		$this->assertSame( 'upgrade', $this->log->last_failure()['during'] ?? null );
	}

	public function test_record_still_writes_when_the_activity_columns_are_missing(): void {
		global $wpdb;
		$wpdb->query( "ALTER TABLE {$this->log->table()} DROP COLUMN http_count, DROP COLUMN http_failed, DROP COLUMN mail_count, DROP COLUMN mail_failed, DROP COLUMN query_count" ); // phpcs:ignore WordPress.DB
		$this->assertTrue( $this->log->record( $this->row( array( 'http_count' => 2 ) ) ) );
		$this->assertSame( 'upgrade', $this->log->last_failure()['during'] ?? null );
	}

	/**
	 * SPEC §8 F14 Error: when the retry without the activity columns fails too, the failure is recorded
	 * as a write and nothing is printed. The retry runs under error suppression, as the first insert does.
	 */
	public function test_record_with_a_failed_retry_returns_false_and_prints_nothing(): void {
		global $wpdb;
		$wpdb->query( "ALTER TABLE {$this->log->table()} DROP COLUMN http_count, DROP COLUMN http_failed, DROP COLUMN mail_count, DROP COLUMN mail_failed, DROP COLUMN query_count" ); // phpcs:ignore WordPress.DB
		// The first insert names the activity columns and fails with "Unknown column"; the retry omits them and is broken too.
		$break = static fn( string $sql ): string => 1 === preg_match( '/^\s*INSERT INTO `?\w*perfcron_log`? \(/', $sql ) && ! str_contains( $sql, 'http_count' ) ? str_replace( 'VALUES', 'VALUES broken', $sql ) : $sql;
		add_filter( 'query', $break );
		$this->expectOutputString( '' );
		$result = $this->log->record( $this->row( array( 'http_count' => 2 ) ) );
		remove_filter( 'query', $break );
		$this->assertFalse( $result );
		$this->assertSame( 'write', $this->log->last_failure()['during'] ?? null );
	}
}
