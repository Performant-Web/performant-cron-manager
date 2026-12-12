<?php
/**
 * The event list with owner and status (SPEC §8 F2, §9 #16), shared by the REST routes and `wp performant-cron events`.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Filters the cron array and shapes events for display. Never writes.
 */
final class EventListing {

	public const STATUSES = array( 'scheduled', 'overdue', 'paused', 'orphaned' );
	public const OWNERS   = array( 'plugin', 'theme', 'mu-plugin', 'core', 'unknown', 'orphaned' );

	/**
	 * Create the listing.
	 *
	 * @param CronReader    $reader   Cron array reader.
	 * @param OwnerResolver $resolver Owner resolver.
	 */
	public function __construct( private CronReader $reader, private OwnerResolver $resolver ) {}

	/**
	 * Every event that matches, soonest first, each with its owner and status. Nothing is presented yet.
	 *
	 * @param string $status Status to keep, or '' for any.
	 * @param string $owner  Owner type to keep, or '' for any.
	 * @param string $search Text the hook name must contain (case-insensitive), or ''.
	 * @param int    $now    Current Unix time.
	 * @return array<int, array<string, mixed>>
	 */
	public function matching( string $status, string $owner, string $search, int $now ): array {
		$search  = strtolower( trim( $search ) );
		$matches = array();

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

		return $matches;
	}

	/**
	 * Shape one event for display: times in the site timezone, plus a relative phrase.
	 *
	 * @param array<string, mixed> $event Event with owner and status, from matching().
	 * @param int                  $now   Current time.
	 * @return array<string, mixed>
	 */
	public function present( array $event, int $now ): array {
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
}
