<?php
/**
 * WP-CLI commands (SPEC §9 #14): `wp performant-cron status`, `diagnose`, `events` and `log`.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Cli;

use WP_CLI;
use WP_CLI\Formatter;

// WP-CLI turns every public, non-static method into a subcommand and reads its options from the docblock.

/**
 * Inspect WP-Cron: is it running, what is scheduled, by whom, and what has run.
 */
final class Cli {

	// The errors that stop PHP: the shutdown handler turns them into exit code 2 (#228).
	private const FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

	// Freed when PHP has run out of memory, so the shutdown handler has room to say so.
	private const RESERVE_BYTES = 64 * 1024;

	/**
	 * Whether a command is still checking: a fatal error now means "could not check".
	 *
	 * @var bool
	 */
	private bool $checking = false;

	/**
	 * Memory held back for the shutdown handler: only ever freed, never read.
	 *
	 * @var string
	 */
	private string $reserve = ''; // @phpstan-ignore property.onlyWritten

	/**
	 * Create the command.
	 *
	 * @param StatusReport  $status    Status report.
	 * @param EventRows     $events    Event rows.
	 * @param LogRows       $log       Run-log rows.
	 * @param DiagnosisRows $diagnosis Full-diagnosis records.
	 */
	public function __construct( private StatusReport $status, private EventRows $events, private LogRows $log, private DiagnosisRows $diagnosis ) {}

	/**
	 * Register `wp performant-cron`. Only runs under WP-CLI.
	 *
	 * @param StatusReport  $status    Status report.
	 * @param EventRows     $events    Event rows.
	 * @param LogRows       $log       Run-log rows.
	 * @param DiagnosisRows $diagnosis Full-diagnosis records.
	 */
	public static function register( StatusReport $status, EventRows $events, LogRows $log, DiagnosisRows $diagnosis ): void {
		$command = new self( $status, $events, $log, $diagnosis );
		WP_CLI::add_command( 'performant-cron', $command );
		// Running one of ours: start now, on plugins_loaded. What still loads before the command
		// runs (init, and WooCommerce building its WP-CLI commands from every REST route) can
		// take more than a 128 MB CLI limit on its own (#228).
		$args = WP_CLI::get_runner()->arguments;
		if ( 'performant-cron' === ( $args[0] ?? '' ) && in_array( $args[1] ?? '', array( 'status', 'diagnose', 'events', 'log' ), true ) ) {
			$command->start();
		}
	}

