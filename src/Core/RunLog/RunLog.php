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
 * screen reports it through table_exists() and last_failure() (SPEC §6.7).
 */
final class RunLog {

	// SPEC §4, §8 F6: the free log keeps 30 days and at most 10,000 rows.
	public const DEFAULT_MAX_AGE_DAYS = 30;
	public const DEFAULT_MAX_ROWS     = 10000;
	private const BATCH               = 500;
	private const INSERT_BATCH        = 100; // Rows per INSERT, so long errors can't pass max_allowed_packet (STANDARDS §4.4).
	private const VERSION_OPTION      = 'perfcron_db_version';

	// SPEC §6.7: the last failed write or table creation (LastFailure keeps it).
	public const FAILURE_TRANSIENT = LastFailure::TRANSIENT;

	// SPEC §9: our own daily event. TickRecorder prunes after each tick; this catches sites where cron rarely runs a hook.
	public const PRUNE_HOOK = 'perfcron_prune_log';

	/**
	 * The columns record() and record_many() accept, in INSERT order.
	 *
	 * @var string[]
	 */
	private const COLUMNS = array( 'run_id', 'hook', 'owner', 'started_at', 'duration_ms', 'peak_mem_kb', 'status', 'error', 'context', 'http_count', 'http_failed', 'mail_count', 'mail_failed', 'query_count' );

