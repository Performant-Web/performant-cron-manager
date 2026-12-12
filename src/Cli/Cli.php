<?php
/**
 * WP-CLI commands (SPEC §9 #14): `wp performant-cron status` and `wp performant-cron events`.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Cli;

use WP_CLI;
use WP_CLI\Formatter;

// WP-CLI turns every public, non-static method into a subcommand and reads its options from the docblock.

/**
 * Inspect WP-Cron: is it running, and what is scheduled, by whom.
 */
final class Cli {

	/**
	 * Create the command.
	 *
	 * @param StatusReport $status Status report.
	 * @param EventRows    $events Event rows.
	 */
	public function __construct( private StatusReport $status, private EventRows $events ) {}

	/**
	 * Register `wp performant-cron`. Only runs under WP-CLI.
	 *
	 * @param StatusReport $status Status report.
	 * @param EventRows    $events Event rows.
	 */
	public static function register( StatusReport $status, EventRows $events ): void {
		WP_CLI::add_command( 'performant-cron', new self( $status, $events ) );
	}

	/**
	 * Shows whether cron is running: last run, wp-config constants, event counts and anything wrong.
	 *
	 * Reads only; makes no HTTP request (the loopback spawn test is in the full diagnosis on the
	 * Tools → Cron Manager screen). Each problem is printed as a warning with its cause and fix.
	 *
	 * Exits 1 when the status is `fail` (cron has stopped, or will not run), so it can drive a
	 * monitor: `wp performant-cron status --quiet || notify`. Warnings exit 0.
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
		if ( 'fail' === $report['fields']['status'] ) {
			WP_CLI::error( __( 'Cron is not running. The warnings above say why.', 'performant-cron-manager' ) );
		}
	}

	/**
	 * Lists scheduled WP-Cron events with who owns them and their status, soonest first.
	 *
	 * The owner is found from the code that handles each hook (plugin, theme, must-use plugin or
	 * core). Times are in the site timezone.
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
		$rows = $this->events->rows( $assoc_args['status'] ?? '', $assoc_args['owner'] ?? '', $assoc_args['search'] ?? '' );
		( new Formatter( $assoc_args, EventRows::DEFAULT_FIELDS ) )->display_items( $rows );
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
