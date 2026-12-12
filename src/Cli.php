<?php
/**
 * WP-CLI commands `wp performant-cron status` and `events` (SPEC §9 component 14, "WP-CLI").
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use InvalidArgumentException;
use Performant\CronManager\Diagnosis\Diagnosis;
use WP_CLI;

/**
 * Read-only views of cron for someone on SSH. The data methods return plain arrays (tested in PHPUnit);
 * the two command methods only parse options, print and set the exit code.
 */
final class Cli {

	private const EVENT_FIELDS = array( 'key', 'hook', 'owner', 'owner_type', 'owner_slug', 'status', 'schedule', 'interval', 'next_run', 'next_run_gmt', 'next_run_local', 'next_run_relative', 'args' );
	private const EVENT_COLUMN = array( 'hook', 'owner', 'status', 'schedule', 'next_run_gmt', 'next_run_relative', 'args' );
	private const FORMATS      = array( 'table', 'csv', 'json', 'yaml' );

	/**
	 * Create the command set.
	 *
	 * @param CronReader    $reader Cron array reader.
	 * @param OwnerResolver $owners Owner resolver.
	 */
	public function __construct( private CronReader $reader, private OwnerResolver $owners ) {}

	/**
	 * Register `wp performant-cron`. Does nothing outside WP-CLI.
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'performant-cron', new self( new CronReader(), new OwnerResolver() ) );
		}
	}

	/**
	 * Show whether cron is running: last run, event counts by status, the next event and any problem found.
	 *
	 * Makes no HTTP request and changes nothing. Exits 1 when a check fails (for example cron has not run for
	 * longer than the "stopped" threshold), so a script can use it; warnings exit 0. The loopback test is not run here.
	 *
	 * ## OPTIONS
	 *
	 * [--field=<field>]
	 * : Print one value only, such as `overdue` or `last_tick_gmt`.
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
	 * ## EXAMPLES
	 *
	 *     wp performant-cron status
	 *     wp performant-cron status --format=json
	 *     wp performant-cron status --field=overdue
	 *
	 * @param array<int, string>    $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function status( $args, $assoc_args ): void {
		unset( $args );
		$format = $this->format( $assoc_args );
		$data   = $this->status_data( time() );

		$field = $assoc_args['field'] ?? null;
		if ( null !== $field ) {
			if ( ! array_key_exists( $field, $data ) ) {
				WP_CLI::error( sprintf( 'Invalid field "%s". Fields: %s.', $field, implode( ', ', array_keys( $data ) ) ) );
			}
			WP_CLI::print_value( $data[ $field ], array( 'format' => 'json' === $format ? 'json' : 'table' ) );
		} elseif ( 'json' === $format ) {
			WP_CLI::print_value( $data, array( 'format' => 'json' ) );
		} else {
			$rows = array();
			foreach ( $data as $name => $value ) {
				if ( 'problems' !== $name ) {
					$rows[] = array(
						'field' => $name,
						'value' => $this->plain( $value ),
					);
				}
			}
			\WP_CLI\Utils\format_items( $format, $rows, array( 'field', 'value' ) );
		}

		foreach ( $data['problems'] as $problem ) {
			// Warnings go to stderr, so piped output stays clean.
			WP_CLI::warning( sprintf( '%s: %s %s', $problem['label'], $problem['cause'], $problem['fix'] ) );
		}
		if ( 'fail' === $data['diagnosis'] ) {
			WP_CLI::halt( 1 );
		}
	}

	/**
	 * List scheduled cron events, soonest first, with owner and status.
	 *
	 * Status is one of scheduled, overdue, paused or orphaned (nothing handles the hook); owner is the plugin,
	 * theme or part of WordPress that handles it. Changes nothing. Exits 0 when nothing matches.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Only events with this status: scheduled, overdue, paused or orphaned.
	 *
	 * [--owner=<type>]
	 * : Only events handled by this kind of owner: plugin, theme, mu-plugin, core, unknown or orphaned.
	 *
	 * [--hook=<text>]
	 * : Only hooks whose name contains this text (case-insensitive).
	 *
	 * [--limit=<number>]
	 * : Show at most this many events (the soonest). 0 means all.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--fields=<fields>]
	 * : Comma-separated columns. Available: key, hook, owner, owner_type, owner_slug, status, schedule, interval, next_run, next_run_gmt, next_run_local, next_run_relative, args.
	 *
	 * [--field=<field>]
	 * : Print one column only.
	 *
	 * [--format=<format>]
	 * : Render output in a particular format. `ids` prints one event key per line; `count` prints the number of matches.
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
	 *     wp performant-cron events --owner=orphaned --fields=hook,next_run_gmt
	 *     wp performant-cron events --hook=woocommerce --format=count
	 *
	 * @param array<int, string>    $args       Positional arguments (none).
	 * @param array<string, string> $assoc_args Options.
	 */
	public function events( $args, $assoc_args ): void {
		unset( $args );
		$format  = $this->format( $assoc_args, array( 'ids', 'count' ) );
		$filters = array_intersect_key( $assoc_args, array_flip( array( 'status', 'owner', 'hook', 'limit' ) ) );
		try {
			$rows = $this->event_rows( $filters, time() );
		} catch ( InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}

		if ( 'count' === $format ) {
			WP_CLI::line( (string) count( $rows ) );
			return;
		}
		if ( 'ids' === $format ) {
			WP_CLI::line( implode( ' ', array_column( $rows, 'key' ) ) );
			return;
		}
		$fields = isset( $assoc_args['field'] ) ? array( $assoc_args['field'] ) : ( isset( $assoc_args['fields'] ) ? array_map( 'trim', explode( ',', $assoc_args['fields'] ) ) : self::EVENT_COLUMN );
		$bad    = array_diff( $fields, self::EVENT_FIELDS );
		if ( $bad ) {
			WP_CLI::error( sprintf( 'Invalid field "%s". Fields: %s.', reset( $bad ), implode( ', ', self::EVENT_FIELDS ) ) );
		}
		if ( isset( $assoc_args['field'] ) ) {
			foreach ( $rows as $row ) {
				WP_CLI::line( $this->plain( $row[ $fields[0] ] ) );
			}
			return;
		}
		\WP_CLI\Utils\format_items( $format, $rows, $fields );
	}

