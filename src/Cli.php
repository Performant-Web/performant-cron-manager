<?php
/**
 * WP-CLI commands (SPEC §9 component 14): `wp performant-cron status` and `events`.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Diagnosis\Diagnosis;
use WP_CLI;
use WP_CLI\Formatter;

/**
 * See and check WP-Cron from the command line. Read-only: nothing here writes the cron array or runs a hook.
 *
 * Every public, non-static method is a subcommand (WP-CLI's rule), so helpers stay private.
 */
final class Cli {

	private const STATUS_FIELDS = array( 'status', 'summary', 'fix', 'last_tick', 'last_tick_ago', 'disable_wp_cron', 'alternate_wp_cron', 'events', 'overdue', 'paused', 'orphaned', 'oldest_overdue', 'next_event', 'run_log', 'runs_24h', 'failures_24h' );
	private const EVENT_FIELDS  = array( 'hook', 'owner', 'recurrence', 'next_run', 'next_run_relative', 'status', 'args' );

	/**
	 * Create the commands.
	 *
	 * @param CronReader    $reader Cron array reader.
	 * @param OwnerResolver $owners Owner resolver.
	 * @param RunLog        $log    Run log.
	 */
	public function __construct( private CronReader $reader, private OwnerResolver $owners, private RunLog $log ) {}

	/**
	 * Register `wp performant-cron`. Static, so WP-CLI doesn't list it as a subcommand.
	 *
	 * @param Cli $cli The commands.
	 */
	public static function register( Cli $cli ): void {
		WP_CLI::add_command( 'performant-cron', $cli );
	}

	/**
	 * Shows whether WP-Cron is running, and what is waiting.
	 *
	 * Reads the last cron run, the WP-Cron constants, event counts and the run log of the last 24 hours. Makes no HTTP request: the spawn (loopback) test is part of diagnose.
	 *
	 * Exits 1 when cron has stopped or is switched off with nothing running it (status `fail`), so a monitor or script can use it; 0 otherwise.
	 *
	 * ## OPTIONS
	 *
	 * [--field=<field>]
	 * : Show only one field, such as `status` or `last_tick`.
	 *
	 * [--fields=<fields>]
	 * : Limit the output to these fields (comma-separated).
	 *
	 * [--format=<format>]
	 * : Output format.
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
	 * * status: pass, warn, fail or error (worst of the checks)
	 * * summary: the last run, or what is wrong
	 * * fix: what to do about it ('' when status is pass)
	 * * last_tick: Unix time of the last cron run (0: none recorded)
	 * * last_tick_ago: the same, as "3 mins ago"
	 * * disable_wp_cron, alternate_wp_cron: the constants
	 * * events, overdue, paused, orphaned: WP-Cron event counts
	 * * oldest_overdue: the event that has waited longest past its time
	 * * next_event: the next event due
	 * * run_log: ok, or missing when the log table is gone
	 * * runs_24h, failures_24h: run log rows of the last 24 hours
	 *
	 * ## EXAMPLES
	 *
	 *     # Is cron running?
	 *     $ wp performant-cron status
	 *
	 *     # Alert from a server cron job when it isn't.
	 *     $ wp performant-cron status --field=summary || mail -s "Cron stopped" ops@example.com
	 *
	 * @param array<int, string>    $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function status( array $args, array $assoc_args ): void {
		$now       = time();
		$diagnosis = Diagnosis::for_site( false )->run();
		$item      = array_merge(
			$this->verdict( $diagnosis ),
			$this->tick( $now ),
			array(
				'disable_wp_cron'   => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'alternate_wp_cron' => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
			),
			$this->event_counts( $now ),
			$this->log_counts( $now )
		);

		if ( null === $item['failures_24h'] ) {
			WP_CLI::warning( __( 'Run log unavailable: table missing. Deactivate and activate the plugin to create it again.', 'performant-cron-manager' ) );
		}
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		( new Formatter( $assoc_args, self::STATUS_FIELDS ) )->display_item( $this->for_format( $item, $format ) );

		if ( 'fail' === $diagnosis['status'] ) {
			WP_CLI::halt( 1 );
		}
	}

	/**
	 * Lists WP-Cron events with owner and status, soonest first.
	 *
	 * Status is one of scheduled, overdue (its time has passed), paused, or orphaned (nothing handles the hook any more, often a deactivated plugin).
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
	 * : Only events whose hook is handled by this kind of owner.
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
	 * : Only hooks containing this text (any case).
	 *
	 * [--field=<field>]
	 * : Print one field of each event.
	 *
	 * [--fields=<fields>]
	 * : Limit the output to these fields (comma-separated).
	 *
	 * [--format=<format>]
	 * : Output format.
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
	 * Shown by default: hook, owner, recurrence, next_run, next_run_relative, status, args.
	 *
	 * Also available: key, owner_type, owner_slug, schedule, interval, timestamp.
	 *
	 * ## EXAMPLES
	 *
	 *     # What is late?
	 *     $ wp performant-cron events --status=overdue
	 *
	 *     # Events left behind by removed plugins, as JSON.
	 *     $ wp performant-cron events --status=orphaned --format=json
	 *
	 *     # How many WooCommerce events are there?
	 *     $ wp performant-cron events --search=woocommerce --format=count
	 *
	 * @param array<int, string>    $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function events( array $args, array $assoc_args ): void {
		$this->check_choice( $assoc_args, 'status', CronReader::STATUSES );
		$this->check_choice( $assoc_args, 'owner', OwnerResolver::TYPES );

		$now  = time();
		$rows = array();
		foreach ( $this->reader->find( $this->owners, $assoc_args, $now ) as $event ) {
			$rows[] = $this->event_row( $event, $now );
		}
		( new Formatter( $assoc_args, self::EVENT_FIELDS ) )->display_items( $rows );
	}

	/**
	 * Stop with an error when an option has a value outside its choices (WP-CLI checks this too,
	 * but only when it reads the docblock; a bad value must never list everything).
	 *
	 * @param array<string, string> $assoc_args Options.
	 * @param string                $name       Option name.
	 * @param string[]              $choices    Allowed values.
	 */
	private function check_choice( array $assoc_args, string $name, array $choices ): void {
		if ( isset( $assoc_args[ $name ] ) && ! in_array( $assoc_args[ $name ], $choices, true ) ) {
			/* translators: 1: option name, 2: allowed values. */
			WP_CLI::error( sprintf( __( 'Invalid --%1$s. Use one of: %2$s.', 'performant-cron-manager' ), $name, implode( ', ', $choices ) ) );
		}
	}

