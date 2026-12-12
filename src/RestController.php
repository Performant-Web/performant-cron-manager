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
use WP_Error;
use WP_REST_Request;

/**
 * GET /events (F2), POST /diagnose (F4), GET /as/summary and POST /as/cleanup (F5), GET /log (F6).
 */
final class RestController {

	private const STATUSES = array( 'scheduled', 'overdue', 'paused', 'orphaned' );
	private const OWNERS   = array( 'plugin', 'theme', 'mu-plugin', 'core', 'unknown', 'orphaned' );

	// SPEC §10: the large fixture has 10,000 events; one page must stay cheap to build.
	private const PER_PAGE     = 50;
	private const MAX_PER_PAGE = 100;

	// Default clean-up age in days (SPEC §8 F5; Action Scheduler itself keeps 31).
	private const CLEANUP_DAYS = 7;


	/**
	 * Create the controller.
	 *
	 * @param CronReader             $reader   Cron array reader.
	 * @param OwnerResolver          $resolver Owner resolver.
	 * @param RunLog                 $log      Run log.
	 * @param ActionSchedulerAdapter $queue    Action Scheduler adapter.
	 */
	public function __construct( private CronReader $reader, private OwnerResolver $resolver, private RunLog $log, private ActionSchedulerAdapter $queue ) {}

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
		$rest->route( '/as/summary', 'GET', 'manage_options', array( $this->queue, 'summary' ) );
		$rest->route(
			'/as/cleanup',
			'POST',
			'manage_options',
			array( $this, 'cleanup_actions' ),
			array(
				'statuses'        => array(
					'type'        => 'array',
					'required'    => true,
					'minItems'    => 1,
					'uniqueItems' => true,
					'items'       => array(
						'type' => 'string',
						'enum' => ActionSchedulerAdapter::CLEANUP_STATUSES,
					),
				),
				'older_than_days' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'cutoff'          => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'dry_run'         => array( 'type' => 'boolean' ),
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
	 * One page of the run log (F6), newest first. `available` is false when the table is missing,
	 * so the screen can say so and offer Repair (SPEC §8 F6). A failed query on an existing table
	 * is an error: an empty page would wrongly say nothing has run.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{available: bool, total: int, page: int, per_page: int, pages: int, runs: array<int, array<string, mixed>>}|WP_Error
	 */
	public function list_runs( WP_REST_Request $request ): array|WP_Error {
		$page      = max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) );
		$per_page  = (int) ( $request->get_param( 'per_page' ) ?? self::PER_PAGE );
		$result    = $this->log->query(
			array(
				'hook'   => (string) $request->get_param( 'hook' ),
				'status' => (string) $request->get_param( 'status' ),
			),
			$page,
			$per_page
		);
		$available = null !== $result;
		if ( ! $available && $this->log->table_exists() ) {
			return new WP_Error( 'perfcron_log_query_failed', __( 'The run log could not be read.', 'performant-cron-manager' ), array( 'status' => 500 ) );
		}
		$result ??= array(
			'total' => 0,
			'rows'  => array(),
		);
		$now      = time();
		return array(
			'available' => $available,
			'total'     => $result['total'],
			'page'      => $page,
			'per_page'  => $per_page,
			'pages'     => (int) ceil( $result['total'] / $per_page ),
			'runs'      => array_map( fn( array $row ): array => $this->present_run( $row, $now ), $result['rows'] ),
		);
	}

	/**
	 * Action Scheduler clean-up (F5): one batch per call, so the browser calls again until
	 * `remaining` is 0 and stopping just means not calling again. The first call fixes `cutoff`;
	 * later calls send it back, so the set being deleted doesn't grow while it runs. `dry_run`
	 * only counts, for the confirmation step.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	public function cleanup_actions( WP_REST_Request $request ): array|WP_Error {
		if ( ! $this->queue->is_available() ) {
			return array( 'available' => false );
		}
		$statuses = (array) $request->get_param( 'statuses' );
		$days     = (int) ( $request->get_param( 'older_than_days' ) ?? self::CLEANUP_DAYS );
		$cutoff   = (int) ( $request->get_param( 'cutoff' ) ?? time() - $days * DAY_IN_SECONDS );
		$deleted  = 0;
		if ( ! $request->get_param( 'dry_run' ) ) {
			if ( $this->queue->is_locked() ) {
				return new WP_Error( 'perfcron_as_locked', __( 'Action Scheduler is running its queue right now. Wait a minute, then continue.', 'performant-cron-manager' ), array( 'status' => 409 ) );
			}
			$started = microtime( true );
			$deleted = $this->queue->cleanup_batch( $statuses, $cutoff );
			$this->log_cleanup( $started, $deleted );
		}
		return array(
			'available' => true,
			'deleted'   => $deleted,
			'remaining' => $this->queue->cleanup_count( $statuses, $cutoff ),
			'cutoff'    => $cutoff,
		);
	}

	/**
	 * One run-log row per clean-up batch: every write we make is logged (SPEC §6.1 spirit).
	 *
	 * @param float $started Start time.
	 * @param int   $deleted Actions deleted.
	 */
	private function log_cleanup( float $started, int $deleted ): void {
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => 'action_scheduler_cleanup',
				'started_at'  => gmdate( 'Y-m-d H:i:s', (int) $started ),
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
				'status'      => 'ok',
				/* translators: %d: number of Action Scheduler actions. */
				'error'       => sprintf( _n( 'Deleted %d action', 'Deleted %d actions', $deleted, 'performant-cron-manager' ), $deleted ),
				'context'     => 'as_cleanup',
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
		$search   = (string) $request->get_param( 'search' );
		$page     = max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) );
		$per_page = (int) ( $request->get_param( 'per_page' ) ?? self::PER_PAGE );
		$now      = time();
		$matches  = $this->reader->matching( $this->resolver, $now, $status, $owner, $search );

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
			'duration'            => $this->duration( (int) $row['duration_ms'] ),
			'peak_mem_kb'         => (int) $row['peak_mem_kb'],
			'peak_mem'            => $this->size( (int) $row['peak_mem_kb'] * KB_IN_BYTES ),
			'status'              => $row['status'],
			'error'               => $row['error'],
			'context'             => $row['context'],
		);
	}

	/**
	 * A duration in the site's number format: milliseconds under a second, then seconds to one decimal.
	 *
	 * @param int $ms Milliseconds.
	 */
	private function duration( int $ms ): string {
		if ( $ms < 1000 ) {
			/* translators: %s: a number of milliseconds. */
			return sprintf( __( '%s ms', 'performant-cron-manager' ), number_format_i18n( $ms ) );
		}
		/* translators: %s: a number of seconds, such as 1.5. */
		return sprintf( __( '%s s', 'performant-cron-manager' ), number_format_i18n( $ms / 1000, 1 ) );
	}

	/**
	 * A size through size_format(), with one decimal only for megabytes and up that aren't whole.
	 *
	 * @param int $bytes Bytes.
	 */
	private function size( int $bytes ): string {
		$decimals = ( $bytes >= MB_IN_BYTES && 0 !== $bytes % MB_IN_BYTES ) ? 1 : 0;
		return (string) size_format( $bytes, $decimals );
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
