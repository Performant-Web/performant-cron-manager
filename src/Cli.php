<?php
/**
 * WP-CLI commands (SPEC §7, §9 component 14): `wp performant-cron status` and `events`.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Diagnosis\Diagnosis;
use WP_CLI;
use WP_CLI\Formatter;

/**
 * Builds plain arrays (report(), rows()) and hands them to WP-CLI's formatter, like WP-CLI's own
 * commands. Read-only: nothing here writes to the cron array or sends a request.
 */
final class Cli {

	public const COMMAND = 'performant-cron';

	private const EVENT_FIELDS = array( 'hook', 'owner', 'status', 'next_run', 'next_run_relative', 'recurrence' );

	/**
	 * Create the commands.
	 *
	 * @param CronReader    $reader Cron array reader.
	 * @param OwnerResolver $owners Owner resolver.
	 * @param RunLog        $log    Run log.
	 */
	public function __construct( private CronReader $reader, private OwnerResolver $owners, private RunLog $log ) {}

	/**
	 * Register the commands. Called only when WP-CLI is running.
	 */
	public function register(): void {
		WP_CLI::add_command( self::COMMAND . ' status', array( $this, 'status' ) );
		WP_CLI::add_command( self::COMMAND . ' events', array( $this, 'events' ) );
	}

	/**
	 * Shows whether cron is running: last run, WP-Cron constants, event counts and recent failures.
	 *
	 * Doesn't run the spawn test (it sends a request that runs cron). Exits 1 when cron has stopped
	 * (status `fail`), so it can drive a monitoring script; warnings exit 0.
	 *
	 * ## OPTIONS
	 *
	 * [--field=<field>]
	 * : Print one field's value only, such as `status` or `last_tick`.
	 *
	 * [--format=<format>]
	 * : Output format. `json` and `yaml` include each problem's cause and fix.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-cron status
	 *     wp performant-cron status --format=json
	 *     wp performant-cron status --field=last_tick_ago
	 *
	 * @param string[]              $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function status( array $args, array $assoc_args ): void {
		$report = $this->report( time() );
		$table  = 'table' === ( $assoc_args['format'] ?? 'table' ) && ! isset( $assoc_args['field'] );
		$item   = $table ? $this->for_table( $report ) : $report;

		( new Formatter( $assoc_args, array_keys( $item ) ) )->display_item( $item );

		if ( $table ) {
			foreach ( $report['problems'] as $problem ) {
				WP_CLI::warning( trim( $problem['cause'] . ' ' . $problem['fix'] ) );
			}
		}
		if ( self::exit_code( $report ) ) {
			WP_CLI::halt( self::exit_code( $report ) );
		}
	}

	/**
	 * Lists WP-Cron events with their owner and status, soonest first.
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
	 * : Only events owned by this owner type (plugin, theme, mu-plugin, core, unknown, orphaned) or plugin/theme slug, such as `woocommerce`.
	 *
	 * [--search=<text>]
	 * : Only events whose hook contains this text (case-insensitive).
	 *
	 * [--field=<field>]
	 * : Print one field of each event.
	 *
	 * [--fields=<fields>]
	 * : Comma-separated fields. Default: hook, owner, status, next_run, next_run_relative, recurrence.
	 * Also available: owner_type, owner_slug, next_run_gmt, timestamp, schedule, interval, args, key.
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
	 * ## EXAMPLES
	 *
	 *     wp performant-cron events --status=overdue
	 *     wp performant-cron events --owner=woocommerce --format=count
	 *     wp performant-cron events --search=action_scheduler --fields=hook,args,next_run_gmt
	 *
	 * @param string[]              $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function events( array $args, array $assoc_args ): void {
		$filters = array_intersect_key( $assoc_args, array_flip( array( 'status', 'owner', 'search' ) ) );
		( new Formatter( $assoc_args, self::EVENT_FIELDS ) )->display_items( $this->rows( $filters, time() ) );
	}

	/**
	 * The status report. `problems` lists every check that didn't pass, with its cause and fix.
	 *
	 * @param int $now Current Unix time.
	 * @return array{status: string, last_tick: int, last_tick_local: string, last_tick_ago: string, stopped_after_hours: int, disable_wp_cron: bool, alternate_wp_cron: bool, events: int, overdue: int, paused: int, orphaned: int, failed_24h: int|null, run_log: string, problems: array<int, array{check: string, status: string, cause: string, fix: string}>}
	 */
	public function report( int $now ): array {
		$failed = $this->log->count_failed_since( $now - DAY_IN_SECONDS );
		$tick   = (int) get_option( TickRecorder::LAST_TICK_OPTION, 0 );
		$counts = array_fill_keys( CronReader::STATUSES, 0 );
		$events = 0;
		foreach ( $this->reader->events() as $event ) {
			++$events;
			++$counts[ CronReader::status( $event['paused'], $event['timestamp'], $this->owners->resolve( $event['hook'] )['type'], $now ) ];
		}
		$problems = $this->problems( $now, null === $failed );

		return array(
			'status'              => $this->worst( array_column( $problems, 'status' ) ),
			'last_tick'           => $tick,
			'last_tick_local'     => $tick > 0 ? (string) wp_date( 'Y-m-d H:i:s T', $tick ) : '',
			'last_tick_ago'       => $tick > 0 ? $this->relative( $tick, $now ) : __( 'never', 'performant-cron-manager' ),
			'stopped_after_hours' => (int) Plugin::settings()->get( 'stopped_after_hours' ),
			'disable_wp_cron'     => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'alternate_wp_cron'   => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
			'events'              => $events,
			'overdue'             => $counts['overdue'],
			'paused'              => $counts['paused'],
			'orphaned'            => $counts['orphaned'],
			'failed_24h'          => $failed,
			'run_log'             => null === $failed ? 'missing' : 'ok',
			'problems'            => $problems,
		);
	}