	/**
	 * Everything `status` reports.
	 *
	 * @param int $now Current time.
	 * @return array<string, mixed>
	 */
	public function status_data( int $now ): array {
		$counts  = array_fill_keys( CronReader::STATUSES, 0 );
		$next    = null;
		$oldest  = null;
		$past    = 0;
		$total   = 0;
		$tick    = (int) get_option( TickRecorder::LAST_TICK_OPTION, 0 );
		$checks  = Diagnosis::for_site( false )->run();
		$problem = array();

		foreach ( $this->reader->events() as $event ) {
			++$total;
			++$counts[ CronReader::status_of( $event, $this->owners->resolve( $event['hook'] ), $now ) ];
			if ( $event['timestamp'] < $now ) {
				++$past;
				$oldest ??= $now - $event['timestamp']; // Sorted soonest first, so the first past-due one is the oldest.
			} else {
				$next ??= $event;
			}
		}
		foreach ( $checks['checks'] as $check ) {
			if ( 'pass' !== $check['status'] ) {
				$problem[] = array_intersect_key( $check, array_flip( array( 'id', 'label', 'status', 'cause', 'fix' ) ) );
			}
		}

		return array(
			'diagnosis'          => $checks['status'],
			'last_tick'          => $tick > 0 ? $tick : null,
			'last_tick_gmt'      => $tick > 0 ? gmdate( 'Y-m-d H:i:s', $tick ) : null,
			'last_tick_relative' => $tick > 0 ? $this->relative( $tick, $now ) : null,
			'wp_cron_disabled'   => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'events'             => $total,
			'scheduled'          => $counts['scheduled'],
			'overdue'            => $counts['overdue'],
			'paused'             => $counts['paused'],
			'orphaned'           => $counts['orphaned'],
			'past_due'           => $past,
			'oldest_overdue_age' => $oldest,
			'next_hook'          => $next['hook'] ?? null,
			'next_run_gmt'       => $next ? gmdate( 'Y-m-d H:i:s', $next['timestamp'] ) : null,
			'problems'           => $problem,
		);
	}

