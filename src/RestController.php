<?php
/**
 * REST routes for the screens (SPEC §9 component 13). Routes are added as their flows ship.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Diagnosis\Diagnosis;
use WP_REST_Request;

/**
 * GET /events (F2), GET /log (F6), POST /diagnose (F4).
 */
final class RestController {

	private const STATUSES = array( 'scheduled', 'overdue', 'paused', 'orphaned' );
	private const OWNERS   = array( 'plugin', 'theme', 'mu-plugin', 'core', 'unknown', 'orphaned' );
	private const RESULTS  = array( 'ok', 'failed' );

	// SPEC §10: the large fixture has 10,000 events; one page must stay cheap to build.
	private const PER_PAGE     = 50;
	private const MAX_PER_PAGE = 100;

	/**
	 * Create the controller.
	 *
	 * @param CronReader    $reader   Cron array reader.
	 * @param OwnerResolver $resolver Owner resolver.
	 * @param RunLog        $log      Run log (F6).
	 */
	public function __construct( private CronReader $reader, private OwnerResolver $resolver, private RunLog $log ) {}

	/**
	 * Add the routes to the REST base.
	 *
	 * @param Rest $rest REST base.
	 */
	public function add_to( Rest $rest ): void {
		$rest->route(
			'/events',
			'GET',
			'manage_options',
			array( $this, 'list_events' ),
			array(
				'status'   => array(
					'type' => 'string',
					'enum' => self::STATUSES,
				),
				'owner'    => array(
					'type' => 'string',
					'enum' => self::OWNERS,
				),
				'search'   => array( 'type' => 'string' ),
				'page'     => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'per_page' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => self::MAX_PER_PAGE,
				),
			)
		);
		$rest->route(
			'/log',
			'GET',
			'manage_options',
			array( $this, 'list_log' ),
			array(
				'hook'     => array(
					'type'      => 'string',
					'maxLength' => 191,
				),
				'status'   => array(
					'type' => 'string',
					'enum' => self::RESULTS,
				),
				'page'     => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'per_page' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => self::MAX_PER_PAGE,
				),
			)
		);
		$rest->route( '/diagnose', 'POST', 'manage_options', array( $this, 'diagnose' ) );
	}

	/**
	 * Recent runs from the run log, newest first (F6). A missing table is reported, not an error.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{available: bool, total: int, page: int, per_page: int, pages: int, runs: array<int, array<string, mixed>>}
	 */
	public function list_log( WP_REST_Request $request ): array {
		$page      = max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) );
		$per_page  = (int) ( $request->get_param( 'per_page' ) ?? self::PER_PAGE );
		$available = $this->log->table_exists();
		$found     = $available
			? $this->log->search( trim( (string) $request->get_param( 'hook' ) ), (string) $request->get_param( 'status' ), $page, $per_page )
			: array(
				'total' => 0,
				'rows'  => array(),
			);

		return array(
			'available' => $available,
			'total'     => $found['total'],
			'page'      => $page,
			'per_page'  => $per_page,
			'pages'     => (int) ceil( $found['total'] / $per_page ),
			'runs'      => array_map( fn( array $row ) => $this->present_run( $row ), $found['rows'] ),
		);
	}

	/**
	 * Run every diagnosis check (F4).
	 *
	 * @return array{status: string, checks: array<int, array<string, mixed>>}
	 */
	public function diagnose(): array {
		return Diagnosis::for_site()->run();
	}

	/**
	 * List events with owner and status, filtered, one page at a time. `total` counts every match.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{total: int, page: int, per_page: int, pages: int, events: array<int, array<string, mixed>>}
	 */
	public function list_events( WP_REST_Request $request ): array {
		$status   = (string) $request->get_param( 'status' );
		$owner    = (string) $request->get_param( 'owner' );
		$search   = strtolower( trim( (string) $request->get_param( 'search' ) ) );
		$page     = max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) );
		$per_page = (int) ( $request->get_param( 'per_page' ) ?? self::PER_PAGE );
		$now      = time();
		$matches  = array();

		foreach ( $this->reader->events() as $event ) {
			if ( '' !== $search && ! str_contains( strtolower( $event['hook'] ), $search ) ) {
				continue;
			}
			$event_owner     = $this->resolver->resolve( $event['hook'] );
			$event['owner']  = $event_owner;
			$event['status'] = $this->status( $event, $event_owner, $now );
			if ( ( '' !== $status && $status !== $event['status'] ) || ( '' !== $owner && $owner !== $event_owner['type'] ) ) {
				continue;
			}
			$matches[] = $event;
		}

		// Only the requested page is formatted: dates and relative phrases are the costly part.
		$rows = array();
		foreach ( array_slice( $matches, ( $page - 1 ) * $per_page, $per_page ) as $event ) {
			$rows[] = $this->present( $event, $now );
		}

		return array(
			'total'    => count( $matches ),
			'page'     => $page,
			'per_page' => $per_page,
			'pages'    => (int) ceil( count( $matches ) / $per_page ),
			'events'   => $rows,
		);
	}

	/**
	 * Shape one run for the Log screen: the stored values, plus times and sizes in the site's format.
	 *
	 * @param array<string, mixed> $row A run_log row.
	 * @return array<string, mixed>
	 */
	private function present_run( array $row ): array {
		$started  = (int) strtotime( $row['started_at'] . ' UTC' );
		$ms       = (int) $row['duration_ms'];
		$peak_kb  = (int) $row['peak_mem_kb'];
		$duration = $ms < 1000
			/* translators: %d: milliseconds. */
			? sprintf( __( '%d ms', 'performant-cron-manager' ), $ms )
			/* translators: %s: seconds with two decimals, such as "1.50". */
			: sprintf( __( '%s s', 'performant-cron-manager' ), number_format_i18n( $ms / 1000, 2 ) );
		return array(
			'id'            => (int) $row['id'],
			'hook'          => $row['hook'],
			'owner'         => $row['owner'],
			'started_at'    => gmdate( 'c', $started ),
			'started_local' => wp_date( 'Y-m-d H:i:s T', $started ),
			'duration_ms'   => $ms,
			'duration'      => $duration,
			'peak_mem_kb'   => $peak_kb,
			'peak_memory'   => size_format( $peak_kb * 1024, 1 ),
			'status'        => $row['status'],
			'error'         => $row['error'],
		);
	}

	/**
	 * Status of one event. Paused wins: it is something the user chose.
	 *
	 * @param array<string, mixed>  $event Event.
	 * @param array<string, string> $owner Owner.
	 * @param int                   $now   Current time.
	 */
	private function status( array $event, array $owner, int $now ): string {
		if ( $event['paused'] ) {
			return 'paused';
		}
		if ( 'orphaned' === $owner['type'] ) {
			return 'orphaned';
		}
		return $event['timestamp'] < $now ? 'overdue' : 'scheduled';
	}

	/**
	 * Shape one event for the screen: times in the site timezone, plus a relative phrase.
	 *
	 * @param array<string, mixed> $event Event with owner and status.
	 * @param int                  $now   Current time.
	 * @return array<string, mixed>
	 */
	private function present( array $event, int $now ): array {
		$timestamp = (int) $event['timestamp'];
		$distance  = human_time_diff( $now, $timestamp );
		return array(
			'key'               => $event['key'],
			'hook'              => $event['hook'],
			'owner'             => $event['owner'],
			'schedule'          => $event['schedule'],
			'interval'          => $event['interval'],
			'next_run'          => $timestamp,
			'next_run_local'    => wp_date( 'Y-m-d H:i:s T', $timestamp ),
			/* translators: %s: time span such as "5 minutes". */
			'next_run_relative' => $timestamp < $now ? sprintf( __( '%s ago', 'performant-cron-manager' ), $distance ) : sprintf( __( 'in %s', 'performant-cron-manager' ), $distance ),
			'args'              => $event['args'],
			'status'            => $event['status'],
		);
	}
}