	/**
	 * Exit code for a report: 1 when cron has stopped or will (fail), else 0.
	 *
	 * @param array{status: string} $report Report.
	 */
	public static function exit_code( array $report ): int {
		return 'fail' === $report['status'] ? 1 : 0;
	}

	/**
	 * Events as flat rows, filtered by status, owner (type or slug) and hook text.
	 *
	 * @param array<string, string> $filters status, owner, search; all optional.
	 * @param int                   $now     Current Unix time.
	 * @return array<int, array<string, mixed>>
	 */
	public function rows( array $filters, int $now ): array {
		$status    = (string) ( $filters['status'] ?? '' );
		$owner     = strtolower( (string) ( $filters['owner'] ?? '' ) );
		$search    = strtolower( (string) ( $filters['search'] ?? '' ) );
		$schedules = wp_get_schedules();
		$rows      = array();

		foreach ( $this->reader->events() as $event ) {
			if ( '' !== $search && ! str_contains( strtolower( $event['hook'] ), $search ) ) {
				continue;
			}
			$event_owner  = $this->owners->resolve( $event['hook'] );
			$event_status = CronReader::status( $event['paused'], $event['timestamp'], $event_owner['type'], $now );
			if ( ( '' !== $status && $status !== $event_status ) || ( '' !== $owner && ! in_array( $owner, array( $event_owner['type'], strtolower( $event_owner['slug'] ) ), true ) ) ) {
				continue;
			}
			$rows[] = array(
				'hook'              => $event['hook'],
				'owner'             => $event_owner['label'],
				'owner_type'        => $event_owner['type'],
				'owner_slug'        => $event_owner['slug'],
				'status'            => $event_status,
				'next_run'          => (string) wp_date( 'Y-m-d H:i:s', $event['timestamp'] ),
				'next_run_gmt'      => gmdate( 'Y-m-d H:i:s', $event['timestamp'] ),
				'next_run_relative' => $this->relative( $event['timestamp'], $now ),
				'timestamp'         => $event['timestamp'],
				'recurrence'        => $this->recurrence( $event['schedule'], $event['interval'], $schedules ),
				'schedule'          => false === $event['schedule'] ? '' : $event['schedule'],
				'interval'          => $event['interval'],
				'args'              => $event['args'],
				'key'               => $event['key'],
			);
		}
		return $rows;
	}

