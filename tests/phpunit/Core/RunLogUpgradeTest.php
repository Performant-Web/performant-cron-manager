<?php
/**
 * The run log's upgrade from the v0.1 table (SPEC §12, §14 "v0.2 upgrade").
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests\Core;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\TickRecorder;
use WP_UnitTestCase;

/**
 * Covers RunLog::create_table() on an existing v0.1 table.
 */
class RunLogUpgradeTest extends WP_UnitTestCase {

	/**
	 * Run log under test.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Start from the v0.1 table with three rows, at schema version 1.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->log = new RunLog( $wpdb );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$table   = $this->log->table();
		$charset = $wpdb->get_charset_collate();
		// phpcs:disable WordPress.DB
		$wpdb->query(
			"CREATE TABLE {$table} (
	id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	run_id CHAR(16) NOT NULL DEFAULT '',
	hook VARCHAR(191) NOT NULL DEFAULT '',
	owner VARCHAR(191) NOT NULL DEFAULT '',
	started_at DATETIME NOT NULL,
	duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
	peak_mem_kb INT UNSIGNED NOT NULL DEFAULT 0,
	status VARCHAR(16) NOT NULL DEFAULT '',
	error TEXT NULL,
	context VARCHAR(24) NOT NULL DEFAULT '',
	PRIMARY KEY  (id),
	KEY started_at (started_at),
	KEY hook_started (hook,started_at),
	KEY status_started (status,started_at)
) {$charset}"
		);
		// phpcs:enable WordPress.DB
		for ( $i = 1; $i <= 3; $i++ ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$table,
				array(
					'run_id'      => 'run' . $i,
					'hook'        => 'hook_' . $i,
					'owner'       => 'core',
					'started_at'  => '2026-01-0' . $i . ' 10:00:00',
					'duration_ms' => $i * 10,
					'peak_mem_kb' => $i * 100,
					'status'      => 'ok',
					'error'       => null,
					'context'     => 'cron',
				)
			);
		}
		update_option( 'perfcron_db_version', '1', false );
	}

	/**
	 * Remove the table, option and failure.
	 */
	public function tear_down() {
		remove_all_filters( 'query' );
		parent::tear_down();
		$this->log->drop_table();
		delete_transient( RunLog::FAILURE_TRANSIENT );
	}

	/**
	 * The rows, column by column.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function rows(): array {
		global $wpdb;
		return (array) $wpdb->get_results( "SELECT * FROM {$this->log->table()} ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	public function test_upgrade_adds_the_columns_and_leaves_the_rows_alone(): void {
		$before = $this->rows();
		$this->assertCount( 3, $before );
		( new TickRecorder( $this->log, new OwnerResolver() ) )->maybe_upgrade_table();

		$this->assertSame( '2', get_option( 'perfcron_db_version' ) );
		$after = $this->rows();
		$this->assertCount( 3, $after );
		foreach ( $after as $i => $row ) {
			foreach ( array( 'http_count', 'http_failed', 'mail_count', 'mail_failed', 'query_count' ) as $column ) {
				$this->assertArrayHasKey( $column, $row );
				$this->assertNull( $row[ $column ] );
				unset( $row[ $column ] );
			}
			$this->assertSame( $before[ $i ], $row );
		}

		( new TickRecorder( $this->log, new OwnerResolver() ) )->maybe_upgrade_table();
		$this->assertSame( $after, $this->rows() );
	}

	public function test_a_column_that_cannot_be_added_keeps_the_old_version_and_remembers_the_failure(): void {
		add_filter(
			'query',
			static fn( $sql ) => str_starts_with( ltrim( (string) $sql ), 'ALTER TABLE' ) ? 'ALTER TABLE perfcron_no_such_table ADD x INT' : $sql
		);
		global $wpdb;
		$wpdb->suppress_errors( true );
		$this->assertFalse( $this->log->create_table() );
		$wpdb->suppress_errors( false );
		$this->assertSame( '1', get_option( 'perfcron_db_version' ) );
		$this->assertSame( 'upgrade', $this->log->last_failure()['during'] ?? null );
	}
}