	/**
	 * Events as flat rows, soonest first, filtered.
	 *
	 * @param array<string, string|int> $filters Any of status, owner, hook, limit.
	 * @param int                       $now     Current time.
	 * @return array<int, array<string, mixed>>
	 * @throws InvalidArgumentException For a status, owner or limit that does not exist.
	 */
	public function event_rows( array $filters, int $now ): array {
		$status = (string) ( $filters['status'] ?? '' );
		$owner  = (string) ( $filters['owner'] ?? '' );
		$hook   = strtolower( trim( (string) ( $filters['hook'] ?? '' ) ) );
		$limit  = $filters['limit'] ?? 0;
		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Command-line text, never HTML.
		if ( '' !== $status && ! in_array( $status, CronReader::STATUSES, true ) ) {
			throw new InvalidArgumentException( sprintf( 'Invalid --status "%s". Use one of: %s.', $status, implode( ', ', CronReader::STATUSES ) ) );
		}
		if ( '' !== $owner && ! in_array( $owner, CronReader::OWNER_TYPES, true ) ) {
			throw new InvalidArgumentException( sprintf( 'Invalid --owner "%s". Use one of: %s.', $owner, implode( ', ', CronReader::OWNER_TYPES ) ) );
		}
		if ( ! is_numeric( $limit ) || (int) $limit < 0 || (string) (int) $limit !== (string) $limit ) {
			throw new InvalidArgumentException( sprintf( 'Invalid --limit "%s". Use a whole number, 0 for all.', (string) $limit ) );
		}
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

		$rows = array();
		foreach ( $this->reader->events() as $event ) {
			if ( '' !== $hook && ! str_contains( strtolower( $event['hook'] ), $hook ) ) {
				continue;
			}
			$event_owner = $this->owners->resolve( $event['hook'] );
			$event_state = CronReader::status_of( $event, $event_owner, $now );
			if ( ( '' !== $status && $status !== $event_state ) || ( '' !== $owner && $owner !== $event_owner['type'] ) ) {
				continue;
			}
			$rows[] = $this->row( $event, $event_owner, $event_state, $now );
			if ( (int) $limit > 0 && count( $rows ) >= (int) $limit ) {
				break;
			}
		}
		return $rows;
	}

	/**
	 * One event as a flat row. Times are UTC in `next_run_gmt` and in the site timezone in `next_run_local`.
	 *
	 * @param array<string, mixed>  $event Event from CronReader.
	 * @param array<string, string> $owner Owner.
	 * @param string                $state Status.
	 * @param int                   $now   Current time.
	 * @return array<string, mixed>
	 */
	private function row( array $event, array $owner, string $state, int $now ): array {
		$time = (int) $event['timestamp'];
		return array(
			'key'               => $event['key'],
			'hook'              => $event['hook'],
			'owner'             => 'orphaned' === $owner['type'] ? 'orphaned' : $owner['label'],
			'owner_type'        => $owner['type'],
			'owner_slug'        => $owner['slug'],
			'status'            => $state,
			'schedule'          => $event['schedule'] ? $event['schedule'] : 'once',
			'interval'          => $event['interval'],
			'next_run'          => $time,
			'next_run_gmt'      => gmdate( 'Y-m-d H:i:s', $time ),
			'next_run_local'    => wp_date( 'Y-m-d H:i:s T', $time ),
			'next_run_relative' => $this->relative( $time, $now ),
			'args'              => (string) wp_json_encode( $event['args'] ),
		);
	}

	/**
	 * "in 5 minutes" or "5 minutes ago".
	 *
	 * @param int $time Event time.
	 * @param int $now  Current time.
	 */
	private function relative( int $time, int $now ): string {
		$distance = human_time_diff( $now, $time );
		/* translators: %s: time span such as "5 minutes". */
		return $time < $now ? sprintf( __( '%s ago', 'performant-cron-manager' ), $distance ) : sprintf( __( 'in %s', 'performant-cron-manager' ), $distance );
	}

	/**
	 * A cell as text: yes/no for booleans, empty for null.
	 *
	 * @param mixed $value Value.
	 */
	private function plain( mixed $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'yes' : 'no';
		}
		return null === $value ? '' : (string) ( is_scalar( $value ) ? $value : wp_json_encode( $value ) );
	}

	/**
	 * The --format option, checked.
	 *
	 * @param array<string, string> $assoc_args Options.
	 * @param string[]              $extra      Formats this command adds to the usual four.
	 */
	private function format( array $assoc_args, array $extra = array() ): string {
		$format = $assoc_args['format'] ?? 'table';
		$valid  = array_merge( self::FORMATS, $extra );
		if ( ! in_array( $format, $valid, true ) ) {
			WP_CLI::error( sprintf( 'Invalid format "%s". Use one of: %s.', $format, implode( ', ', $valid ) ) );
		}
		return $format;
	}
}
