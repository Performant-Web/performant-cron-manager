<?php
/**
 * CSV exports of the run log and the Events list (SPEC §8 F11, §9 `CsvExport`).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Cli\EventRows;
use Performant\CronManager\Cli\LogRows;
use Performant\CronManager\Core\RunLog\RunLog;

/**
 * `admin-post.php?action=perfcron_export&what=log|events`: the rows the screen's filters show, every
 * one, as a CSV download. Read and written 500 rows at a time, so a full log or cron list never sits
 * in memory at once. REST answers JSON, so the download is an admin-post action.
 */
final class CsvExport {

	public const ACTION = 'perfcron_export';

	public const BATCH = 500;

	/**
	 * Create the export.
	 *
	 * @param LogRows   $rows   The run log's rows, formatted as WP-CLI prints them.
	 * @param EventRows $events The events, as WP-CLI prints them, with the Events list's filters.
	 * @param RunLog    $log    The run log, for each event's last run.
	 */
	public function __construct( private LogRows $rows, private EventRows $events, private RunLog $log ) {}

	/**
	 * Register the admin-post action.
	 */
	public function hook(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * The link the Log tab's Export CSV button starts from; log.js adds the filters.
	 */
	public static function log_url(): string {
		return self::url( 'log' );
	}

	/**
	 * The link the Events tab's Export CSV button starts from; events.js adds the filters.
	 */
	public static function events_url(): string {
		return self::url( 'events' );
	}

	/**
	 * A nonce-protected export link.
	 *
	 * @param string $what `log` or `events`.
	 */
	private static function url( string $what ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&what=' . $what ), self::ACTION );
	}

	/**
	 * The admin-post handler: end PHP's output buffers so each batch reaches the browser, send, stop.
	 */
	public function handle(): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		$output = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a stream, not a file.
		if ( false === $output ) {
			wp_die( esc_html__( 'Could not start the download.', 'performant-cron-manager' ), '', array( 'response' => 500 ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- serve() checks the nonce first.
		$this->serve( wp_unslash( $_GET ), $output );
		exit;
	}

	/**
	 * Check the request, then write the CSV to $output. Every refusal is a wp_die() with its status.
	 *
	 * @param array<string, mixed> $params Query parameters.
	 * @param resource             $output Writable stream.
	 */
	public function serve( array $params, $output ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to export this list.', 'performant-cron-manager' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );

		if ( 'events' === ( $params['what'] ?? '' ) ) {
			$this->serve_events( $params, $output );
			return;
		}

		$hook   = is_string( $params['hook'] ?? null ) ? $params['hook'] : '';
		$status = is_string( $params['status'] ?? null ) ? $params['status'] : '';
		$valid  = 'log' === ( $params['what'] ?? '' ) && strlen( $hook ) <= 191
			&& ( '' === $status || isset( LogScreen::statuses()[ $status ] ) );
		if ( ! $valid ) {
			wp_die( esc_html__( 'Unknown export or filter.', 'performant-cron-manager' ), '', array( 'response' => 400 ) );
		}

		$first = $this->rows->page( $hook, $status, 1, self::BATCH );
		if ( null === $first ) {
			$this->unavailable();
		}
		$this->send_headers( 'log' );
		$this->write( $output, $hook, $status, (array) $first );
	}

	/**
	 * Header row, then batches until one comes back short. Each batch is flushed before the next is read.
	 *
	 * @param resource                         $output Writable stream.
	 * @param string                           $hook   Exact hook or ''.
	 * @param string                           $status Status or ''.
	 * @param array<int, array<string, mixed>> $batch  The first batch, already read.
	 */
	private function write( $output, string $hook, string $status, array $batch ): void {
		CsvWriter::bom( $output );
		CsvWriter::row( $output, self::columns() );
		$page = 1;
		while ( true ) {
			foreach ( $batch as $row ) {
				CsvWriter::row( $output, self::cells( $row ) );
			}
			fflush( $output );
			flush();
			if ( count( $batch ) < self::BATCH ) {
				return;
			}
			++$page;
			$batch = $this->rows->page( $hook, $status, $page, self::BATCH ) ?? array();
		}
	}

	/**
	 * The Events list's export: the filters it accepts (GET /events) or a 400, then one CSV row per event.
	 *
	 * @param array<string, mixed> $params Query parameters.
	 * @param resource             $output Writable stream.
	 */
	private function serve_events( array $params, $output ): void {
		$status  = is_string( $params['status'] ?? null ) ? $params['status'] : '';
		$owner   = is_string( $params['owner'] ?? null ) ? $params['owner'] : '';
		$search  = is_string( $params['search'] ?? null ) ? $params['search'] : '';
		$pattern = '~^(?:' . implode( '|', RestController::OWNERS ) . '|(?:' . implode( '|', CronReader::OWNER_TYPES ) . '):[^:/\\\\]+)$~';
		$valid   = ( '' === $status || in_array( $status, RestController::STATUSES, true ) )
			&& ( '' === $owner || 1 === preg_match( $pattern, $owner ) );
		if ( ! $valid ) {
			wp_die( esc_html__( 'Unknown export or filter.', 'performant-cron-manager' ), '', array( 'response' => 400 ) );
		}

		$this->send_headers( 'events' );
		CsvWriter::bom( $output );
		CsvWriter::row( $output, CsvEventRows::columns() );
		$batch = array();
		foreach ( $this->events->rows( $status, $owner, $search ) as $event ) {
			$batch[] = $event;
			if ( count( $batch ) === self::BATCH ) {
				$this->write_events( $output, $batch );
				$batch = array();
			}
		}
		$this->write_events( $output, $batch );
	}

	/**
	 * One batch of events: their last runs are read with one query, then the rows are written and flushed.
	 *
	 * @param resource                         $output Writable stream.
	 * @param array<int, array<string, mixed>> $batch  Events, at most BATCH.
	 */
	private function write_events( $output, array $batch ): void {
		if ( array() !== $batch ) {
			$last = $this->log->last_runs( array_column( $batch, 'hook' ) );
			foreach ( $batch as $event ) {
				CsvWriter::row( $output, CsvEventRows::cells( $event, $last[ (string) $event['hook'] ] ?? null ) );
			}
		}
		fflush( $output );
		flush();
	}

	/**
	 * The header row of the run log.
	 *
	 * @return string[]
	 */
	private static function columns(): array {
		return array(
			__( 'Started', 'performant-cron-manager' ),
			__( 'Hook', 'performant-cron-manager' ),
			__( 'Owner', 'performant-cron-manager' ),
			__( 'Status', 'performant-cron-manager' ),
			__( 'Duration (ms)', 'performant-cron-manager' ),
			__( 'Peak memory (KB)', 'performant-cron-manager' ),
			__( 'Ran from', 'performant-cron-manager' ),
			__( 'Error', 'performant-cron-manager' ),
			__( 'HTTP requests', 'performant-cron-manager' ),
			__( 'HTTP failed', 'performant-cron-manager' ),
			__( 'Emails', 'performant-cron-manager' ),
			__( 'Emails failed', 'performant-cron-manager' ),
			__( 'Queries', 'performant-cron-manager' ),
		);
	}

	/**
	 * One CSV row from a LogRows record: the start in site time with its offset, the Log tab's labels.
	 *
	 * @param array<string, mixed> $row LogRows record.
	 * @return array<int, string|int>
	 */
	private static function cells( array $row ): array {
		$statuses = LogScreen::statuses();
		$status   = (string) $row['status'];
		return array(
			(string) wp_date( 'c', (int) strtotime( $row['started_at_utc'] . ' UTC' ) ),
			(string) $row['hook'],
			(string) $row['owner'],
			$statuses[ $status ] ?? $status,
			(int) $row['duration_ms'],
			(int) $row['peak_mem_kb'],
			LogScreen::context_label( (string) $row['context'] ),
			(string) $row['error'],
			// A null count (a row from before v0.2) is an empty cell, not a zero.
			$row['http_requests'] ?? '',
			$row['http_failed'] ?? '',
			$row['emails'] ?? '',
			$row['emails_failed'] ?? '',
			$row['queries'] ?? '',
		);
	}

	/**
	 * A download, never cached or sniffed. Skipped when output has started (the test suite).
	 *
	 * @param string $what `log` or `events`, for the file name.
	 */
	private function send_headers( string $what ): void {
		if ( headers_sent() ) {
			return;
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="cron-' . $what . '-' . wp_date( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
	}

	/**
	 * No file when the log can't be read: the Log tab's words and a link back to it, where Repair is.
	 *
	 * @return never
	 */
	private function unavailable(): void {
		$missing = ! $this->rows->table_exists();
		$message = $missing
			? __( 'Run log unavailable: table missing.', 'performant-cron-manager' )
			: __( "Couldn't read the run log.", 'performant-cron-manager' );
		$back    = admin_url( 'tools.php?page=' . AdminScreens::SLUG . '&tab=log' );
		wp_die(
			esc_html( $message ),
			'',
			array(
				'response'  => $missing ? 409 : 500,
				'link_url'  => esc_url( $back ),
				'link_text' => esc_html__( 'Back to the Log tab', 'performant-cron-manager' ),
			)
		);
	}
}
