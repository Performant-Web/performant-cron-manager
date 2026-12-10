<?php
/**
 * REST routes for the screens (SPEC §9 component 13). Routes are added as their flows ship.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Rest\Rest;
use WP_REST_Request;

/**
 * GET /events (F2).
 */
final class RestController {

	private const STATUSES = array( 'scheduled', 'overdue', 'paused', 'orphaned' );
	private const OWNERS   = array( 'plugin', 'theme', 'mu-plugin', 'core', 'unknown', 'orphaned' );

	/**
	 * Create the controller.
	 *
	 * @param CronReader    $reader   Cron array reader.
	 * @param OwnerResolver $resolver Owner resolver.
	 */
	public function __construct( private CronReader $reader, private OwnerResolver $resolver ) {}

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
					'type' => 'string',
					'enum' => self::OWNERS,
				),
				'search' => array( 'type' => 'string' ),
			)
		);
	}

	/**
	 * List events with owner and status, filtered.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{total: int, events: array<int, array<string, mixed>>}
	 */
	public function list_events( WP_REST_Request $request ): array {
		$status = (string) $request->get_param( 'status' );
		$owner  = (string) $request->get_param( 'owner' );
		$search = strtolower( trim( (string) $request->get_param( 'search' ) ) );
		$now    = time();
		$rows   = array();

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
			$rows[] = $this->present( $event, $now );
		}

		return array(
			'total'  => count( $rows ),
			'events' => $rows,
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
