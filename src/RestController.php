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
 * GET /events (F2), POST /diagnose (F4), GET /log (F6), GET /missed and POST /missed/publish (F7).
 */
final class RestController {

	private const STATUSES = array( 'scheduled', 'overdue', 'paused', 'orphaned' );
	private const OWNERS   = array( 'plugin', 'theme', 'mu-plugin', 'core', 'unknown', 'orphaned' );

	// SPEC §10: the large fixture has 10,000 events; one page must stay cheap to build.
	private const PER_PAGE     = 50;
	private const MAX_PER_PAGE = 100;

	// Default for the perfcron_overdue_grace filter, in seconds.
	private const OVERDUE_GRACE = 600;

	/**
	 * Create the controller.
	 *
	 * @param CronReader     $reader   Cron array reader.
	 * @param OwnerResolver  $resolver Owner resolver.
	 * @param RunLog         $log      Run log.
	 * @param MissedSchedule $missed   Missed scheduled posts.
	 */
	public function __construct( private CronReader $reader, private OwnerResolver $resolver, private RunLog $log, private MissedSchedule $missed ) {}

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
		$rest->route( '/missed', 'GET', 'manage_options', array( $this->missed, 'find' ) );
		$rest->route(
			'/missed/publish',
			'POST',
			'manage_options',
			array( $this, 'publish_missed' ),
			array(
				'ids' => array(
					'type'     => 'array',
					'required' => true,
					'minItems' => 1,
					'maxItems' => MissedSchedule::LIMIT,
					'items'    => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			)
		);
		$rest->route(
			'/log',
			'GET',
			'manage_options',
			array( $this, 'list_runs' ),
			array(
				'hook'     => array(
					'type'      => 'string',
					'maxLength' => 191,
				),
				'status'   => array(
					'type'    => 'string',
					'pattern' => '^[a-z_]{1,16}$',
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
	 * Publish the given missed posts (F7). Each id is checked again before it is published.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<int, array{id: int, result: string, reason: string}>
	 */
	public function publish_missed( WP_REST_Request $request ): array {
		return $this->missed->publish( (array) $request->get_param( 'ids' ) );
	}

	/**
	 * One page of the run log (F6), newest first. `available` is false when the table is missing,
	 * so the screen can say so and offer Repair (SPEC §8 F6).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{available: bool, total: int, page: int, per_page: int, pages: int, runs: array<int, array<string, mixed>>}
	 */
	public function list_runs( WP_REST_Request $request ): array {
		$page     = max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) );
		$per_page = (int) ( $request->get_param( 'per_page' ) ?? self::PER_PAGE );
		$result   = $this->log->query(
			array(
				'hook'   => (string) $request->get_param( 'hook' ),
				'status' => (string) $request->get_param( 'status' ),
			),
			$page,
			$per_page
		);
		$now      = time();
		return array(
			'available' => $this->log->table_exists(),
			'total'     => $result['total'],
			'page'      => $page,
			'per_page'  => $per_page,
			'pages'     => (int) ceil( $result['total'] / $per_page ),
			'runs'      => array_map( fn( array $row ): array => $this->present_run( $row, $now ), $result['rows'] ),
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
		$grace    = $this->overdue_grace();
		$matches  = array();

		foreach ( $this->reader->events() as $event ) {
			if ( '' !== $search && ! str_contains( strtolower( $event['hook'] ), $search ) ) {
				continue;
			}
			$event_owner     = $this->resolver->resolve( $event['hook'] );
			$event['owner']  = $event_owner;
			$event['status'] = $this->status( $event, $event_owner, $now, $grace );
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
	 * Status of one event. Paused wins: it is something the user chose.
	 *
	 * @param array<string, mixed>  $event Event.
	 * @param array<string, string> $owner Owner.
	 * @param int                   $now   Current time.
	 * @param int                   $grace Seconds past due before an event is overdue.
	 */
	private function status( array $event, array $owner, int $now, int $grace ): string {
		if ( $event['paused'] ) {
			return 'paused';
		}
		if ( 'orphaned' === $owner['type'] ) {
			return 'orphaned';
		}
		return $event['timestamp'] < $now - $grace ? 'overdue' : 'scheduled';
	}

	/**
	 * Seconds past due before an event counts as overdue. WP-Cron runs on page loads, so a
	 * healthy site always has events a little late; 10 minutes matches WP Crontrol (#39).
	 */
	private function overdue_grace(): int {
		return max( 0, (int) apply_filters( 'perfcron_overdue_grace', self::OVERDUE_GRACE ) );
	}

	/**
	 * Shape one log row for the screen: typed numbers, the start as a timestamp and in the site timezone.
	 *
	 * @param array<string, mixed> $row Row from the table (started_at is UTC).
	 * @param int                  $now Current time.
	 * @return array<string, mixed>
	 */
	private function present_run( array $row, int $now ): array {
		$started = (int) strtotime( $row['started_at'] . ' UTC' );
		return array(
			'id'                  => (int) $row['id'],
			'run_id'              => $row['run_id'],
			'hook'                => $row['hook'],
			'owner'               => $row['owner'],
			'started_at'          => $started,
			'started_at_local'    => wp_date( 'Y-m-d H:i:s T', $started ),
			/* translators: %s: time span such as "5 minutes". */
			'started_at_relative' => sprintf( __( '%s ago', 'performant-cron-manager' ), human_time_diff( $started, $now ) ),
			'duration_ms'         => (int) $row['duration_ms'],
			'peak_mem_kb'         => (int) $row['peak_mem_kb'],
			'status'              => $row['status'],
			'error'               => $row['error'],
			'context'             => $row['context'],
		);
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
