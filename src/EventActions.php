<?php
/**
 * Add, edit, delete, pause/resume, all logged (SPEC §9 component 3). The only writer of the cron array.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Events are addressed by GET /events' key (`timestamp:hook:signature`), so the exact stored args
 * are used: any args shape deletes cleanly (P12). Each successful write logs one row; a failed one
 * returns an error and logs nothing. Pause lives in an option and never changes the cron array.
 *
 * @phpstan-type Event array{key: string, hook: string, args: array<mixed>, schedule: string|false, timestamp: int}
 */
final class EventActions {

	public const PAUSED_OPTION = 'perfcron_paused_hooks';

	/**
	 * Create the actions.
	 *
	 * @param RunLog        $log    Where each write is recorded.
	 * @param OwnerResolver $owners Who handles a hook, for the core confirmation and the log.
	 */
	public function __construct( private RunLog $log, private OwnerResolver $owners ) {}

	/**
	 * Register POST /events/add, /events/delete, /events/delete-many, /events/pause and /events/edit.
	 *
	 * @param Rest $rest REST base.
	 */
	public function add_to( Rest $rest ): void {
		$key       = array(
			'type'      => 'string',
			'required'  => true,
			'minLength' => 1,
		);
		$confirmed = array( 'type' => 'boolean' );
		$text      = array( 'type' => 'string' );
		$rest->route(
			'/events/add',
			'POST',
			'manage_options',
			fn( WP_REST_Request $r ) => $this->add_from( $r ),
			array(
				'hook'      => array( 'required' => true ) + $text,
				'args'      => $text,
				'first_run' => $text,
				'schedule'  => $text,
				'confirmed' => $confirmed,
			)
		);
		$rest->route(
			'/events/delete',
			'POST',
			'manage_options',
			fn( WP_REST_Request $r ) => $this->route( $r, fn( array $e ) => $this->remove( $e, 'admin' ) ),
			compact( 'key', 'confirmed' )
		);
		$rest->route(
			'/events/delete-many',
			'POST',
			'manage_options',
			fn( WP_REST_Request $r ) => $this->delete_many( (array) $r->get_param( 'keys' ), true === $r->get_param( 'confirmed' ) ),
			array(
				'keys'      => array(
					'type'        => 'array',
					'required'    => true,
					'minItems'    => 1,
					'maxItems'    => RestController::MAX_PER_PAGE,
					'uniqueItems' => true,
					'items'       => $key,
				),
				'confirmed' => $confirmed,
			)
		);
		$rest->route(
			'/events/pause',
			'POST',
			'manage_options',
			fn( WP_REST_Request $r ) => $this->route( $r, fn( array $e ) => $this->set_paused( $e, (bool) $r->get_param( 'paused' ), 'admin' ) ),
			compact( 'key', 'confirmed' ) + array(
				'paused' => array(
					'type'     => 'boolean',
					'required' => true,
				),
			)
		);
		$rest->route(
			'/events/edit',
			'POST',
			'manage_options',
			fn( WP_REST_Request $r ) => $this->route( $r, fn( array $e ) => $this->reschedule( $e, (string) $r->get_param( 'schedule' ), (int) $r->get_param( 'timestamp' ), 'admin' ) ),
			compact( 'key', 'confirmed' ) + array(
				'schedule'  => array(
					'type'     => 'string',
					'required' => true,
				),
				'timestamp' => array(
					'type'     => 'integer',
					'required' => true,
					'minimum'  => 1,
				),
			)
		);
	}

