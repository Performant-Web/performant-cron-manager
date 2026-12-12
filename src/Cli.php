<?php
/**
 * WP-CLI commands `wp performant-cron status` and `events` (SPEC §9 component 14, §8 F10).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use InvalidArgumentException;
use Performant\CronManager\Diagnosis\LastTickCheck;
use WP_CLI;
use WP_CLI\Formatter;

/**
 * Debug cron from SSH: is it running, and what is scheduled. Both commands only read.
 * Decisions are in plain public methods (unit-tested); the command methods only parse and print.
 */
final class Cli {

	private const EVENT_FIELDS   = array( 'hook', 'owner', 'status', 'next_run_gmt', 'next_run_relative', 'schedule', 'args' );
	private const DEFAULT_LIMIT  = 100;
	private const STATUS_FIELDS  = array( 'state', 'last_run', 'wp_cron_disabled', 'alternate_wp_cron', 'events', 'overdue', 'oldest_overdue', 'paused', 'orphaned', 'next_event', 'next_run' );
	private const STATE_OF_CHECK = array(
		'pass' => 'ok',
		'warn' => 'unknown',
		'fail' => 'stopped',
	);

	/**
	 * Create the commands.
	 *
	 * @param CronReader    $reader Cron array reader.
	 * @param OwnerResolver $owners Owner resolver.
	 */
	public function __construct( private CronReader $reader, private OwnerResolver $owners ) {}

	/**
	 * Register `wp performant-cron`. Does nothing outside WP-CLI.
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'performant-cron', new self( new CronReader(), new OwnerResolver() ) );
		}
	}

	/**
	 * Shows whether WP-Cron is running and how many events are waiting.
	 *
	 * Reads only the stored last-run time and the cron array: no HTTP request, so it is
	 * fast and safe on a live site. Use `diagnose` for the loopback test.
	 *
	 * Exits 1 when cron counts as stopped (no run for longer than the "stopped after" setting,
	 * default 2 hours), so it can drive a monitor. "unknown" (no run recorded yet) exits 0.
	 *
	 * ## OPTIONS
	 *
	 * [--field=<field>]
	 * : Print one value only.
	 *
	 * [--fields=<fields>]
	 * : Limit to these fields, comma-separated.
	 *
	 * [--format=<format>]
	 * : Render as table (default), json or yaml.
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
	 *     wp performant-cron status --field=state
	 *     wp performant-cron status --format=json
	 *
	 * @param array<int, string>    $args       Positional args (none).
	 * @param array<string, string> $assoc_args Flags.
	 */
	public function status( $args, $assoc_args ): void {
		unset( $args );
		$report = $this->status_report();
		( new Formatter( $assoc_args, self::STATUS_FIELDS ) )->display_item( $report );
		if ( $this->status_is_failing( $report ) ) {
			WP_CLI::halt( 1 );
		}
	}

	/**
	 * Lists scheduled cron events with owner and status, soonest first.
	 *
	 * Shows the first 100 by default; a note on stderr says when there are more.
	 * Status is scheduled, overdue, paused or orphaned (nothing handles the hook).
	 * Owner is plugin, theme, mu-plugin, core, unknown or orphaned.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Only events with this status.
	 *
	 * [--owner=<owner>]
	 * : Only events handled by this kind of owner.
	 *
	 * [--hook=<text>]
	 * : Only hooks whose name contains this text (case-insensitive).
	 *
	 * [--limit=<number>]
	 * : Most events to show; 0 for all.
	 * ---
	 * default: 100
	 * ---
	 *
	 * [--fields=<fields>]
	 * : Columns, comma-separated. Also available: owner_type, owner_slug, next_run, next_run_local, interval, key.
	 *
	 * [--format=<format>]
	 * : Render as table (default), csv, json, yaml or count (matches before --limit).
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
	 *     wp performant-cron events --owner=plugin --hook=woocommerce --format=json
	 *     wp performant-cron events --status=orphaned --format=count
	 *
	 * @param array<int, string>    $args       Positional args (none).
	 * @param array<string, string> $assoc_args Flags.
	 */
	public function events( $args, $assoc_args ): void {
		unset( $args );
		$format = $assoc_args['format'] ?? 'table';
		$limit  = isset( $assoc_args['limit'] ) ? (int) $assoc_args['limit'] : self::DEFAULT_LIMIT;
		if ( $limit < 0 ) {
			WP_CLI::error( '--limit must be 0 (all) or more.' );
		}

		try {
			$result = $this->event_rows( $assoc_args, 'count' === $format ? 0 : $limit );
		} catch ( InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}

		if ( 'count' === $format ) {
			WP_CLI::line( (string) $result['total'] );
			return;
		}

		$structured = in_array( $format, array( 'json', 'yaml' ), true );
		$items      = array_map( static fn( array $row ): array => self::display_row( $row, $structured ), $result['rows'] );
		( new Formatter( $assoc_args, self::EVENT_FIELDS ) )->display_items( $items );

		if ( count( $result['rows'] ) < $result['total'] ) {
			WP_CLI::warning( sprintf( 'Showing %d of %d events. Use --limit=0 for all.', count( $result['rows'] ), $result['total'] ) );
		}
	}

