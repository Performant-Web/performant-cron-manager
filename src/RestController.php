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
use WP_REST_Response;

/**
 * GET /events (F2), POST /diagnose (F4), GET /as/summary, GET /as/actions and POST /as/cleanup (F5),
 * GET /log and POST /log/repair (F6), POST /alerts/test (F8).
 */
final class RestController {

	public const STATUSES = array( 'scheduled', 'overdue', 'paused', 'orphaned' );
	public const OWNERS   = array( 'plugin', 'theme', 'mu-plugin', 'core', 'unknown', 'orphaned' );

	// SPEC §10: the large fixture has 10,000 events; one page must stay cheap to build.
	private const PER_PAGE    = 50;
	public const MAX_PER_PAGE = 100; // Also bulk delete's limit (#340).

	// GET /as/actions lists (F5).
	private const AS_LISTS = array( 'past-due', 'failed' );

	// Default clean-up age in days (SPEC §8 F5; Action Scheduler itself keeps 31).
	private const CLEANUP_DAYS = 7;

	/**
	 * Create the controller.
	 *
	 * @param CronReader             $reader   Cron array reader.
	 * @param OwnerResolver          $resolver Owner resolver.
	 * @param RunLog                 $log      Run log.
	 * @param ActionSchedulerAdapter $queue    Action Scheduler adapter.
	 * @param StoppedAlert           $alert    The cron-stopped alert.
	 */
	public function __construct( private CronReader $reader, private OwnerResolver $resolver, private RunLog $log, private ActionSchedulerAdapter $queue, private StoppedAlert $alert ) {}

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
				'status' => array(
					'type' => 'string',
					'enum' => self::STATUSES,
				),
				'owner'  => array(
					'type'    => 'string',
					// A type, or one plugin, theme or mu-plugin as `<type>:<slug>` (#233).
					'pattern' => '^(?:' . implode( '|', self::OWNERS ) . '|(?:' . implode( '|', CronReader::OWNER_TYPES ) . '):[^:/\\\\]+)$',
				),
				'search' => array( 'type' => 'string' ),
			) + self::paging()
		);
		$rest->route( '/diagnose', 'POST', 'manage_options', array( $this, 'diagnose' ) );
		$rest->route( '/as/summary', 'GET', 'manage_options', array( $this->queue, 'summary' ) );
		$rest->route( '/alerts/test', 'POST', 'manage_options', array( $this->alert, 'send_test' ) );
		$rest->route(
			'/as/actions',
			'GET',
			'manage_options',
			array( $this, 'list_actions' ),
			array(
				'status' => array(
					'type'     => 'string',
					'enum'     => self::AS_LISTS,
					'required' => true,
				),
				'group'  => array(
					'type'      => 'string',
					'maxLength' => 255,
				),
				'hook'   => array(
					'type'      => 'string',
					'maxLength' => 191,
				),
			) + self::paging()
		);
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
				'hook'   => array(
					'type'      => 'string',
					'maxLength' => 191,
				),
				'status' => array(
					'type'    => 'string',
					'pattern' => '^[a-z_]{1,16}$',
				),
			) + self::paging()
		);
		$rest->route( '/log/repair', 'POST', 'manage_options', array( $this, 'repair_log' ) );
	}

	/**
	 * The `page` and `per_page` schemas every list route shares.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function paging(): array {
		return array(
			'page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => self::MAX_PER_PAGE,
			),
		);
	}

	/**
	 * One page of Action Scheduler's past-due or failed actions (F5), filtered by exact group and
	 * hook. Without Action Scheduler, `available` is false and the list is empty, as /as/summary does.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{available: bool, total: int, page: int, per_page: int, pages: int, rows: array<int, array<string, mixed>>}
	 */
	public function list_actions( WP_REST_Request $request ): array {
		$args      = ActionSchedulerAdapter::list_args( $request->get_params() );
		$available = $this->queue->is_available();
		$result    = array(
			'total' => 0,
			'rows'  => array(),
		);
		if ( $available ) {
			$result = 'failed' === $request->get_param( 'status' ) ? $this->queue->failed( $args ) : $this->queue->past_due( $args );
		}
		$now = time();
		return array(
			'available' => $available,
			'total'     => $result['total'],
			'page'      => $args['page'],
			'per_page'  => $args['per_page'],
			'pages'     => (int) ceil( $result['total'] / $args['per_page'] ),
			'rows'      => array_map( fn( array $row ): array => $this->present_action( $row, $now ), $result['rows'] ),
		);
	}

	/**
	 * Add the scheduled time in the site timezone and as a relative phrase (empty when unscheduled).
	 *
	 * @param array<string, mixed> $row Adapter row.
	 * @param int                  $now Current time.
	 * @return array<string, mixed>
	 */
	private function present_action( array $row, int $now ): array {
		$scheduled = $row['scheduled'];
		$distance  = null === $scheduled ? '' : human_time_diff( $scheduled, $now );
		return $row + array(
			'scheduled_local'    => null === $scheduled ? '' : wp_date( 'Y-m-d H:i:s T', $scheduled ),
			/* translators: %s: time span such as "5 minutes". */
			'scheduled_relative' => null === $scheduled ? '' : ( $scheduled <= $now ? sprintf( __( '%s ago', 'performant-cron-manager' ), $distance ) : sprintf( __( 'in %s', 'performant-cron-manager' ), $distance ) ),
		);
	}

	/**
	 * Create the run-log table again when it is missing (F6 Repair). dbDelta keeps an existing
	 * table and its rows, so a second click is harmless.
	 *
	 * @return array{available: true}|WP_Error
	 */
	public function repair_log(): array|WP_Error {
		if ( ! $this->log->create_table() ) {
			return new WP_Error( 'perfcron_log_repair_failed', __( 'The run log table could not be created. Check that the database user can create tables.', 'performant-cron-manager' ), array( 'status' => 500 ) );
		}
		return array( 'available' => true );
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
		$owners   = $this->resolver->stored_labels( array_map( 'strval', array_column( $result['rows'], 'owner' ) ) );
		return array(
			'available' => $available,
			'total'     => $result['total'],
			'page'      => $page,
			'per_page'  => $per_page,
			'pages'     => (int) ceil( $result['total'] / $per_page ),
			'runs'      => array_map( fn( array $row ): array => $this->present_run( $row, $now, $owners ), $result['rows'] ),
		);
	}

	/**
	 * Action Scheduler clean-up (F5): one batch per call, so the browser calls again until
	 * `remaining` is 0 and stopping just means not calling again. The first call fixes `cutoff`;
	 * later calls send it back, so the set being deleted doesn't grow while it runs. `dry_run`
	 * only counts, for the confirmation step. A sent `cutoff` is clamped to at least one day ago,
	 * the floor `older_than_days` has, so a client can't reach newer actions through it.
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
		$cutoff   = min( (int) ( $request->get_param( 'cutoff' ) ?? time() - $days * DAY_IN_SECONDS ), time() - DAY_IN_SECONDS );
		$deleted  = 0;
		if ( ! $request->get_param( 'dry_run' ) ) {
			if ( $this->queue->is_locked() ) {
				return new WP_Error( 'perfcron_as_locked', __( 'Action Scheduler is running its queue right now. Wait a minute, then continue.', 'performant-cron-manager' ), array( 'status' => 409 ) );
			}
			$started = microtime( true );
			$deleted = $this->queue->cleanup_batch( $statuses, $cutoff );
			$this->log_cleanup( $started );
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
	 * `error` stays null: a row with it set reads as a failure on the Log tab and in Copy
	 * diagnostics. The run log has no message column, so the count is in the response only.
	 *
	 * @param float $started Start time.
	 */
	private function log_cleanup( float $started ): void {
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => 'action_scheduler_cleanup',
				'started_at'  => gmdate( 'Y-m-d H:i:s', (int) $started ),
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
				'status'      => 'ok',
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
	 * The totals are also sent as WordPress's own X-WP-Total and X-WP-TotalPages headers.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function list_events( WP_REST_Request $request ): WP_REST_Response {
		$status   = (string) $request->get_param( 'status' );
		$owner    = (string) $request->get_param( 'owner' );
		$search   = (string) $request->get_param( 'search' );
		$page     = max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) );
		$per_page = (int) ( $request->get_param( 'per_page' ) ?? self::PER_PAGE );
		$now      = time();
		$all      = $this->reader->described( $this->resolver, $now );
		$matches  = CronReader::filter( $all, $status, $owner, $search );

		// Only the requested page is formatted: dates and relative phrases are the costly part.
		$slice = array_slice( $matches, ( $page - 1 ) * $per_page, $per_page );
		$last  = $this->log->last_runs( array_column( $slice, 'hook' ) ); // One query for the page (#234).
		$rows  = array();
		foreach ( $slice as $event ) {
			$rows[] = $this->present( $event, $now ) + array( 'last_run' => $last[ $event['hook'] ] ?? null );
		}

		$total    = count( $matches );
		$pages    = (int) ceil( $total / $per_page );
		$response = new WP_REST_Response(
			array(
				'total'    => $total,
				'page'     => $page,
				'per_page' => $per_page,
				'pages'    => $pages,
				'events'   => $rows,
				'owners'   => array_map(
					static fn( array $owner ) => array(
						'value' => $owner['value'],
						'label' => $owner['label'],
						'count' => $owner['count'],
					),
					CronReader::owners( $all )
				),
			)
		);
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) $pages );
		return $response;
	}

	/**
	 * Shape one log row for the screen: typed numbers, the start as a timestamp and in the site
	 * timezone, and labels for the owner and for what ran it (#230).
	 *
	 * @param array<string, mixed>  $row    Row from the table (started_at is UTC).
	 * @param int                   $now    Current time.
	 * @param array<string, string> $owners Owner labels by stored owner.
	 * @return array<string, mixed>
	 */
	private function present_run( array $row, int $now, array $owners ): array {
		$started = (int) strtotime( $row['started_at'] . ' UTC' );
		return array(
			'id'                  => (int) $row['id'],
			'run_id'              => $row['run_id'],
			'hook'                => $row['hook'],
			'owner'               => $row['owner'],
			'owner_label'         => $owners[ (string) $row['owner'] ] ?? (string) $row['owner'],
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
			'context_label'       => LogScreen::context_label( (string) $row['context'] ),
		) + $this->activity( $row );
	}

	/**
	 * A run's five activity counts (null for a row from before v0.2) and the sentence for them (F14).
	 *
	 * @param array<string, mixed> $row Log row.
	 * @return array<string, int|string|null>
	 */
	private function activity( array $row ): array {
		$keys   = array( 'http_count', 'http_failed', 'mail_count', 'mail_failed', 'query_count' );
		$counts = array();
		foreach ( $keys as $key ) {
			$counts[ $key ] = isset( $row[ $key ] ) ? (int) $row[ $key ] : null;
		}
		$whole = array_filter( $counts, static fn( ?int $n ): bool => null !== $n );
		return $counts + array( 'activity' => count( $whole ) === count( $keys ) ? $this->activity_sentence( $whole ) : null );
	}

	/**
	 * "3 HTTP requests (1 failed), 2 emails, 41 queries"; all zeros read as nothing counted.
	 *
	 * @param array<string, int> $c The five counts.
	 */
	private function activity_sentence( array $c ): string {
		if ( 0 === array_sum( $c ) ) {
			return __( 'No HTTP requests, emails or queries counted', 'performant-cron-manager' );
		}
		/* translators: %s: number of HTTP requests. */
		$http = sprintf( _n( '%s HTTP request', '%s HTTP requests', $c['http_count'], 'performant-cron-manager' ), number_format_i18n( $c['http_count'] ) );
		/* translators: %s: number of emails. */
		$mail = sprintf( _n( '%s email', '%s emails', $c['mail_count'], 'performant-cron-manager' ), number_format_i18n( $c['mail_count'] ) );
		/* translators: %s: number of database queries. */
		$sql = sprintf( _n( '%s query', '%s queries', $c['query_count'], 'performant-cron-manager' ), number_format_i18n( $c['query_count'] ) );
		return implode( ', ', array( $http . $this->failed( $c['http_failed'] ), $mail . $this->failed( $c['mail_failed'] ), $sql ) );
	}

	/**
	 * " (1 failed)" when something failed, else nothing.
	 *
	 * @param int $failed Failed count.
	 */
	private function failed( int $failed ): string {
		/* translators: %s: number that failed. */
		return $failed > 0 ? ' ' . sprintf( __( '(%s failed)', 'performant-cron-manager' ), number_format_i18n( $failed ) ) : '';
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
