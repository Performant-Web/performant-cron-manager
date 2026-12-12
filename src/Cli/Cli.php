<?php
/**
 * WP-CLI commands `wp performant-cron status` and `events` (SPEC §9 #14, §8 F1, F2). Read-only.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Cli;

use Performant\CronManager\CronReader;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Diagnosis\Diagnosis;
use Performant\CronManager\EventStatus;
use Performant\CronManager\OwnerResolver;
use WP_CLI;
use WP_CLI\Utils;

/**
 * Only the two subcommands are public: WP-CLI turns every public method into a subcommand.
 * WP-CLI checks the values declared under "options:" in the docblocks, so there is no second check here.
 */
final class Cli {

	private const DEFAULT_FIELDS = array( 'hook', 'owner', 'status', 'recurrence', 'next_run_gmt', 'next_run_relative' );
	private const FIELDS         = array( 'hook', 'owner', 'owner_type', 'status', 'schedule', 'recurrence', 'next_run_gmt', 'next_run_relative', 'args' );

	/**
	 * Show whether cron is running, the event counts, and what to fix.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXIT CODES
	 *
	 * 0 when cron is running, 1 when something needs a look (no run recorded yet, or a warning), 2 when cron is
	 * broken or a check could not run.
	 *
	 * ## EXAMPLES
	 *
	 *     # Print the status; the exit code tells a script whether cron is healthy
	 *     $ wp performant-cron status
	 *
	 *     # The same, as JSON for a monitoring script
	 *     $ wp performant-cron status --format=json
	 *
	 * @param array<int, string>    $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function status( array $args, array $assoc_args ): void {
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$report = $this->status_report()->build( time() );
		if ( 'json' === $format ) {
			WP_CLI::print_value( $report, array( 'format' => 'json' ) );
		} else {
			$this->print_status_table( $report );
		}

		$code = StatusReport::exit_code( $report['status'] );
		if ( 0 !== $code ) {
			WP_CLI::halt( $code );
		}
	}

	/**
	 * List WP-Cron events with their owner and status, soonest first.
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
	 * : Limit the output to these fields. Available: hook, owner, owner_type, status, schedule, recurrence,
	 *   next_run_gmt, next_run_relative, args.
	 * ---
	 * default: hook,owner,status,recurrence,next_run_gmt,next_run_relative
	 * ---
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
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # List every event
	 *     $ wp performant-cron events
	 *
	 *     # Only the overdue ones, with their arguments
	 *     $ wp performant-cron events --status=overdue --fields=hook,next_run_gmt,args
	 *
	 *     # How many events a plugin owns
	 *     $ wp performant-cron events --owner=plugin --format=count
	 *
	 * @param array<int, string>    $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function events( array $args, array $assoc_args ): void {
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$fields = isset( $assoc_args['fields'] ) ? array_map( 'trim', explode( ',', (string) $assoc_args['fields'] ) ) : self::DEFAULT_FIELDS;
		foreach ( $fields as $field ) {
			$this->require_one_of( 'fields', $field, self::FIELDS );
		}

		$filters = array(
			'status' => (string) ( $assoc_args['status'] ?? '' ),
			'owner'  => (string) ( $assoc_args['owner'] ?? '' ),
			'search' => (string) ( $assoc_args['search'] ?? '' ),
		);

		$rows = ( new EventRows( new CronReader(), new OwnerResolver() ) )->rows( $filters, time() );
		Utils\format_items( $format, $rows, $fields );
	}

	/**
	 * The report, wired to this site's checks and run log.
	 */
	private function status_report(): StatusReport {
		global $wpdb;
		return new StatusReport( new CronReader(), new OwnerResolver(), new RunLog( $wpdb ), Diagnosis::for_site() );
	}

	/**
	 * Facts first, then each check, then the cause and fix of every check that isn't a pass.
	 *
	 * @param array{status: string, last_tick_gmt: ?string, last_tick_relative: string, events: array<string, int>, failed_runs_24h: ?int, checks: array<int, array<string, mixed>>} $report Report.
	 */
	private function print_status_table( array $report ): void {
		$last_tick = $report['last_tick_gmt'] ? sprintf( '%s GMT (%s)', $report['last_tick_gmt'], $report['last_tick_relative'] ) : $report['last_tick_relative'];
		$facts     = array(
			array(
				'Field' => 'Status',
				'Value' => $report['status'],
			),
			array(
				'Field' => 'Last cron run',
				'Value' => $last_tick,
			),
			array(
				'Field' => 'Events',
				'Value' => (string) $report['events']['total'],
			),
			array(
				'Field' => 'Overdue',
				'Value' => (string) $report['events']['overdue'],
			),
			array(
				'Field' => 'Paused',
				'Value' => (string) $report['events']['paused'],
			),
			array(
				'Field' => 'Orphaned',
				'Value' => (string) $report['events']['orphaned'],
			),
			array(
				'Field' => 'Failed runs (24 h)',
				'Value' => null === $report['failed_runs_24h'] ? 'unknown (no run log)' : (string) $report['failed_runs_24h'],
			),
		);
		Utils\format_items( 'table', $facts, array( 'Field', 'Value' ) );

		$checks = array_map(
			static fn( array $check ) => array(
				'Status' => (string) $check['status'],
				'Check'  => (string) $check['label'],
			),
			$report['checks']
		);
		Utils\format_items( 'table', $checks, array( 'Status', 'Check' ) );

		foreach ( $report['checks'] as $check ) {
			if ( 'pass' === $check['status'] ) {
				continue;
			}
			WP_CLI::log( sprintf( '%s: %s', $check['label'], $check['cause'] ) );
			if ( '' !== $check['fix'] ) {
				WP_CLI::log( sprintf( 'Fix: %s', $check['fix'] ) );
			}
		}
	}

	/**
	 * Stop with a clear message unless the value is one of the allowed ones.
	 *
	 * @param string   $name    Option name, for the message.
	 * @param string   $value   Value given.
	 * @param string[] $allowed Allowed values.
	 */
	private function require_one_of( string $name, string $value, array $allowed ): void {
		if ( ! in_array( $value, $allowed, true ) ) {
			WP_CLI::error( sprintf( "Invalid --%s '%s'. Use one of: %s.", $name, $value, implode( ', ', $allowed ) ) );
		}
	}
}
