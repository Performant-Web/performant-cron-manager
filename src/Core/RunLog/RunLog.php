<?php
/**
 * C5 Run-log storage: the perfcron_log table, its retention and cap (SPEC §9 RunLog, §11, §14).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Core\RunLog;

use wpdb;

/**
 * Table access only. Nothing here throws: cron must keep working when the log is broken, and the
 * screen reports it through table_exists() (SPEC §6.7).
 */
final class RunLog {

	public const DEFAULT_MAX_AGE_DAYS = 7;
	public const DEFAULT_MAX_ROWS     = 5000;
	private const BATCH               = 500;
	private const VERSION_OPTION      = 'perfcron_db_version';

	/**
	 * The columns record() accepts.
	 *
	 * @var string[]
	 */
	private const COLUMNS = array( 'run_id', 'hook', 'owner', 'started_at', 'duration_ms', 'peak_mem_kb', 'status', 'error', 'context' );

	/**
	 * Table name with the site prefix.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Create a run log on a database connection.
	 *
	 * @param wpdb $db Database.
	 */
	public function __construct( private wpdb $db ) {
		$this->table = $db->prefix . 'perfcron_log';
	}

	/**
	 * Create or update the table with dbDelta, verify it, and record the schema version.
	 */
	public function create_table(): bool {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $this->db->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$this->table} (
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
) {$charset};"
		);
		if ( ! $this->table_exists() ) {
			return false;
		}
		update_option( self::VERSION_OPTION, PERFCRON_DB_VERSION, false );
		return true;
	}

	/**
	 * Whether the table exists.
	 */
	public function table_exists(): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $this->table ) ) ) === $this->table;
	}

	/**
	 * Drop the table and forget the schema version.
	 */
	public function drop_table(): void {
		$this->db->query( "DROP TABLE IF EXISTS {$this->table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		delete_option( self::VERSION_OPTION );
	}

	/**
	 * Uninstall: remove the table and option unless the user chose to keep data.
	 *
	 * @param bool $keep_data The "keep data on uninstall" setting.
	 */
	public function remove_data( bool $keep_data ): void {
		if ( ! $keep_data ) {
			$this->drop_table();
		}
	}

	/**
	 * Store one run. False when the write failed (for example, the table is missing).
	 *
	 * @param array<string, mixed> $row Keys as in COLUMNS; unknown keys are ignored.
	 */
	public function record( array $row ): bool {
		$data = array_intersect_key( $row, array_flip( self::COLUMNS ) );
		if ( ! $data ) {
			return false;
		}
		$suppress = $this->db->suppress_errors( true );
		$result   = $this->db->insert( $this->table, $data );
		$this->db->suppress_errors( $suppress );
		return 1 === $result;
	}

	/**
	 * The newest rows first. Empty when the table is missing.
	 *
	 * @param int $limit Maximum rows.
	 * @return array<int, array<string, mixed>>
	 */
	public function recent( int $limit = 50 ): array {
		$suppress = $this->db->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM {$this->table} ORDER BY started_at DESC, id DESC LIMIT %d", max( 1, $limit ) ), ARRAY_A ); // @phpstan-ignore argument.type
		$this->db->suppress_errors( $suppress );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * One page of rows matching the filters, newest first, and how many match in all.
	 * Null when the table is missing or the query failed, so the screen can say so (SPEC §6.7).
	 *
	 * @param string $hook   Exact hook name, or '' for any.
	 * @param string $status Status, or '' for any.
	 * @param int    $limit  Rows per page.
	 * @param int    $offset Rows to skip.
	 * @return array{total: int, rows: array<int, array<string, mixed>>}|null
	 */
	public function find( string $hook, string $status, int $limit, int $offset ): ?array {
		if ( ! $this->table_exists() ) {
			return null;
		}
		$where    = $this->where( $hook, $status );
		$suppress = $this->db->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = $this->db->get_var( "SELECT COUNT(*) FROM {$this->table} WHERE {$where}" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM {$this->table} WHERE {$where} ORDER BY started_at DESC, id DESC LIMIT %d OFFSET %d", max( 1, $limit ), max( 0, $offset ) ), ARRAY_A ); // @phpstan-ignore argument.type
		$this->db->suppress_errors( $suppress );
		if ( null === $total || ! is_array( $rows ) ) {
			return null;
		}
		return array(
			'total' => (int) $total,
			'rows'  => $rows,
		);
	}

	/**
	 * The distinct hooks in the log, sorted, for the screen's hook filter. Empty when the table is missing.
	 *
	 * @param int $limit Maximum hooks.
	 * @return string[]
	 */
	public function hooks( int $limit = 500 ): array {
		$suppress = $this->db->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$hooks = $this->db->get_col( $this->db->prepare( "SELECT DISTINCT hook FROM {$this->table} ORDER BY hook LIMIT %d", max( 1, $limit ) ) ); // @phpstan-ignore argument.type
		$this->db->suppress_errors( $suppress );
		return array_map( 'strval', $hooks );
	}

	/**
	 * A prepared WHERE condition for the filters. The (hook, started_at) and (status, started_at)
	 * indexes serve each filter on its own.
	 *
	 * @param string $hook   Exact hook name, or ''.
	 * @param string $status Status, or ''.
	 */
	private function where( string $hook, string $status ): string {
		$clauses = array( '1=1' );
		if ( '' !== $hook ) {
			$clauses[] = (string) $this->db->prepare( 'hook = %s', $hook );
		}
		if ( '' !== $status ) {
			$clauses[] = (string) $this->db->prepare( 'status = %s', $status );
		}
		return implode( ' AND ', $clauses );
	}

	/**
	 * Delete rows older than the age, then trim to the cap keeping the newest. Batched, never one big delete.
	 *
	 * @param int $max_age_days Maximum age in days.
	 * @param int $max_rows     Maximum rows kept.
	 * @return int Rows deleted.
	 */
	public function prune( int $max_age_days = self::DEFAULT_MAX_AGE_DAYS, int $max_rows = self::DEFAULT_MAX_ROWS ): int {
		if ( ! $this->table_exists() ) {
			return 0;
		}
		$cutoff  = gmdate( 'Y-m-d H:i:s', time() - $max_age_days * DAY_IN_SECONDS );
		$deleted = $this->delete_batches( $this->db->prepare( 'started_at < %s', $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$oldest_kept = $this->db->get_var( $this->db->prepare( "SELECT id FROM {$this->table} ORDER BY started_at DESC, id DESC LIMIT 1 OFFSET %d", max( 0, $max_rows - 1 ) ) ); // @phpstan-ignore argument.type
		if ( null !== $oldest_kept ) {
			$kept_at  = $this->db->get_var( $this->db->prepare( "SELECT started_at FROM {$this->table} WHERE id = %d", $oldest_kept ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared // @phpstan-ignore argument.type
			$deleted += $this->delete_batches( $this->db->prepare( '(started_at < %s OR (started_at = %s AND id < %d))', $kept_at, $kept_at, $oldest_kept ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		return $deleted;
	}

	/**
	 * Delete matching rows, 500 at a time.
	 *
	 * @param string $where A prepared WHERE condition.
	 */
	private function delete_batches( ?string $where ): int {
		$where = (string) $where;
		$total = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$count  = (int) $this->db->query( "DELETE FROM {$this->table} WHERE {$where} LIMIT " . self::BATCH );
			$total += $count;
		} while ( self::BATCH === $count );
		return $total;
	}
}
