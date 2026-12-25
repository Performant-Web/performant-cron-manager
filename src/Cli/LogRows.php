<?php
/**
 * The rows `wp performant-cron log` prints (SPEC §9 #14, §8 F6).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Cli;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\OwnerResolver;

/**
 * One flat row per run-log row, newest first, read through RunLog::query() as GET /log and the Log
 * screen are, so the filters give the same rows.
 */
final class LogRows {

	/**
	 * Fields shown when --fields isn't given.
	 *
	 * @var string[]
	 */
	public const DEFAULT_FIELDS = array( 'started_at', 'hook', 'owner', 'status', 'duration_ms', 'peak_mem_kb', 'context', 'error', 'http_requests', 'http_failed', 'emails', 'emails_failed', 'queries' );

	// The Log screen's and GET /log's page size: the run log can hold thousands of rows (SPEC §8 F6).
	public const DEFAULT_LIMIT = 50;

	/**
	 * Create the row builder.
	 *
	 * @param RunLog        $log    Run log.
	 * @param OwnerResolver $owners Owner resolver, for the labels the Log screen shows.
	 */
	public function __construct( private RunLog $log, private OwnerResolver $owners ) {}

	/**
	 * Matching rows, newest first. Null when the log could not be read (see failure()), so a missing
	 * table never looks like an empty log (SPEC §6.7).
	 *
	 * @param string $hook   Only this exact hook ('' for all).
	 * @param string $status Only this status ('' for all).
	 * @param int    $limit  Most rows; 0 for every matching row.
	 * @param string $format WP-CLI output format: table and csv get the error's first line only.
	 * @return array<int, array<string, mixed>>|null
	 */
	public function read( string $hook, string $status, int $limit, string $format ): ?array {
		// LIMIT takes an unsigned BIGINT, so PHP_INT_MAX is "no limit" in one query.
		$result = $this->query( $hook, $status, $limit > 0 ? $limit : PHP_INT_MAX );
		if ( null === $result ) {
			return null;
		}
		$labels = $this->owners->stored_labels( array_map( 'strval', array_column( $result['rows'], 'owner' ) ) );
		$whole  = ! in_array( $format, array( 'table', 'csv' ), true );
		return array_map( fn( array $row ): array => $this->row( $row, $labels, $whole ), $result['rows'] );
	}

	/**
	 * One page of matching rows, newest first, with whole errors: the CSV export reads the log in
	 * these batches (SPEC §8 F11). Null when the log could not be read.
	 *
	 * @param string $hook     Only this exact hook ('' for all).
	 * @param string $status   Only this status ('' for all).
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Rows per page.
	 * @return array<int, array<string, mixed>>|null
	 */
	public function page( string $hook, string $status, int $page, int $per_page ): ?array {
		$result = $this->log->query(
			array(
				'hook'   => $hook,
				'status' => $status,
			),
			$page,
			$per_page
		);
		if ( null === $result ) {
			return null;
		}
		$labels = $this->owners->stored_labels( array_map( 'strval', array_column( $result['rows'], 'owner' ) ) );
		return array_map( fn( array $row ): array => $this->row( $row, $labels, true ), $result['rows'] );
	}

	/**
	 * Whether the run log table exists, so a failed read can say why.
	 */
	public function table_exists(): bool {
		return $this->log->table_exists();
	}

	/**
	 * How many rows match, whatever the limit (`--format=count`). Null when the log could not be read.
	 *
	 * @param string $hook   Only this exact hook ('' for all).
	 * @param string $status Only this status ('' for all).
	 */
	public function count( string $hook, string $status ): ?int {
		return $this->query( $hook, $status, 1 )['total'] ?? null;
	}

	/**
	 * Why the log could not be read, and the fix: the Log screen's words (SPEC §6.7, §8 F6).
	 */
	public function failure(): string {
		if ( ! $this->log->table_exists() ) {
			return __( 'Run log unavailable: table missing.', 'performant-cron-manager' ) . ' '
				. __( 'Fix: choose Repair on Tools > Cron Manager > Log, or reactivate the plugin: wp plugin deactivate performant-cron-manager && wp plugin activate performant-cron-manager', 'performant-cron-manager' );
		}
		return __( "Couldn't read the run log.", 'performant-cron-manager' ) . ' '
			. __( 'Fix: try again; if it keeps failing, check the database with wp db check.', 'performant-cron-manager' );
	}

	/**
	 * One page from the start of the matching rows.
	 *
	 * @param string $hook   Exact hook or ''.
	 * @param string $status Status or ''.
	 * @param int    $limit  Rows.
	 * @return array{total: int, rows: array<int, array<string, mixed>>}|null
	 */
	private function query( string $hook, string $status, int $limit ): ?array {
		return $this->log->query(
			array(
				'hook'   => $hook,
				'status' => $status,
			),
			1,
			$limit
		);
	}

	/**
	 * One CLI record from a table row.
	 *
	 * @param array<string, mixed>  $row    Row from the table (started_at is UTC).
	 * @param array<string, string> $labels Owner labels by stored owner.
	 * @param bool                  $whole  Keep the whole error (JSON, YAML) rather than its first line.
	 * @return array<string, mixed>
	 */
	private function row( array $row, array $labels, bool $whole ): array {
		$owner = (string) $row['owner'];
		$error = (string) ( $row['error'] ?? '' );
		if ( ! $whole && '' !== trim( $error ) ) {
			$error = (string) strtok( trim( $error ), "\r\n" );
		}
		return array(
			'started_at'     => Format::local( (int) strtotime( $row['started_at'] . ' UTC' ) ),
			'hook'           => (string) $row['hook'],
			'owner'          => '' === $owner ? '' : ( $labels[ $owner ] ?? $owner ),
			'status'         => (string) $row['status'],
			'duration_ms'    => (int) $row['duration_ms'],
			'peak_mem_kb'    => (int) $row['peak_mem_kb'],
			'context'        => (string) $row['context'],
			'error'          => $error,
			// Counts only, never addresses or request data (SPEC F14); null for a row from before v0.2.
			'http_requests'  => $this->activity_count( $row, 'http_count' ),
			'http_failed'    => $this->activity_count( $row, 'http_failed' ),
			'emails'         => $this->activity_count( $row, 'mail_count' ),
			'emails_failed'  => $this->activity_count( $row, 'mail_failed' ),
			'queries'        => $this->activity_count( $row, 'query_count' ),
			'id'             => (int) $row['id'],
			'run_id'         => (string) $row['run_id'],
			'started_at_utc' => (string) $row['started_at'],
		);
	}

	/**
	 * One activity count from a table row: an integer, or null when the row was logged before v0.2.
	 *
	 * @param array<string, mixed> $row    Row from the table.
	 * @param string               $column Column name.
	 */
	private function activity_count( array $row, string $column ): ?int {
		return isset( $row[ $column ] ) ? (int) $row[ $column ] : null;
	}
}