	/**
	 * The status facts. No HTTP, no writes.
	 *
	 * @return array<string, mixed>
	 */
	public function status_report(): array {
		$now         = time();
		$last_tick   = (int) get_option( TickRecorder::LAST_TICK_OPTION, 0 );
		$stale_after = (int) Plugin::settings()->get( 'stopped_after_hours' ) * HOUR_IN_SECONDS;
		$check       = ( new LastTickCheck( $last_tick, $now, $stale_after ) )->run();

		$counts = array(
			'scheduled' => 0,
			'overdue'   => 0,
			'paused'    => 0,
			'orphaned'  => 0,
		);
		$oldest = 0;
		$next   = null;
		foreach ( $this->reader->events() as $event ) {
			$status = RestController::status( $event, $this->owners->resolve( $event['hook'] ), $now );
			++$counts[ $status ];
			if ( 'overdue' === $status && 0 === $oldest ) {
				$oldest = $event['timestamp']; // Soonest first, so the first overdue one is the oldest.
			}
			if ( null === $next && in_array( $status, array( 'scheduled', 'orphaned' ), true ) && $event['timestamp'] >= $now ) {
				$next = $event;
			}
		}

		return array(
			'state'             => self::STATE_OF_CHECK[ $check->status ] ?? 'unknown',
			'last_run'          => $last_tick > 0 ? wp_date( 'Y-m-d H:i:s T', $last_tick ) . ' (' . human_time_diff( $last_tick, $now ) . ' ago)' : 'never',
			'wp_cron_disabled'  => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'yes' : 'no',
			'alternate_wp_cron' => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ? 'yes' : 'no',
			'events'            => array_sum( $counts ),
			'overdue'           => $counts['overdue'],
			'oldest_overdue'    => $oldest > 0 ? human_time_diff( $oldest, $now ) . ' ago' : '',
			'paused'            => $counts['paused'],
			'orphaned'          => $counts['orphaned'],
			'next_event'        => $next ? $next['hook'] : '',
			'next_run'          => $next ? wp_date( 'Y-m-d H:i:s T', $next['timestamp'] ) : '',
		);
	}

	/**
	 * Whether the exit code should be non-zero: cron is stopped.
	 *
	 * @param array<string, mixed> $report From status_report().
	 */
	public function status_is_failing( array $report ): bool {
		return 'stopped' === $report['state'];
	}

	/**
	 * Matching events, soonest first, as flat rows.
	 *
	 * @param array<string, mixed> $filters Any of status, owner, hook.
	 * @param int                  $limit   Most rows to return; 0 for all.
	 * @return array{total: int, rows: array<int, array<string, mixed>>}
	 * @throws InvalidArgumentException For a status or owner that doesn't exist.
	 */
	public function event_rows( array $filters, int $limit ): array {
		$status = (string) ( $filters['status'] ?? '' );
		$owner  = (string) ( $filters['owner'] ?? '' );
		$hook   = strtolower( trim( (string) ( $filters['hook'] ?? '' ) ) );
		$this->require_choice( 'status', $status, RestController::STATUSES );
		$this->require_choice( 'owner', $owner, RestController::OWNERS );

		$now     = time();
		$matches = array();
		foreach ( $this->reader->events() as $event ) {
			if ( '' !== $hook && ! str_contains( strtolower( $event['hook'] ), $hook ) ) {
				continue;
			}
			$event_owner = $this->owners->resolve( $event['hook'] );
			$event_state = RestController::status( $event, $event_owner, $now );
			if ( ( '' !== $status && $status !== $event_state ) || ( '' !== $owner && $owner !== $event_owner['type'] ) ) {
				continue;
			}
			$matches[] = array( $event, $event_owner, $event_state );
		}

		$rows = array();
		foreach ( $limit > 0 ? array_slice( $matches, 0, $limit ) : $matches as list( $event, $event_owner, $event_state ) ) {
			$rows[] = $this->row( $event, $event_owner, $event_state, $now );
		}
		return array(
			'total' => count( $matches ),
			'rows'  => $rows,
		);
	}

	/**
	 * Make a row printable: text formats get args as a JSON string, json/yaml keep the real value.
	 *
	 * @param array<string, mixed> $row        From event_rows().
	 * @param bool                 $structured Whether the format keeps nested data.
	 * @return array<string, mixed>
	 */
	public static function display_row( array $row, bool $structured ): array {
		if ( ! $structured ) {
			$row['args'] = (string) wp_json_encode( $row['args'] );
		}
		return $row;
	}

	/**
	 * One flat row.
	 *
	 * @param array<string, mixed>  $event       Event from CronReader.
	 * @param array<string, string> $event_owner Owner.
	 * @param string                $state       Status.
	 * @param int                   $now         Current time.
	 * @return array<string, mixed>
	 */
	private function row( array $event, array $event_owner, string $state, int $now ): array {
		$timestamp = (int) $event['timestamp'];
		$distance  = human_time_diff( $now, $timestamp );
		return array(
			'hook'              => $event['hook'],
			'owner'             => $event_owner['label'],
			'owner_type'        => $event_owner['type'],
			'owner_slug'        => $event_owner['slug'],
			'status'            => $state,
			'next_run'          => $timestamp,
			'next_run_gmt'      => gmdate( 'Y-m-d H:i:s', $timestamp ),
			'next_run_local'    => wp_date( 'Y-m-d H:i:s T', $timestamp ),
			'next_run_relative' => $timestamp < $now ? $distance . ' ago' : 'in ' . $distance,
			'schedule'          => $event['schedule'] ? $event['schedule'] : '',
			'interval'          => $event['interval'],
			'args'              => $event['args'],
			'key'               => $event['key'],
		);
	}

	/**
	 * Reject a value that isn't one of the choices.
	 *
	 * @param string             $name    Option name.
	 * @param string             $value   Given value, '' for none.
	 * @param array<int, string> $choices Allowed values.
	 * @throws InvalidArgumentException When it isn't allowed.
	 */
	private function require_choice( string $name, string $value, array $choices ): void {
		if ( '' !== $value && ! in_array( $value, $choices, true ) ) {
			throw new InvalidArgumentException( sprintf( "Invalid --%s '%s'. Use one of: %s.", $name, $value, implode( ', ', $choices ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI text, not HTML.
		}
	}
}