	/**
	 * The columns v0.2 added (SPEC §8 F14), at the end of COLUMNS: a write retries without them when they are missing.
	 *
	 * @var string[]
	 */
	private const ACTIVITY_COLUMNS = array( 'http_count', 'http_failed', 'mail_count', 'mail_failed', 'query_count' );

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
	http_count SMALLINT UNSIGNED NULL DEFAULT NULL,
	http_failed SMALLINT UNSIGNED NULL DEFAULT NULL,
	mail_count SMALLINT UNSIGNED NULL DEFAULT NULL,
	mail_failed SMALLINT UNSIGNED NULL DEFAULT NULL,
	query_count INT UNSIGNED NULL DEFAULT NULL,
	PRIMARY KEY  (id),
	KEY started_at (started_at),
	KEY hook_started (hook,started_at),
	KEY status_started (status,started_at)
) {$charset};"
		);
		$error = $this->db->last_error; // Before table_exists() clears it.
		if ( ! $this->table_exists() ) {
			( new LastFailure() )->remember( 'activate', $error );
			return false;
		}
		$missing = $this->missing_activity_column();
		if ( null !== $missing ) {
			// Not recorded as done: the next cron request or screen load tries again.
			( new LastFailure() )->remember( 'upgrade', '' !== $error ? $error : "Column {$missing} is missing from {$this->table}" );
			return false;
		}
		update_option( self::VERSION_OPTION, PERFCRON_DB_VERSION, false );
		return true;
	}

	/**
	 * The first activity column the table lacks, or null when all exist. One read, on upgrade only.
	 */
	private function missing_activity_column(): ?string {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$have = $this->db->get_col( "SHOW COLUMNS FROM {$this->table}" );
		foreach ( self::ACTIVITY_COLUMNS as $column ) {
			if ( ! in_array( $column, (array) $have, true ) ) {
				return $column;
			}
		}
		return null;
	}

	/**
	 * Whether a failed write was MySQL's unknown-column error (1054), as with a failed upgrade.
	 */
	private function unknown_column_error(): bool {
		return str_contains( $this->db->last_error, 'Unknown column' );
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
		// Suppression covers the retry too: a second failure must not print wpdb's error (issue #426).
		$suppress = $this->db->suppress_errors( true );
		$result   = $this->db->insert( $this->table, $data );
		if ( 1 !== $result && $this->unknown_column_error() && array_intersect_key( $data, array_flip( self::ACTIVITY_COLUMNS ) ) ) {
			$result = $this->db->insert( $this->table, array_diff_key( $data, array_flip( self::ACTIVITY_COLUMNS ) ) );
			if ( 1 === $result ) {
				( new LastFailure() )->remember( 'upgrade', 'Unknown column in ' . $this->table );
			}
		}
		$this->db->suppress_errors( $suppress );
		if ( 1 !== $result ) {
			( new LastFailure() )->remember( 'write', $this->db->last_error );
			return false;
		}
		return true;
	}

	/**
	 * Store many runs in multi-row INSERTs, at most INSERT_BATCH rows each (SPEC §10: one write per cron
	 * request). Returns the rows the database reports written: 0 when the table is missing.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows as for record().
	 */
	public function record_many( array $rows ): int {
		$written  = 0;
		$suppress = $this->db->suppress_errors( true );
		foreach ( array_chunk( $rows, self::INSERT_BATCH ) as $chunk ) {
			$written += $this->insert_chunk( $chunk );
		}
		$this->db->suppress_errors( $suppress );
		return $written;
	}

	/**
	 * One multi-row INSERT. When the activity columns are missing (a failed upgrade) it runs again
	 * without them, so the runs are still logged (SPEC §8 F14 Error).
	 *
	 * @param array<int, array<string, mixed>> $chunk Rows as for record().
	 */
	private function insert_chunk( array $chunk ): int {
		$result = $this->insert_rows( $chunk, self::COLUMNS );
		if ( false === $result && $this->unknown_column_error() ) {
			$result = $this->insert_rows( $chunk, array_diff( self::COLUMNS, self::ACTIVITY_COLUMNS ) );
			if ( false !== $result ) {
				( new LastFailure() )->remember( 'upgrade', 'Unknown column in ' . $this->table );
				return (int) $result;
			}
		}
		if ( false === $result ) {
			( new LastFailure() )->remember( 'write', $this->db->last_error );
		}
		return (int) $result;
	}

	/**
	 * INSERT the rows naming $columns. 0 when no row has a known key.
	 *
	 * @param array<int, array<string, mixed>> $rows    Rows.
	 * @param string[]                         $columns Columns to write.
	 * @return int|false Rows written, false on error.
	 */
	private function insert_rows( array $rows, array $columns ) {
		$values = array_filter( array_map( fn( array $row ): string => $this->values_sql( $row, $columns ), $rows ) );
		if ( ! $values ) {
			return 0;
		}
		$names = implode( ', ', $columns );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- each tuple is prepared in values_sql().
		$result = $this->db->query( "INSERT INTO {$this->table} ({$names}) VALUES " . implode( ', ', $values ) );
		return is_int( $result ) ? $result : false;
	}

	/**
	 * The last failed write or table creation, if one is stored. Read on our own screen only (SPEC §10).
	 *
	 * @return array{at: int, during: string, error: string}|null
	 */
	public function last_failure(): ?array {
		return ( new LastFailure() )->get();
	}

	/**
	 * The table's name, with the site prefix.
	 */
	public function table(): string {
		return $this->table;
	}

	/**
	 * One prepared `(…)` tuple in COLUMNS order. A missing key takes the column's DEFAULT, as with
	 * record(); null is NULL (prepare() would make it ''). Empty when the row has no known key.
	 *
	 * @param array<string, mixed> $row     A row.
	 * @param string[]             $columns Columns to write, in order.
	 */
	private function values_sql( array $row, array $columns ): string {
		if ( ! array_intersect_key( $row, array_flip( self::COLUMNS ) ) ) {
			return '';
		}
		$sql = array();
		foreach ( $columns as $column ) {
			if ( ! array_key_exists( $column, $row ) ) {
				$sql[] = 'DEFAULT';
			} elseif ( null === $row[ $column ] ) {
				$sql[] = 'NULL';
			} else {
				$sql[] = (string) $this->db->prepare( '%s', $row[ $column ] );
			}
		}
		return '(' . implode( ', ', $sql ) . ')';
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
	 * One page of rows for the Log screen, newest first, with the total that match. Null when the
	 * read failed (a missing table or a query error), so a failure never looks like an empty log.
	 *
	 * @param array{hook?: string, status?: string} $filters  Exact hook and status; empty values are ignored.
	 * @param int                                   $page     Page, from 1.
	 * @param int                                   $per_page Rows per page.
	 * @return array{total: int, rows: array<int, array<string, mixed>>}|null
	 */
	public function query( array $filters, int $page, int $per_page ): ?array {
		$where = array( '1=1' );
		foreach ( array( 'hook', 'status' ) as $column ) {
			if ( isset( $filters[ $column ] ) && '' !== $filters[ $column ] ) {
				$where[] = (string) $this->db->prepare( "{$column} = %s", $filters[ $column ] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the column is from the list above.
			}
		}
		$where    = implode( ' AND ', $where );
		$per_page = max( 1, $per_page );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;

		$suppress = $this->db->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$total = $this->db->get_var( "SELECT COUNT(*) FROM {$this->table} WHERE {$where}" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows   = $this->db->get_results( $this->db->prepare( "SELECT * FROM {$this->table} WHERE {$where} ORDER BY started_at DESC, id DESC LIMIT %d OFFSET %d", $per_page, $offset ), ARRAY_A ); // @phpstan-ignore argument.type
		$failed = '' !== $this->db->last_error;
		$this->db->suppress_errors( $suppress );

		if ( null === $total || ! is_array( $rows ) || $failed ) {
			return null;
		}
		return array(
			'total' => (int) $total,
			'rows'  => $rows,
		);
	}

	/**
	 * Number of failed runs that started at or after $since, on the (status, started_at) index.
	 * Null when the read failed (a missing table), so a failure never looks like "none".
	 *
	 * @param int $since Unix time.
	 */
	public function failures_since( int $since ): ?int {
		$suppress = $this->db->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count  = $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$this->table} WHERE status = 'failed' AND started_at >= %s", gmdate( 'Y-m-d H:i:s', $since ) ) ); // @phpstan-ignore argument.type
		$failed = '' !== $this->db->last_error;
		$this->db->suppress_errors( $suppress );
		return null === $count || $failed ? null : (int) $count;
	}

	/**
	 * The hooks with failed runs in [$since, $until), most failures first, then the latest failure first:
	 * F12's daily summary. Two queries: the counts on the (status, started_at) index, then the last row
	 * of each listed hook. Null when a read failed (a missing table), so a failure never looks like "none".
	 *
	 * @param int                $since   Unix time, inclusive.
	 * @param int                $until   Unix time, exclusive.
	 * @param int                $limit   Most hooks to list; the rest are only counted.
	 * @param array<int, string> $exclude Hooks left out (the summary's own failed send).
	 * @return array{total_hooks: int, hooks: array<int, array{hook: string, count: int, last_at: int, owner: string, error_first_line: string}>}|null
	 */
	public function failed_hooks_since( int $since, int $until, int $limit = 20, array $exclude = array() ): ?array {
		$not_in   = $exclude ? ' AND hook NOT IN (' . implode( ', ', array_fill( 0, count( $exclude ), '%s' ) ) . ')' : '';
		$args     = array_merge( array( gmdate( 'Y-m-d H:i:s', $since ), gmdate( 'Y-m-d H:i:s', $until ) ), array_values( $exclude ) );
		$suppress = $this->db->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the NOT IN list is placeholders only.
		$groups = $this->db->get_results( $this->db->prepare( "SELECT hook, COUNT(*) AS failures, MAX(started_at) AS last_at, MAX(id) AS last_id FROM {$this->table} WHERE status = 'failed' AND started_at >= %s AND started_at < %s{$not_in} GROUP BY hook ORDER BY failures DESC, last_at DESC, hook ASC", ...$args ), ARRAY_A ); // @phpstan-ignore argument.type
		$failed = '' !== $this->db->last_error || ! is_array( $groups );
		$listed = $failed ? array() : array_slice( $groups, 0, max( 1, $limit ) );
		$last   = array();
		if ( $listed ) {
			$ids = array_map( static fn( array $group ): int => (int) $group['last_id'], $listed );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the IN list is placeholders only.
			$rows   = $this->db->get_results( $this->db->prepare( "SELECT id, owner, error FROM {$this->table} WHERE id IN (" . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', ...$ids ), ARRAY_A ); // @phpstan-ignore argument.type
			$failed = '' !== $this->db->last_error || ! is_array( $rows ); // @phpstan-ignore notIdentical.alwaysFalse (each query resets last_error)
			$last   = is_array( $rows ) ? array_column( $rows, null, 'id' ) : array();
		}
		$this->db->suppress_errors( $suppress );
		if ( $failed ) {
			return null;
		}
		$hooks = array();
		foreach ( $listed as $group ) {
			$row     = $last[ $group['last_id'] ] ?? array();
			$hooks[] = array(
				'hook'             => (string) $group['hook'],
				'count'            => (int) $group['failures'],
				'last_at'          => (int) strtotime( $group['last_at'] . ' UTC' ),
				'owner'            => (string) ( $row['owner'] ?? '' ),
				'error_first_line' => (string) strtok( trim( (string) ( $row['error'] ?? '' ) ) . "\n", "\r\n" ),
			);
		}
		return array(
			'total_hooks' => count( (array) $groups ),
			'hooks'       => $hooks,
		);
	}

	/**
	 * Failed runs by day and hook (F13's last seven days). The day is the index into $day_starts, found
	 * with a CASE on the boundaries (computed by the caller in site time, so no time-zone tables are
	 * needed). One grouped query on the (status, started_at) index, then one lookup of each group's
	 * newest row for owner and error. Null when a read failed (a missing table).
	 *
	 * @param array<int, int> $day_starts Unix times of each day's start, oldest first, ascending.
	 * @param int             $until      Unix time, exclusive.
	 * @param int             $limit      Most groups.
	 * @return array<int, array{day: int, hook: string, count: int, last_at: int, owner: string, error: string}>|null
	 */
	public function failures_by_day( array $day_starts, int $until, int $limit = 200 ): ?array {
		$starts = array_values( $day_starts );
		if ( ! $starts ) {
			return array();
		}
		$case = 'CASE';
		for ( $i = count( $starts ) - 1; $i > 0; $i-- ) {
			$case .= $this->db->prepare( ' WHEN started_at >= %s THEN %d', gmdate( 'Y-m-d H:i:s', $starts[ $i ] ), $i ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		$case    .= ' ELSE 0 END';
		$suppress = $this->db->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $case is prepared above.
		$groups = $this->db->get_results( $this->db->prepare( "SELECT {$case} AS day_index, hook, COUNT(*) AS failures, MAX(started_at) AS last_at, MAX(id) AS last_id FROM {$this->table} WHERE status = 'failed' AND started_at >= %s AND started_at < %s GROUP BY day_index, hook ORDER BY day_index ASC, failures DESC, last_at DESC, hook ASC LIMIT %d", gmdate( 'Y-m-d H:i:s', $starts[0] ), gmdate( 'Y-m-d H:i:s', $until ), max( 1, $limit ) ), ARRAY_A ); // @phpstan-ignore argument.type
		$failed = '' !== $this->db->last_error || ! is_array( $groups );
		$groups = is_array( $groups ) ? $groups : array();
		$last   = array();
		if ( ! $failed && $groups ) {
			$ids = array_map( static fn( array $group ): int => (int) $group['last_id'], $groups );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the IN list is placeholders only.
			$rows   = $this->db->get_results( $this->db->prepare( "SELECT id, owner, error FROM {$this->table} WHERE id IN (" . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', ...$ids ), ARRAY_A ); // @phpstan-ignore argument.type
			$failed = '' !== $this->db->last_error || ! is_array( $rows ); // @phpstan-ignore notIdentical.alwaysFalse (each query resets last_error)
			$last   = is_array( $rows ) ? array_column( $rows, null, 'id' ) : array();
		}
		$this->db->suppress_errors( $suppress );
		if ( $failed ) {
			return null;
		}
		$out = array();
		foreach ( $groups as $group ) {
			$row   = $last[ $group['last_id'] ] ?? array();
			$out[] = array(
				'day'     => (int) $group['day_index'],
				'hook'    => (string) $group['hook'],
				'count'   => (int) $group['failures'],
				'last_at' => (int) strtotime( $group['last_at'] . ' UTC' ),
				'owner'   => (string) ( $row['owner'] ?? '' ),
				'error'   => (string) ( $row['error'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * When each cron request (context `cron`, one run_id each) started at or after $since, as Unix
	 * times, oldest first: the Traffic check's tick history. One query on the started_at index.
	 * Null when the read failed (a missing table), so a failure never looks like "no ticks".
	 *
	 * @param int $since Unix time.
	 * @return array<int, int>|null
	 */
	public function cron_ticks_since( int $since ): ?array {
		$suppress = $this->db->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$starts = $this->db->get_col( $this->db->prepare( "SELECT MIN(started_at) AS tick FROM {$this->table} WHERE started_at >= %s AND context = 'cron' GROUP BY run_id ORDER BY tick", gmdate( 'Y-m-d H:i:s', $since ) ) ); // @phpstan-ignore argument.type
		$failed = '' !== $this->db->last_error;
		$this->db->suppress_errors( $suppress );
		if ( $failed ) {
			return null;
		}
		return array_map( static fn( $start ): int => (int) strtotime( $start . ' UTC' ), $starts );
	}

	/**
	 * The latest run of each hook, keyed by hook: the Events screen's "Last run" column (#234). One
	 * query on the (hook, started_at) index for all the hooks. Only runs count: the rows our own
	 * actions write (deleted, paused, …) are not runs. A hook with no run is absent; a failed read
	 * (a missing table) gives an empty array, never an error.
	 *
	 * @param array<int, string> $hooks Hooks on the page.
	 * @return array<string, array{status: string, started_at: int, error_first_line: string|null}>
	 */
	public function last_runs( array $hooks ): array {
		$hooks = array_values( array_unique( array_map( 'strval', $hooks ) ) );
		if ( ! $hooks ) {
			return array();
		}
		$in       = implode( ', ', array_fill( 0, count( $hooks ), '%s' ) );
		$suppress = $this->db->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the IN list is placeholders only.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT l.hook, l.status, l.started_at, l.error FROM {$this->table} l WHERE l.hook IN ({$in}) AND l.id = (SELECT m.id FROM {$this->table} m WHERE m.hook = l.hook AND m.status IN ('ok', 'failed', 'no_handler', 'skipped') ORDER BY m.started_at DESC, m.id DESC LIMIT 1)", ...$hooks ), ARRAY_A ); // @phpstan-ignore argument.type
		$this->db->suppress_errors( $suppress );

		$latest = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$error = trim( (string) $row['error'] );
			$first = '' === $error ? null : (string) strtok( $error, "\r\n" );

			$latest[ (string) $row['hook'] ] = array(
				'status'           => (string) $row['status'],
				'started_at'       => (int) strtotime( $row['started_at'] . ' UTC' ),
				'error_first_line' => $first,
			);
		}
		return $latest;
	}

	/**
	 * Each hook the log holds, once, sorted: the Log screen's hook filter. Reads the (hook, started_at) index only.
	 *
	 * @param int $limit Most hooks to list.
	 * @return array<int, string>
	 */
	public function hooks( int $limit = 500 ): array {
		$suppress = $this->db->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$hooks = $this->db->get_col( $this->db->prepare( "SELECT DISTINCT hook FROM {$this->table} ORDER BY hook LIMIT %d", max( 1, $limit ) ) ); // @phpstan-ignore argument.type
		$this->db->suppress_errors( $suppress );
		return array_map( 'strval', $hooks );
	}

	/**
	 * Run the daily prune when our event fires, and make sure the event exists on admin loads
	 * (a network activation or an update skips the activation hook on some sites).
	 */
	public function hook(): void {
		add_action( self::PRUNE_HOOK, array( $this, 'prune_daily' ) );
		add_action( 'admin_init', array( $this, 'schedule_prune' ) );
	}

	/**
	 * Schedule the daily prune unless it is already scheduled. Reads the cron option only, no query.
	 */
	public function schedule_prune(): void {
		if ( false === wp_next_scheduled( self::PRUNE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PRUNE_HOOK );
		}
	}

	/**
	 * The daily event's handler: prune with the free limits. Cron passes no arguments.
	 */
	public function prune_daily(): void {
		$this->prune();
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