	/**
	 * POST /events/add: parse, then add; 201 on success.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	private function add_from( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$event  = NewEvent::from_input( $request->get_params() );
		$result = is_wp_error( $event ) ? $event : $this->add( $event, 'admin', true === $request->get_param( 'confirmed' ) );
		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 201 );
	}

	/**
	 * Schedule a new event. A hook nothing handles needs confirmation (F2's orphan rule); an
	 * event WordPress refuses (a duplicate within 10 minutes, a `pre_schedule_event` filter) writes nothing.
	 *
	 * @param NewEvent $event     Checked input.
	 * @param string   $context   Log context: admin or cli.
	 * @param bool     $confirmed Whether the user confirmed an orphaned hook.
	 * @return array<string, mixed>|WP_Error
	 */
	public function add( NewEvent $event, string $context, bool $confirmed ): array|WP_Error {
		if ( 'orphaned' === $this->owners->resolve( $event->hook )['type'] && ! $confirmed ) {
			return new WP_Error( 'perfcron_confirm_required', __( 'Nothing handles this event: no plugin or theme added a callback. It will do nothing when it runs unless a plugin adds one while cron runs.', 'performant-cron-manager' ), array( 'status' => 409 ) );
		}
		$added = $this->schedule( $event->timestamp, $event->schedule, $event->hook, $event->args );
		if ( true !== $added ) {
			$message = is_wp_error( $added ) ? $added->get_error_message() : __( 'WordPress refused to schedule this event.', 'performant-cron-manager' );
			return new WP_Error( 'perfcron_schedule_refused', $message, array( 'status' => 400 ) );
		}
		$this->record( $event->hook, 'added', $context, $event->describe() );
		return array(
			'status' => 'added',
			'key'    => $this->key( $event->timestamp, $event->hook, $event->args ),
		);
	}

	/**
	 * Find the event, ask for confirmation on core's, then run the action.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param callable        $action  Receives the event; returns the response data or WP_Error.
	 * @phpstan-param callable(Event): (array<string, mixed>|WP_Error) $action
	 * @return array<string, mixed>|WP_Error
	 */
	private function route( WP_REST_Request $request, callable $action ): array|WP_Error {
		$event = $this->find( (string) $request->get_param( 'key' ) );
		if ( is_wp_error( $event ) ) {
			return $event;
		}
		if ( 'core' === $this->owners->resolve( $event['hook'] )['type'] && true !== $request->get_param( 'confirmed' ) ) {
			return new WP_Error( 'perfcron_confirm_required', __( 'This event belongs to WordPress core. Confirm to change it.', 'performant-cron-manager' ), array( 'status' => 409 ) );
		}
		return $action( $event );
	}

	/**
	 * Delete the event with this key.
	 *
	 * @param string $key     Event key.
	 * @param string $context Log context: admin or cli.
	 * @return array<string, mixed>|WP_Error
	 */
	public function delete( string $key, string $context ): array|WP_Error {
		$event = $this->find( $key );
		return is_wp_error( $event ) ? $event : $this->remove( $event, $context );
	}

	/**
	 * Bulk delete (F10, #340): each key goes through delete(), as one Delete does. Core's events need
	 * `confirmed`; without it nothing is deleted and the 409 names their hooks. There is no
	 * all-or-nothing: each delete is its own write, so a stale key fails and the others still go.
	 *
	 * @param array<mixed> $keys      Event keys, checked unique by the route.
	 * @param bool         $confirmed Whether the user confirmed deleting core's events.
	 * @return array{deleted: list<string>, failed: list<array{key: string, code: string, message: string}>}|WP_Error
	 */
	public function delete_many( array $keys, bool $confirmed ): array|WP_Error {
		$keys = array_map( 'strval', $keys );
		$core = array();
		foreach ( $keys as $key ) {
			$event = $this->find( $key );
			if ( ! is_wp_error( $event ) && 'core' === $this->owners->resolve( $event['hook'] )['type'] ) {
				$core[] = $event['hook'];
			}
		}
		if ( $core && ! $confirmed ) {
			/* translators: %d: number of events. */
			$message = sprintf( _n( '%d of these events belongs to WordPress core. Confirm to delete them.', '%d of these events belong to WordPress core. Confirm to delete them.', count( $core ), 'performant-cron-manager' ), count( $core ) );
			$data    = array(
				'status' => 409,
				'core'   => $core,
			);
			return new WP_Error( 'perfcron_confirm_required', $message, $data );
		}
		$done = array(
			'deleted' => array(),
			'failed'  => array(),
		);
		foreach ( $keys as $key ) {
			$result = $this->delete( $key, 'admin' );
			if ( is_wp_error( $result ) ) {
				$done['failed'][] = array(
					'key'     => $key,
					'code'    => (string) $result->get_error_code(),
					'message' => $result->get_error_message(),
				);
			} else {
				$done['deleted'][] = $key;
			}
		}
		return $done;
	}

