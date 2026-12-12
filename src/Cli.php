<?php
/**
 * WP-CLI commands (SPEC §9 component 14): `wp performant-cron status` and `events`.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use InvalidArgumentException;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Diagnosis\Diagnosis;
use WP_CLI;

/**
 * Cron health and events from the command line. The *_report() methods return plain arrays (and are what
 * the tests cover); the command methods only render them the way WP-CLI's own commands do.
 */
final class Cli {

	public const COMMAND = 'performant-cron';

	private const EVENT_FIELDS = array( 'hook', 'owner', 'status', 'next_run_gmt', 'next_run_relative', 'schedule', 'args' );

	/**
	 * Create the commands.
	 *
	 * @param CronReader    $reader Cron array reader.
	 * @param OwnerResolver $owners Owner resolver.
	 * @param RunLog        $log    Run log.
	 */
	public function __construct( private CronReader $reader, private OwnerResolver $owners, private RunLog $log ) {}

	/**
	 * Register the commands. Does nothing outside WP-CLI.
	 */
	public function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( self::COMMAND, $this );
		}
	}

	/**
	 * Show whether cron is running, and what is waiting in it.
	 *
	 * Local facts only: the last cron run, constants, event counts and the last logged run. It makes no
	 * HTTP request, so it is fast and safe to run from a monitor. Exits 1 when cron has stopped or is
	 * disabled with nothing replacing it (verdict `fail`), 0 otherwise. Problems are also printed to
	 * stderr as warnings.
	 *
	 * ## OPTIONS
	 *
	 * [--field=<field>]
	 * : Print one value, such as `verdict` or `last_tick`.
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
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
	 *     wp performant-cron status --field=verdict
	 *
	 * @param string[]              $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function status( $args, $assoc_args ): void {
		unset( $args );
		$report = $this->status_report();
		$field  = (string) ( $assoc_args['field'] ?? '' );
		$format = (string) ( $assoc_args['format'] ?? 'table' );

		if ( '' !== $field ) {
			if ( ! array_key_exists( $field, $report ) ) {
				WP_CLI::error( sprintf( 'Invalid field "%s". Valid fields: %s.', $field, implode( ', ', array_keys( $report ) ) ) );
			}
			$value = $report[ $field ];
			WP_CLI::line( is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ) );
		} elseif ( in_array( $format, array( 'json', 'yaml' ), true ) ) {
			WP_CLI::print_value( $report, array( 'format' => $format ) );
		} else {
			WP_CLI\Utils\format_items( 'table', $this->status_rows( $report ), array( 'Field', 'Value' ) );
		}

		foreach ( $report['checks'] as $check ) {
			if ( 'pass' !== $check['status'] ) {
				WP_CLI::warning( trim( $check['label'] . ': ' . $check['cause'] . ' ' . $check['fix'] ) );
			}
		}
		if ( 'fail' === $report['verdict'] ) {
			WP_CLI::halt( 1 );
		}
	}

	/**
	 * List cron events, soonest first, with who owns each one and its status.
	 *
	 * Statuses: scheduled, overdue (past its time, still waiting), paused, orphaned (nothing handles
	 * the hook). Times are UTC. With `--format=ids` it prints one event key per line; with
	 * `--format=count` the number of matches (before `--limit`). No match prints nothing and exits 0.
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
	 * : Only events whose hook belongs to this kind of owner.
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
	 * [--hook=<text>]
	 * : Only events whose hook name contains this text (case-insensitive).
	 *
	 * [--limit=<number>]
	 * : Show at most this many events (the soonest). Default: all.
	 *
	 * [--fields=<fields>]
	 * : Comma-separated fields. Available: hook, owner, owner_label, status, next_run, next_run_gmt, next_run_relative, schedule, interval, args, key.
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
	 *   - ids
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-cron events --status=overdue
	 *     wp performant-cron events --owner=orphaned --format=ids
	 *     wp performant-cron events --hook=woocommerce --limit=10 --fields=hook,next_run_gmt
	 *
	 * @param string[]              $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function events( $args, $assoc_args ): void {
		unset( $args );
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		try {
			$report = $this->events_report( $assoc_args );
		} catch ( InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}

		$fields = '' !== ( $assoc_args['fields'] ?? '' ) ? array_map( 'trim', explode( ',', (string) $assoc_args['fields'] ) ) : self::EVENT_FIELDS;
		$rows   = $report['rows'];
		if ( 'count' === $format ) {
			WP_CLI::line( (string) $report['total'] );
			return;
		}
		if ( 'ids' === $format ) {
			WP_CLI::line( implode( ' ', array_column( $rows, 'key' ) ) );
			return;
		}
		$structured = in_array( $format, array( 'json', 'yaml' ), true );
		foreach ( $rows as &$row ) {
			if ( ! $structured ) {
				$row['args'] = (string) wp_json_encode( $row['args'] );
			}
		}
		unset( $row );
		WP_CLI\Utils\format_items( $format, $rows, $fields );
	}

	/**
	 * Cron health, as one flat array.
	 *
	 * @return array<string, mixed>
	 */
	public function status_report(): array {
		$now       = time();
		$last_tick = (int) get_option( TickRecorder::LAST_TICK_OPTION, 0 );
		$counts    = array_fill_keys( CronReader::STATUSES, 0 );
		$first     = null;
		$total     = 0;
		foreach ( $this->reader->events() as $event ) {
			$status = CronReader::status_of( $event, $this->owners->resolve( $event['hook'] )['type'], $now );
			++$counts[ $status ];
			++$total;
			$first ??= $event;
		}

		$diagnosis = Diagnosis::for_site( false )->run();
		$last_run  = $this->log->recent( 1 )[0] ?? null;

		return array(
			'verdict'          => $diagnosis['status'],
			'last_tick'        => $last_tick,
			'last_tick_gmt'    => $last_tick > 0 ? gmdate( 'Y-m-d H:i:s', $last_tick ) : null,
			'last_tick_ago'    => $last_tick > 0 ? $this->relative( $last_tick, $now ) : null,
			'wp_cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'alternate_cron'   => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
			'events'           => $total,
			'overdue'          => $counts['overdue'],
			'paused'           => $counts['paused'],
			'orphaned'         => $counts['orphaned'],
			'next_event'       => $first ? array(
				'hook'         => $first['hook'],
				'next_run_gmt' => gmdate( 'Y-m-d H:i:s', $first['timestamp'] ),
			) : null,
			'last_run'         => $last_run ? array(
				'hook'        => (string) $last_run['hook'],
				'status'      => (string) $last_run['status'],
				'started_at'  => (string) $last_run['started_at'],
				'duration_ms' => (int) $last_run['duration_ms'],
			) : null,
			'checks'           => $diagnosis['checks'],
		);
	}

	/**
	 * Events matching the filters, soonest first.
	 *
	 * @param array<string, mixed> $filters status, owner, hook, limit (all optional).
	 * @return array{total: int, rows: array<int, array<string, mixed>>}
	 * @throws InvalidArgumentException For an unknown status or owner, or a limit that is not a positive integer.
	 */
	public function events_report( array $filters ): array {
		$status = (string) ( $filters['status'] ?? '' );
		$owner  = (string) ( $filters['owner'] ?? '' );
		$hook   = strtolower( trim( (string) ( $filters['hook'] ?? '' ) ) );
		$limit  = $this->limit( $filters['limit'] ?? null );
		if ( '' !== $status && ! in_array( $status, CronReader::STATUSES, true ) ) {
			throw new InvalidArgumentException( esc_html( sprintf( 'Invalid status "%s". Use one of: %s.', $status, implode( ', ', CronReader::STATUSES ) ) ) );
		}
		if ( '' !== $owner && ! in_array( $owner, CronReader::OWNERS, true ) ) {
			throw new InvalidArgumentException( esc_html( sprintf( 'Invalid owner "%s". Use one of: %s.', $owner, implode( ', ', CronReader::OWNERS ) ) ) );
		}

		$now   = time();
		$total = 0;
		$rows  = array();
		foreach ( $this->reader->events() as $event ) {
			if ( '' !== $hook && ! str_contains( strtolower( $event['hook'] ), $hook ) ) {
				continue;
			}
			$event_owner = $this->owners->resolve( $event['hook'] );
			$event_state = CronReader::status_of( $event, $event_owner['type'], $now );
			if ( ( '' !== $status && $status !== $event_state ) || ( '' !== $owner && $owner !== $event_owner['type'] ) ) {
				continue;
			}
			++$total;
			if ( null === $limit || count( $rows ) < $limit ) {
				$rows[] = array(
					'key'               => $event['key'],
					'hook'              => $event['hook'],
					'owner'             => $event_owner['type'],
					'owner_label'       => $event_owner['label'],
					'status'            => $event_state,
					'next_run'          => $event['timestamp'],
					'next_run_gmt'      => gmdate( 'Y-m-d H:i:s', $event['timestamp'] ),
					'next_run_relative' => $this->relative( $event['timestamp'], $now ),
					'schedule'          => false === $event['schedule'] ? 'once' : $event['schedule'],
					'interval'          => $event['interval'],
					'args'              => $event['args'],
				);
			}
		}
		return array(
			'total' => $total,
			'rows'  => $rows,
		);
	}

	/**
	 * Validate --limit.
	 *
	 * @param mixed $value Raw option.
	 * @throws InvalidArgumentException When it is not a positive integer.
	 */
	private function limit( mixed $value ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( ! is_numeric( $value ) || (int) $value < 1 || (string) (int) $value !== (string) $value ) {
			throw new InvalidArgumentException( 'Invalid limit. Use a whole number of 1 or more.' );
		}
		return (int) $value;
	}

	/**
	 * "5 minutes ago" or "in 2 hours" (plain English: the output is for logs and tickets).
	 *
	 * @param int $timestamp Unix time.
	 * @param int $now       Current Unix time.
	 */
	private function relative( int $timestamp, int $now ): string {
		$distance = human_time_diff( $now, $timestamp );
		return $timestamp < $now ? $distance . ' ago' : 'in ' . $distance;
	}

	/**
	 * Field/Value rows for the status table.
	 *
	 * @param array<string, mixed> $report From status_report().
	 * @return array<int, array{Field: string, Value: string}>
	 */
	private function status_rows( array $report ): array {
		$next = $report['next_event'];
		$run  = $report['last_run'];
		$rows = array(
			'Cron status'     => strtoupper( (string) $report['verdict'] ),
			'Last cron run'   => null === $report['last_tick_gmt'] ? 'never recorded' : $report['last_tick_gmt'] . ' UTC (' . $report['last_tick_ago'] . ')',
			'WP-Cron off'     => $report['wp_cron_disabled'] ? 'yes (DISABLE_WP_CRON)' : 'no',
			'Alternate cron'  => $report['alternate_cron'] ? 'yes (ALTERNATE_WP_CRON)' : 'no',
			'Events'          => sprintf( '%d (%d overdue, %d paused, %d orphaned)', $report['events'], $report['overdue'], $report['paused'], $report['orphaned'] ),
			'Soonest event'   => is_array( $next ) ? $next['hook'] . ' at ' . $next['next_run_gmt'] . ' UTC' : 'none',
			'Last logged run' => is_array( $run ) ? sprintf( '%s: %s at %s UTC (%d ms)', $run['hook'], $run['status'], $run['started_at'], $run['duration_ms'] ) : 'none',
		);
		$out  = array();
		foreach ( $rows as $field => $value ) {
			$out[] = array(
				'Field' => $field,
				'Value' => (string) $value,
			);
		}
		return $out;
	}
}