	/**
	 * Every check that didn't pass (the diagnosis without its spawn test, then the run log table).
	 *
	 * @param int  $now           Current Unix time.
	 * @param bool $table_missing Whether the run log table is missing.
	 * @return array<int, array{check: string, status: string, cause: string, fix: string}>
	 */
	private function problems( int $now, bool $table_missing ): array {
		$problems = array();
		foreach ( Diagnosis::for_site( false, $now )->run()['checks'] as $check ) {
			if ( 'pass' !== $check['status'] ) {
				$problems[] = array(
					'check'  => (string) $check['id'],
					'status' => (string) $check['status'],
					'cause'  => (string) $check['cause'],
					'fix'    => (string) $check['fix'],
				);
			}
		}
		if ( $table_missing ) {
			$problems[] = array(
				'check'  => 'run_log',
				'status' => 'warn',
				'cause'  => __( 'Run log unavailable: table missing.', 'performant-cron-manager' ),
				'fix'    => __( 'Deactivate and activate Cron Manager to create it again. Cron itself is not affected.', 'performant-cron-manager' ),
			);
		}
		return $problems;
	}

	/**
	 * The worst status, in Diagnosis's order: pass, warn, error, fail.
	 *
	 * @param string[] $statuses Statuses.
	 */
	private function worst( array $statuses ): string {
		$order = array( 'pass', 'warn', 'error', 'fail' );
		$worst = 0;
		foreach ( $statuses as $status ) {
			$worst = max( $worst, (int) array_search( $status, $order, true ) );
		}
		return $order[ $worst ];
	}

	/**
	 * "in 5 mins" or "5 mins ago", the same phrases as the Events screen.
	 *
	 * @param int $timestamp Time.
	 * @param int $now       Current time.
	 */
	private function relative( int $timestamp, int $now ): string {
		$distance = human_time_diff( $now, $timestamp );
		/* translators: %s: time span such as "5 minutes". */
		return $timestamp < $now ? sprintf( __( '%s ago', 'performant-cron-manager' ), $distance ) : sprintf( __( 'in %s', 'performant-cron-manager' ), $distance );
	}

	/**
	 * Recurrence as the Events screen shows it.
	 *
	 * @param string|false             $schedule  Schedule name, false for single events.
	 * @param int|null                 $interval  Stored interval.
	 * @param array<int|string, mixed> $schedules wp_get_schedules().
	 */
	private function recurrence( string|false $schedule, ?int $interval, array $schedules ): string {
		if ( false === $schedule ) {
			return __( 'Once', 'performant-cron-manager' );
		}
		if ( isset( $schedules[ $schedule ]['display'] ) ) {
			return (string) $schedules[ $schedule ]['display'];
		}
		/* translators: %d: number of seconds. */
		return $interval ? sprintf( __( 'Every %d seconds', 'performant-cron-manager' ), $interval ) : $schedule;
	}

	/**
	 * The report as table cells: booleans and empty values spelled out, problems shown as warnings instead.
	 *
	 * @param array<string, mixed> $report Report.
	 * @return array<string, mixed>
	 */
	private function for_table( array $report ): array {
		unset( $report['problems'] );
		foreach ( $report as $key => $value ) {
			if ( is_bool( $value ) ) {
				$report[ $key ] = $value ? 'true' : 'false';
			} elseif ( null === $value || '' === $value ) {
				$report[ $key ] = '-';
			}
		}
		return $report;
	}
}