	/**
	 * Overall status, and the cause and fix of the worst check.
	 *
	 * @param array{status: string, checks: array<int, array<string, mixed>>} $diagnosis Diagnosis result.
	 * @return array{status: string, summary: string, fix: string}
	 */
	private function verdict( array $diagnosis ): array {
		$summary = '';
		$fix     = '';
		foreach ( $diagnosis['checks'] as $check ) {
			if ( 'pass' === $diagnosis['status'] && 'last_tick' === $check['id'] ) {
				$summary = (string) $check['label'];
			}
			if ( 'pass' !== $diagnosis['status'] && $check['status'] === $diagnosis['status'] && '' === $summary ) {
				$summary = (string) $check['cause'];
				$fix     = (string) $check['fix'];
			}
		}
		return array(
			'status'  => $diagnosis['status'],
			'summary' => $summary,
			'fix'     => $fix,
		);
	}

	/**
	 * The last recorded cron run.
	 *
	 * @param int $now Current Unix time.
	 * @return array{last_tick: int, last_tick_ago: string}
	 */
	private function tick( int $now ): array {
		$last_tick = (int) get_option( TickRecorder::LAST_TICK_OPTION, 0 );
		/* translators: %s: time span such as "5 minutes". */
		$ago = sprintf( __( '%s ago', 'performant-cron-manager' ), human_time_diff( $last_tick, $now ) );
		return array(
			'last_tick'     => $last_tick,
			// A tick written during this second can be a moment ahead of $now: still "ago", never "in".
			'last_tick_ago' => $last_tick > 0 ? $ago : __( 'never', 'performant-cron-manager' ),
		);
	}

