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
 * GET /events (F2), POST /diagnose (F4), GET /log (F6).
 */
final class RestController {

	private const STATUSES = array( 'scheduled', 'overdue', 'paused', 'orphaned' );
	private const OWNERS   = array( 'plugin', 'theme', 'mu-plugin', 'core', 'unknown', 'orphaned' );

	// What the run log stores in `status` (ok and failed today; skipped is the paused-hook row, SPEC §9 component 3).
	public const LOG_STATUSES = array( 'ok', 'failed', 'skipped' );

	// SPEC §10: the large fixture has 10,000 events; one page must stay cheap to build.
	private const PER_PAGE     = 50;
	private const MAX_PER_PAGE = 100;

	/**
	 * Create the controller.
	 *
	 * @param CronReader    $reader   Cron array reader.
	 * @param OwnerResolver $resolver Owner resolver.
	 * @param RunLog        $log      Run log.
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
		$rest->route( '/diagnose', 'POST', 'manage_options', array( $this, 'diagnose' ) );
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
					'enum' => self::LOG_STATUSES,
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
	 * Recent run-log rows, newest first, one page at a time. `available` is false when the table is missing.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{available: bool, total: int, page: int, per_page: int, pages: int, rows: array<int, array<string, mixed>>}
	 */
	public function list_log( WP_REST_Request $request ): array {
		$page     = max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) );
		$per_page = (int) ( $request->get_param( 'per_page' ) ?? self::PER_PAGE );
		$result   = $this->log->page( trim( (string) $request->get_param( 'hook' ) ), (string) $request->get_param( 'status' ), $page, $per_page );

		$rows = array();
		foreach ( $result['rows'] as $row ) {
			$rows[] = $this->present_run( $row );
		}
		return array(
			// Only an empty answer needs the extra query: a row proves the table is there.
			'available' => array() !== $rows || $this->log->table_exists(),
			'total'     => $result['total'],
			'page'      => $page,
			'per_page'  => $per_page,
			'pages'     => (int) ceil( $result['total'] / $per_page ),
			'rows'      => $rows,
		);
	}

	/**
	 * Shape one run-log row: the stored UTC time becomes a timestamp and the site-timezone text.
	 *
	 * @param array<string, mixed> $row Row from the run log.
	 * @return array<string, mixed>
	 */
	private function present_run( array $row ): array {
		$started = (int) strtotime( $row['started_at'] . ' UTC' );
		return array(
			'id'               => (int) $row['id'],
			'hook'             => (string) $row['hook'],
			'owner'            => (string) $row['owner'],
			'started_at'       => $started,
			'started_at_local' => wp_date( 'Y-m-d H:i:s T', $started ),
			'duration_ms'      => (int) $row['duration_ms'],
			'peak_mem_kb'      => (int) $row['peak_mem_kb'],
			'status'           => (string) $row['status'],
			'error'            => null === $row['error'] || '' === $row['error'] ? null : (string) $row['error'],
			'context'          => (string) $row['context'],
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
