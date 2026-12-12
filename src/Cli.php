<?php
/**
 * WP-CLI commands `status` and `events` (SPEC §7, §9 #14). Reads only; never changes the cron array.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use WP_CLI;
use WP_CLI\Utils;

// WP-CLI makes every public, non-static method a subcommand, so the helpers below are static.
/**
 * Inspect WP-Cron from the command line: whether it is running, and what is scheduled.
 */
final class Cli {

	/**
	 * Columns `events` shows unless --fields says otherwise.
	 */
	private const DEFAULT_EVENT_FIELDS = array( 'hook', 'owner', 'status', 'next_run', 'schedule', 'args' );

	/**
	 * Create the commands.
	 *
	 * @param StatusReport $report Builds the status summary.
	 * @param EventListing $events Lists events.
	 */
	public function __construct( private StatusReport $report, private EventListing $events ) {}

	/**
	 * Show whether cron is running, and if not, why.
	 *
	 * Exits 0 when every local check passes, 1 otherwise (a warning or a failure). The spawn test is
	 * not run: it makes an HTTP request to the site, so use the Tools screen for that.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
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
	 *     # Is cron running? Exit code 0 means yes.
	 *     wp performant-cron status
	 *
	 *     # The same, for a script.
	 *     wp performant-cron status --format=json
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function status( array $args, array $assoc_args ): void {
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$report = $this->report->build( time() );
		if ( 'table' === $format ) {
			Utils\format_items( 'table', self::status_rows( $report ), array( 'field', 'value' ) );
		} else {
			WP_CLI::print_value( $report, array( 'format' => $format ) );
		}

		$code = self::exit_code( $report );
		if ( 0 !== $code ) {
			WP_CLI::halt( $code );
		}
	}

	/**
	 * List WP-Cron events with their owner and status, soonest first.
	 *
	 * Status is one of: scheduled, overdue (past its time, not yet run), paused (by you), orphaned
	 * (nothing on the site handles the hook). Paused wins over the others. Times are in the site's timezone.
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
	 * : Only hooks whose name contains this text (case-insensitive).
	 *
	 * [--fields=<fields>]
	 * : Comma-separated columns. Available: key, hook, owner, owner_type, status, next_run, timestamp, schedule, args.
	 * ---
	 * default: hook,owner,status,next_run,schedule,args
	 * ---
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
	 *     # Events that are past due and not running.
	 *     wp performant-cron events --status=overdue
	 *
	 *     # Everything one plugin schedules, with the hook's arguments.
	 *     wp performant-cron events --search=woocommerce --fields=hook,status,next_run,args
	 *
	 *     # Orphans, as a list of keys to script against.
	 *     wp performant-cron events --status=orphaned --fields=key --format=csv
	 *
	 * @param array<int, string>   $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function events( array $args, array $assoc_args ): void {
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$now    = time();
		$rows   = self::event_rows(
			array_map(
				fn( array $event ): array => $this->events->present( $event, $now ),
				$this->events->matching( (string) ( $assoc_args['status'] ?? '' ), (string) ( $assoc_args['owner'] ?? '' ), (string) ( $assoc_args['search'] ?? '' ), $now )
			)
		);
		// A table with no rows would still print its header; say why nothing is there instead.
		if ( array() === $rows && 'table' === $format ) {
			WP_CLI::warning( 'No events match.' );
			return;
		}

		$fields = isset( $assoc_args['fields'] ) ? explode( ',', (string) $assoc_args['fields'] ) : self::DEFAULT_EVENT_FIELDS;
		Utils\format_items( $format, $rows, $fields );
	}

	/**
	 * One row per event, flat so that every format (including CSV) can print it.
	 *
	 * @param array<int, array<string, mixed>> $presented Events as EventListing::present() returns them.
	 * @return array<int, array<string, mixed>>
	 */
	public static function event_rows( array $presented ): array {
		return array_map(
			static fn( array $event ): array => array(
				'key'        => $event['key'],
				'hook'       => $event['hook'],
				'owner'      => $event['owner']['label'],
				'owner_type' => $event['owner']['type'],
				'status'     => $event['status'],
				'next_run'   => $event['next_run_local'],
				'timestamp'  => $event['next_run'],
				'schedule'   => $event['schedule'] ? $event['schedule'] : 'single',
				'args'       => (string) wp_json_encode( $event['args'] ),
			),
			$presented
		);
	}

	/**
	 * The status report as field/value rows for the table format. Empty values show as "-".
	 *
	 * @param array<string, mixed> $report From StatusReport::build().
	 * @return array<int, array{field: string, value: string}>
	 */
	public static function status_rows( array $report ): array {
		$problems = array_map(
			static fn( array $p ): string => sprintf( '%s (%s): %s Fix: %s', $p['id'], $p['status'], $p['cause'], $p['fix'] ),
			$report['problems']
		);
		$values   = array(
			'status'              => $report['status'],
			'last_tick'           => self::or_dash( $report['last_tick_local'] ),
			'stopped_after_hours' => $report['stopped_after_hours'],
			'disable_wp_cron'     => $report['disable_wp_cron'] ? 'yes' : 'no',
			'alternate_wp_cron'   => $report['alternate_wp_cron'] ? 'yes' : 'no',
			'events'              => $report['events'],
			'overdue'             => $report['overdue'],
			'paused'              => $report['paused'],
			'orphaned'            => $report['orphaned'],
			'next_run'            => self::or_dash( $report['next_run_local'] ),
			'problems'            => self::or_dash( implode( '; ', $problems ) ),
		);

		$rows = array();
		foreach ( $values as $field => $value ) {
			$rows[] = array(
				'field' => (string) $field,
				'value' => (string) $value,
			);
		}
		return $rows;
	}

	/**
	 * Exit code for a status report: 0 only when everything passes.
	 *
	 * @param array<string, mixed> $report From StatusReport::build().
	 */
	public static function exit_code( array $report ): int {
		return 'pass' === $report['status'] ? 0 : 1;
	}

	/**
	 * A dash for an empty table cell.
	 *
	 * @param string $value Value.
	 */
	private static function or_dash( string $value ): string {
		return '' === $value ? '-' : $value;
	}
}