	/**
	 * Event counts, the longest-waiting overdue event and the next one due.
	 *
	 * @param int $now Current Unix time.
	 * @return array<string, int|string>
	 */
	private function event_counts( int $now ): array {
		$events = $this->reader->find( $this->owners, array(), $now );
		$counts = array_count_values( array_column( $events, 'status' ) );
		$oldest = '';
		$next   = '';
		foreach ( $events as $event ) {
			if ( '' === $oldest && 'overdue' === $event['status'] ) {
				/* translators: 1: hook name, 2: time span such as "2 hours". */
				$oldest = sprintf( __( '%1$s, %2$s late', 'performant-cron-manager' ), $event['hook'], human_time_diff( (int) $event['timestamp'], $now ) );
			}
			if ( '' === $next && $event['timestamp'] >= $now ) {
				$next = $event['hook'] . ' ' . $this->relative( (int) $event['timestamp'], $now );
			}
		}
		return array(
			'events'         => count( $events ),
			'overdue'        => $counts['overdue'] ?? 0,
			'paused'         => $counts['paused'] ?? 0,
			'orphaned'       => $counts['orphaned'] ?? 0,
			'oldest_overdue' => $oldest,
			'next_event'     => $next,
		);
	}

	/**
	 * Run log health and the last 24 hours' runs and failures (null when the table is missing).
	 *
	 * @param int $now Current Unix time.
	 * @return array{run_log: string, runs_24h: int|null, failures_24h: int|null}
	 */
	private function log_counts( int $now ): array {
		$since    = $now - DAY_IN_SECONDS;
		$runs     = $this->log->count_since( $since );
		$failures = null === $runs ? null : $this->log->count_since( $since, 'failed' );
		return array(
			'run_log'      => null === $runs ? 'missing' : 'ok',
			'runs_24h'     => $runs,
			'failures_24h' => $failures,
		);
	}

	/**
	 * One events row: everything find() knows, flattened for a table.
	 *
	 * @param array<string, mixed> $event Event with owner and status.
	 * @param int                  $now   Current Unix time.
	 * @return array<string, mixed>
	 */
	private function event_row( array $event, int $now ): array {
		$timestamp = (int) $event['timestamp'];
		$schedule  = false === $event['schedule'] ? '' : (string) $event['schedule'];
		return array(
			'key'               => $event['key'],
			'hook'              => $event['hook'],
			'owner'             => $event['owner']['label'],
			'owner_type'        => $event['owner']['type'],
			'owner_slug'        => $event['owner']['slug'],
			'recurrence'        => $this->recurrence( $schedule ),
			'schedule'          => $schedule,
			'interval'          => $event['interval'],
			'timestamp'         => $timestamp,
			'next_run'          => wp_date( 'Y-m-d H:i:s T', $timestamp ),
			'next_run_relative' => $this->relative( $timestamp, $now ),
			'status'            => $event['status'],
			'args'              => $event['args'],
		);
	}

	/**
	 * A schedule's display name; its slug when nothing registers it any more.
	 *
	 * @param string $schedule Schedule slug, '' for a single event.
	 */
	private function recurrence( string $schedule ): string {
		if ( '' === $schedule ) {
			return __( 'Non-repeating', 'performant-cron-manager' );
		}
		$schedules = wp_get_schedules();
		return isset( $schedules[ $schedule ]['display'] ) ? (string) $schedules[ $schedule ]['display'] : $schedule;
	}

	/**
	 * "in 5 mins" or "5 mins ago", as on the Events screen.
	 *
	 * @param int $timestamp Unix time.
	 * @param int $now       Current Unix time.
	 */
	private function relative( int $timestamp, int $now ): string {
		$distance = human_time_diff( $now, $timestamp );
		/* translators: %s: time span such as "5 minutes". */
		return $timestamp < $now ? sprintf( __( '%s ago', 'performant-cron-manager' ), $distance ) : sprintf( __( 'in %s', 'performant-cron-manager' ), $distance );
	}

	/**
	 * Table and CSV print true as "1" and false as nothing: show yes and no instead.
	 *
	 * @param array<string, mixed> $item   Item.
	 * @param string               $format Output format.
	 * @return array<string, mixed>
	 */
	private function for_format( array $item, string $format ): array {
		if ( ! in_array( $format, array( 'table', 'csv' ), true ) ) {
			return $item;
		}
		foreach ( $item as $field => $value ) {
			if ( is_bool( $value ) ) {
				$item[ $field ] = $value ? __( 'yes', 'performant-cron-manager' ) : __( 'no', 'performant-cron-manager' );
			}
		}
		return $item;
	}
}