	/**
	 * Pause or resume the event with this key.
	 *
	 * @param string $key     Event key.
	 * @param bool   $paused  Pause (true) or resume (false).
	 * @param string $context Log context: admin or cli.
	 * @return true|WP_Error
	 */
	public function pause( string $key, bool $paused, string $context ): bool|WP_Error {
		$event  = $this->find( $key );
		$result = is_wp_error( $event ) ? $event : $this->set_paused( $event, $paused, $context );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Change the recurrence and next run of the event with this key. Hook and args never change.
	 *
	 * @param string $key       Event key.
	 * @param string $schedule  A schedule from wp_get_schedules(), or '' for non-repeating.
	 * @param int    $timestamp Next run (Unix time).
	 * @param string $context   Log context: admin or cli.
	 * @return array<string, mixed>|WP_Error
	 */
	public function edit( string $key, string $schedule, int $timestamp, string $context ): array|WP_Error {
		$event = $this->find( $key );
		return is_wp_error( $event ) ? $event : $this->reschedule( $event, $schedule, $timestamp, $context );
	}

	/**
	 * Look up a key in the cron array. A hook name may itself contain colons. When the exact
	 * timestamp misses, WordPress has moved a repeating event after a skipped run (#457): the same
	 * hook and args at another time is the event, but only if exactly one such slot exists.
	 *
	 * @param string $key `timestamp:hook:signature`.
	 * @return Event|WP_Error The event under its current key.
	 */
	private function find( string $key ): array|WP_Error {
		$first = strpos( $key, ':' );
		$last  = strrpos( $key, ':' );
		if ( false === $first || $first === $last || ! ctype_digit( substr( $key, 0, $first ) ) ) {
			return $this->not_found();
		}
		$cron      = (array) _get_cron_array();
		$timestamp = (int) substr( $key, 0, $first );
		$hook      = substr( $key, $first + 1, $last - $first - 1 );
		$signature = substr( $key, $last + 1 );
		$event     = $this->event_at( $cron, $timestamp, $hook, $signature );
		if ( null !== $event ) {
			return $event;
		}
		$moved = array();
		foreach ( $cron as $time => $hooks ) {
			if ( isset( $hooks[ $hook ][ $signature ] ) ) {
				$moved[] = (int) $time;
			}
		}
		$only = $this->event_at( $cron, $moved[0] ?? 0, $hook, $signature );
		return 1 === count( $moved ) && null !== $only ? $only : $this->not_found();
	}

	/**
	 * The event in one slot of the cron array, under the key it has there.
	 *
	 * @param array<mixed> $cron      The cron array.
	 * @param int          $timestamp Run time.
	 * @param string       $hook      Hook.
	 * @param string       $signature Args signature.
	 * @return Event|null
	 */
	private function event_at( array $cron, int $timestamp, string $hook, string $signature ): ?array {
		$event = $cron[ $timestamp ][ $hook ][ $signature ] ?? null;
		if ( ! is_array( $event ) ) {
			return null;
		}
		return array(
			'key'       => $this->key( $timestamp, $hook, (array) $event['args'] ),
			'hook'      => $hook,
			'args'      => $event['args'],
			'schedule'  => ! empty( $event['schedule'] ) ? (string) $event['schedule'] : false,
			'timestamp' => $timestamp,
		);
	}

	/**
	 * The 404 every action answers with when no single event matches the key.
	 */
	private function not_found(): WP_Error {
		return new WP_Error( 'perfcron_event_not_found', __( 'This event is no longer scheduled. Reload the list.', 'performant-cron-manager' ), array( 'status' => 404 ) );
	}

	/**
	 * Unschedule exactly this event; forget its pause if no other event shares it.
	 *
	 * @param array  $event Event.
	 * @phpstan-param Event $event
	 * @param string $context Log context.
	 * @return array<string, mixed>|WP_Error
	 */
	private function remove( array $event, string $context ): array|WP_Error {
		$done = wp_unschedule_event( $event['timestamp'], $event['hook'], $event['args'], true ); // @phpstan-ignore argument.type
		if ( true !== $done ) {
			return $this->write_failed( $done );
		}
		$pause_key = CronReader::pause_key( $event['hook'], $event['args'] );
		if ( false === wp_next_scheduled( $event['hook'], $event['args'] ) ) { // @phpstan-ignore argument.type
			$this->store_paused( $pause_key, false );
		}
		$this->record( $event['hook'], 'deleted', $context );
		return array(
			'status' => 'deleted',
			'key'    => $event['key'],
		);
	}

	/**
	 * Add or remove the event's pause key. Recurring events only: wp-cron.php unschedules a single
	 * event before running it, so pausing one would lose it (decided on #51).
	 *
	 * @param array  $event Event.
	 * @phpstan-param Event $event
	 * @param bool   $paused  Pause or resume.
	 * @param string $context Log context.
	 * @return array<string, mixed>|WP_Error
	 */
	private function set_paused( array $event, bool $paused, string $context ): array|WP_Error {
		if ( $paused && false === $event['schedule'] ) {
			return new WP_Error( 'perfcron_pause_single', __( 'Only repeating events can be paused. Delete this event or run it now instead.', 'performant-cron-manager' ), array( 'status' => 400 ) );
		}
		if ( $this->store_paused( CronReader::pause_key( $event['hook'], $event['args'] ), $paused ) ) {
			$this->record( $event['hook'], $paused ? 'paused' : 'resumed', $context );
		}
		return array(
			'status' => $paused ? 'paused' : 'resumed',
			'key'    => $event['key'],
		);
	}

	/**
	 * Move the event to a new schedule and next run, with the same hook and args. If the new
	 * one can't be scheduled, the old one is put back so the event is never lost.
	 *
	 * @param array  $event Event.
	 * @phpstan-param Event $event
	 * @param string $schedule  Schedule name, or '' for non-repeating.
	 * @param int    $timestamp Next run.
	 * @param string $context   Log context.
	 * @return array<string, mixed>|WP_Error
	 */
	private function reschedule( array $event, string $schedule, int $timestamp, string $context ): array|WP_Error {
		if ( '' !== $schedule && ! isset( wp_get_schedules()[ $schedule ] ) ) {
			$data = array(
				'status' => 400,
				'field'  => 'schedule',
			);
			return new WP_Error( 'perfcron_invalid_param', __( 'That schedule does not exist on this site.', 'performant-cron-manager' ), $data );
		}
		$pause_key = CronReader::pause_key( $event['hook'], $event['args'] );
		if ( '' === $schedule && in_array( $pause_key, (array) get_option( self::PAUSED_OPTION, array() ), true ) ) {
			return new WP_Error( 'perfcron_pause_single', __( 'A paused event must keep repeating. Resume it first.', 'performant-cron-manager' ), array( 'status' => 400 ) );
		}
		$removed = wp_unschedule_event( $event['timestamp'], $event['hook'], $event['args'], true ); // @phpstan-ignore argument.type
		if ( true !== $removed ) {
			return $this->write_failed( $removed );
		}
		$added = $this->schedule( $timestamp, $schedule, $event['hook'], $event['args'] );
		if ( true !== $added ) {
			$this->schedule( $event['timestamp'], (string) $event['schedule'], $event['hook'], $event['args'] );
			return $this->write_failed( $added );
		}
		$this->record( $event['hook'], 'edited', $context, $this->describe( (string) $event['schedule'], $event['timestamp'] ) . ' → ' . $this->describe( $schedule, $timestamp ) );
		return array(
			'status' => 'edited',
			'key'    => $this->key( $timestamp, $event['hook'], $event['args'] ),
		);
	}

	/**
	 * GET /events' key: `timestamp:hook:signature`.
	 *
	 * @param int          $timestamp Run time.
	 * @param string       $hook      Hook.
	 * @param array<mixed> $args      Args.
	 */
	private function key( int $timestamp, string $hook, array $args ): string {
		return $timestamp . ':' . $hook . ':' . md5( serialize( $args ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- WordPress's own event signature.
	}

	/**
	 * Schedule one event, repeating or not.
	 *
	 * @param int          $timestamp Next run.
	 * @param string       $schedule  Schedule name, or '' for non-repeating.
	 * @param string       $hook      Hook.
	 * @param array<mixed> $args      Args.
	 * @return bool|WP_Error
	 */
	private function schedule( int $timestamp, string $schedule, string $hook, array $args ): bool|WP_Error {
		return '' === $schedule
			? wp_schedule_single_event( $timestamp, $hook, $args, true ) // @phpstan-ignore argument.type
			: wp_schedule_event( $timestamp, $schedule, $hook, $args, true ); // @phpstan-ignore argument.type
	}

	/**
	 * Add or remove a pause key. True when the option changed.
	 *
	 * @param string $pause_key Hook + args hash.
	 * @param bool   $paused    Add (true) or remove (false).
	 */
	private function store_paused( string $pause_key, bool $paused ): bool {
		$keys = array_values( array_filter( (array) get_option( self::PAUSED_OPTION, array() ), 'is_string' ) );
		if ( in_array( $pause_key, $keys, true ) === $paused ) {
			return false;
		}
		$keys = $paused ? array_merge( $keys, array( $pause_key ) ) : array_values( array_diff( $keys, array( $pause_key ) ) );
		// Read only in cron requests and on our screens, so it isn't autoloaded (SPEC §9 Data).
		return update_option( self::PAUSED_OPTION, $keys, false );
	}

	/**
	 * "hourly, 2026-12-12 15:00 UTC" for the log's old → new note.
	 *
	 * @param string $schedule  Schedule name, or '' for non-repeating.
	 * @param int    $timestamp Next run.
	 */
	private function describe( string $schedule, int $timestamp ): string {
		return ( '' === $schedule ? __( 'Non-repeating', 'performant-cron-manager' ) : $schedule ) . ', ' . gmdate( 'Y-m-d H:i', $timestamp ) . ' UTC';
	}

	/**
	 * A failed write as a REST error.
	 *
	 * @param mixed $result What WordPress returned.
	 */
	private function write_failed( mixed $result ): WP_Error {
		$detail = is_wp_error( $result ) ? $result->get_error_message() : '';
		return new WP_Error( 'perfcron_write_failed', trim( __( 'WordPress could not save the change.', 'performant-cron-manager' ) . ' ' . $detail ), array( 'status' => 500 ) );
	}

	/**
	 * Log one write: no duration, the owner as for runs.
	 *
	 * @param string      $hook   Hook.
	 * @param string      $status added, deleted, edited, paused or resumed.
	 * @param string      $context admin or cli.
	 * @param string|null $note   Old → new for edits; the recurrence and first run for adds.
	 */
	private function record( string $hook, string $status, string $context, ?string $note = null ): void {
		$owner = $this->owners->resolve( $hook );
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => substr( $hook, 0, 191 ),
				'owner'       => substr( '' === $owner['slug'] ? $owner['type'] : $owner['slug'], 0, 191 ),
				'started_at'  => gmdate( 'Y-m-d H:i:s' ),
				'duration_ms' => 0,
				'peak_mem_kb' => 0,
				'status'      => $status,
				'error'       => $note,
				'context'     => $context,
			)
		);
	}
}