	/**
	 * Shows whether cron is running: last run, wp-config constants, event counts and anything wrong.
	 *
	 * Reads only; makes no HTTP request (the loopback spawn test is in the full diagnosis:
	 * `wp performant-cron diagnose`, or the Diagnosis tab on Tools → Cron Manager). Each problem is printed as a warning with its cause and fix.
	 *
	 * Exit codes, so it can drive a monitor (`wp performant-cron status --quiet; [ $? -eq 1 ] && notify`):
	 * 0 checked, and cron is running (warnings too); 1 checked, and the status is `fail` (cron has
	 * stopped, or will not run); 2 could not check (a PHP fatal error, such as running out of memory).
	 *
	 * ## OPTIONS
	 *
	 * [--field=<field>]
	 * : Print the value of a single field.
	 *
	 * [--fields=<fields>]
	 * : Limit the output to specific fields.
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## FIELDS
	 *
	 * * status: pass, warn, fail or error (a check could not run).
	 * * last_tick: when cron last ran, in the site timezone, or `never`.
	 * * last_tick_relative: the same, as "3 minutes ago".
	 * * last_tick_age: seconds since cron last ran (empty if never).
	 * * disable_wp_cron: whether DISABLE_WP_CRON is set.
	 * * alternate_wp_cron: whether ALTERNATE_WP_CRON is set.
	 * * events: scheduled events in all.
	 * * overdue: events more than 10 minutes past due (filter: perfcron_overdue_grace).
	 * * paused: events paused in Cron Manager.
	 * * orphaned: events no code handles.
	 * * next_event: the next event to run, and when.
	 * * run_log: `ok`, or `missing` when the run log table is gone.
	 * * problems: ids of the checks that did not pass.
	 *
	 * ## EXAMPLES
	 *
	 *     # Is cron running?
	 *     $ wp performant-cron status
	 *
	 *     # Seconds since the last cron run, for a monitoring script.
	 *     $ wp performant-cron status --field=last_tick_age
	 *
	 *     # Everything, for a support ticket.
	 *     $ wp performant-cron status --format=json
	 *
	 * @param string[]              $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function status( array $args, array $assoc_args ): void {
		$this->start();
		$report = $this->status->build();
		$fields = $report['fields'];
		$format = $assoc_args['format'] ?? 'table';
		if ( in_array( $format, array( 'table', 'csv' ), true ) ) {
			$fields = array_map( array( $this, 'for_text' ), $fields );
		}

		( new Formatter( $assoc_args, array_keys( $fields ) ) )->display_item( $fields );

		foreach ( $report['problems'] as $problem ) {
			/* translators: 1: check label, 2: what is wrong, 3: how to fix it. */
			WP_CLI::warning( sprintf( __( '%1$s: %2$s Fix: %3$s', 'performant-cron-manager' ), $problem['label'], $problem['cause'], $problem['fix'] ) );
		}
		$this->checking = false;
		if ( 'fail' === $report['fields']['status'] ) {
			WP_CLI::error( __( 'Cron is not running. The warnings above say why.', 'performant-cron-manager' ) );
		}
	}

	/**
	 * Runs the full diagnosis, the loopback spawn test included: one row per check, with its cause and fix.
	 *
	 * The same checks, in the same order, as the Diagnosis tab on Tools → Cron Manager. Makes one HTTP
	 * request: the spawn test POSTs to this site's own wp-cron.php, as WordPress does to start cron (it
	 * starts a normal cron run; nothing is sent off the site). Takes up to 10 seconds. For the instant
	 * check with no HTTP request, use `wp performant-cron status`.
	 *
	 * Each check that did not pass is printed to STDERR as a warning with its cause and fix. Exit codes,
	 * as `status`: 0 checked (`pass`, `warn` or `error`); 1 checked, and the worst result is `fail`;
	 * 2 could not check (a PHP fatal error, such as running out of memory).
	 *
	 * ## OPTIONS
	 *
	 * [--field=<field>]
	 * : Print the value of a single field for each check.
	 *
	 * [--fields=<fields>]
	 * : Limit the output to specific fields.
	 *
	 * [--format=<format>]
	 * : Render output in a particular format. Table and CSV show `details` as JSON.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## AVAILABLE FIELDS
	 *
	 * These fields are shown by default:
	 *
	 * * id
	 * * label
	 * * status: pass, warn, fail or error (the check could not run).
	 * * cause
	 * * fix
	 *
	 * These fields are optionally available:
	 *
	 * * details: the facts behind the result (status codes, times).
	 *
	 * ## EXAMPLES
	 *
	 *     # Why isn't cron running?
	 *     $ wp performant-cron diagnose
	 *
	 *     # Everything, for a support ticket.
	 *     $ wp performant-cron diagnose --format=json
	 *
	 *     # Only the loopback spawn test's result.
	 *     $ wp performant-cron diagnose --fields=id,status,details --format=yaml
	 *
	 * @param string[]              $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function diagnose( array $args, array $assoc_args ): void {
		$this->start();
		$format         = (string) ( $assoc_args['format'] ?? 'table' );
		$report         = $this->diagnosis->build( $format );
		$this->checking = false;
		( new Formatter( $assoc_args, DiagnosisRows::DEFAULT_FIELDS ) )->display_items( $report['rows'] );

		foreach ( $report['problems'] as $problem ) {
			WP_CLI::warning( $problem );
		}
		if ( $report['fails'] ) {
			WP_CLI::error( __( 'Cron is not running. The warnings above say why.', 'performant-cron-manager' ) );
		}
		// STDOUT: only for people, so JSON, YAML, CSV and count stay parseable.
		if ( array() === $report['problems'] && 'table' === $format ) {
			WP_CLI::success( __( 'No problems found.', 'performant-cron-manager' ) );
		}
	}

	/**
	 * Lists scheduled WP-Cron events with who owns them and their status, soonest first.
	 *
	 * The owner is found from the code that handles each hook (plugin, theme, must-use plugin or
	 * core). Times are in the site timezone. Exits 0, or 2 when it could not read the events (a PHP
	 * fatal error, such as running out of memory).
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Only events with this status.
	 * ---
	 * options:
	 *   - scheduled
	 *   - overdue
	 *   - paused
	 *   - orphaned
	 * ---
	 *
	 * [--owner=<owner>]
	 * : Only events owned by this kind of code.
	 * ---
	 * options:
	 *   - plugin
	 *   - theme
	 *   - mu-plugin
	 *   - core
	 *   - unknown
	 *   - orphaned
	 * ---
	 *
	 * [--search=<text>]
	 * : Only hooks whose name contains this text (case-insensitive).
	 *
	 * [--field=<field>]
	 * : Print the value of a single field for each event.
	 *
	 * [--fields=<fields>]
	 * : Limit the output to specific fields.
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## AVAILABLE FIELDS
	 *
	 * These fields are shown by default:
	 *
	 * * hook
	 * * owner
	 * * status
	 * * next_run
	 * * next_run_relative
	 * * recurrence
	 * * args
	 *
	 * These fields are optionally available:
	 *
	 * * owner_type
	 * * owner_slug
	 * * timestamp
	 * * schedule
	 * * interval
	 * * key
	 *
	 * ## EXAMPLES
	 *
	 *     # Events that should have run already.
	 *     $ wp performant-cron events --status=overdue
	 *
	 *     # Events nothing handles any more (left by removed plugins).
	 *     $ wp performant-cron events --status=orphaned --fields=hook,next_run,args
	 *
	 *     # How many WooCommerce events are scheduled?
	 *     $ wp performant-cron events --search=woocommerce --format=count
	 *
	 * @param string[]              $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function events( array $args, array $assoc_args ): void {
		$this->start();
		$filters = array( $assoc_args['status'] ?? '', $assoc_args['owner'] ?? '', $assoc_args['search'] ?? '' );
		if ( 'count' === ( $assoc_args['format'] ?? '' ) ) {
			WP_CLI::line( (string) $this->events->count( ...$filters ) );
		} else {
			// A generator: WP-CLI keeps only the fields it prints, never every row twice (#228).
			( new Formatter( $assoc_args, EventRows::DEFAULT_FIELDS ) )->display_items( $this->events->rows( ...$filters ) );
		}
		$this->checking = false;
	}

	/**
	 * Lists the run log, newest first: what ran, when, how long it took, and any error.
	 *
	 * The same rows and filters as the Log tab on Tools → Cron Manager. Times are in the site
	 * timezone. Exits 0 (an empty log too), or 1 when the run log can't be read (its table is
	 * missing), with the fix.
	 *
	 * ## OPTIONS
	 *
	 * [--hook=<hook>]
	 * : Only runs of this hook (the exact name).
	 *
	 * [--status=<status>]
	 * : Only rows with this status.
	 * ---
	 * options:
	 *   - ok
	 *   - failed
	 *   - no_handler
	 *   - skipped
	 *   - deleted
	 *   - edited
	 *   - paused
	 *   - resumed
	 * ---
	 *
	 * [--limit=<number>]
	 * : Most rows to print, newest first; 0 for every matching row. `--format=count` always counts every row.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--field=<field>]
	 * : Print the value of a single field for each row.
	 *
	 * [--fields=<fields>]
	 * : Limit the output to specific fields.
	 *
	 * [--format=<format>]
	 * : Render output in a particular format. Table and CSV show an error's first line only.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## AVAILABLE FIELDS
	 *
	 * These fields are shown by default:
	 *
	 * * started_at
	 * * hook
	 * * owner
	 * * status
	 * * duration_ms
	 * * peak_mem_kb
	 * * context
	 * * error
	 *
	 * These fields are optionally available:
	 *
	 * * id
	 * * run_id
	 * * started_at_utc
	 *
	 * ## EXAMPLES
	 *
	 *     # The last 50 runs.
	 *     $ wp performant-cron log
	 *
	 *     # Every failed run, with the whole error.
	 *     $ wp performant-cron log --status=failed --limit=0 --format=json
	 *
	 *     # How many times has one hook run?
	 *     $ wp performant-cron log --hook=wp_version_check --format=count
	 *
	 * @param string[]              $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function log( array $args, array $assoc_args ): void {
		$this->start();
		$limit = (string) ( $assoc_args['limit'] ?? LogRows::DEFAULT_LIMIT );
		if ( ! ctype_digit( $limit ) ) {
			$this->checking = false;
			WP_CLI::error( __( '--limit must be a whole number, 0 or more.', 'performant-cron-manager' ) );
		}
		$hook           = (string) ( $assoc_args['hook'] ?? '' );
		$status         = (string) ( $assoc_args['status'] ?? '' );
		$format         = (string) ( $assoc_args['format'] ?? 'table' );
		$rows           = 'count' === $format ? $this->log->count( $hook, $status ) : $this->log->read( $hook, $status, (int) $limit, $format );
		$this->checking = false;
		if ( null === $rows ) {
			WP_CLI::error( $this->log->failure() );
		}
		if ( is_int( $rows ) ) {
			WP_CLI::line( (string) $rows );
			return;
		}
		( new Formatter( $assoc_args, LogRows::DEFAULT_FIELDS ) )->display_items( $rows );
	}

	/**
	 * Before a command reads anything: raise the memory limit as wp-admin does, and make a fatal
	 * error exit 2, so a monitor can tell "could not check" from "cron has stopped" (exit 1, #228).
	 */
	private function start(): void {
		if ( $this->checking ) {
			return; // Started on plugins_loaded already.
		}
		wp_raise_memory_limit( 'admin' );
		$this->reserve  = str_repeat( ' ', self::RESERVE_BYTES );
		$this->checking = true;
		// WordPress's fatal error handler (which WP-CLI turns on) runs first and exits 1 through
		// wp_die(): its message filter is our way in. The shutdown function covers sites without it.
		add_filter(
			'wp_php_error_message',
			function ( $message, $error ) {
				$this->crashed( is_array( $error ) ? $error : null );
				return $message;
			},
			1,
			2
		);
		register_shutdown_function( fn() => $this->crashed( error_get_last() ) );
	}

	/**
	 * After a fatal error during a command: say we could not check, on STDERR, and exit 2.
	 *
	 * @param array<string, mixed>|null $error The error, from error_get_last().
	 */
	private function crashed( ?array $error ): void {
		if ( ! $this->checking || null === $error || 0 === ( (int) ( $error['type'] ?? 0 ) & self::FATAL ) ) {
			return;
		}
		$this->checking = false;
		$this->reserve  = '';
		$message        = is_string( $error['message'] ?? null ) ? $error['message'] : '';
		/* translators: %s: PHP's error message, such as "Allowed memory size of 134217728 bytes exhausted". */
		fwrite( STDERR, 'Error: ' . sprintf( __( 'Could not check cron: %s', 'performant-cron-manager' ), $message ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.Security.EscapeOutput.OutputNotEscaped -- WP_CLI::error() can't be used after a fatal error; plain text to a terminal.
		exit( 2 );
	}

	/**
	 * A value as text for table and CSV output, where false and null would print as nothing.
	 *
	 * @param mixed $value Field value.
	 * @return mixed
	 */
	private function for_text( mixed $value ): mixed {
		if ( is_bool( $value ) ) {
			return $value ? 'yes' : 'no';
		}
		if ( is_array( $value ) ) {
			return implode( ', ', $value );
		}
		return $value ?? '';
	}
}
