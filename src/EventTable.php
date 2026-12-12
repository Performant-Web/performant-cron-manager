<?php
/**
 * The events list with owner and status, shared by the REST route and WP-CLI (SPEC §8 F2, §9 #6, #14).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Filters the cron array and shapes events for display. Read-only.
 */
final class EventTable {

	public const STATUSES = array( 'scheduled', 'overdue', 'paused', 'orphaned' );
	public const OWNERS   = array( 'plugin', 'theme', 'mu-plugin', 'core', 'unknown', 'orphaned' );

	/**
	 * Create the table.
	 *
	 * @param CronReader    $reader   Cron array reader.
	 * @param OwnerResolver $resolver Owner resolver.
	 */
	public function __construct( private CronReader $reader, private OwnerResolver $resolver ) {}

	/**
	 * Every event that matches, soonest first, each with its owner and status. '' means no filter.
	 *
	 * @param string $status One of STATUSES, or ''.
	 * @param string $owner  One of OWNERS (the owner type), or ''.
	 * @param string $search Text the hook name must contain, any case.
	 * @param int    $now    Current time.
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
	 * Shape one matched event for display: times in the site timezone, plus a relative phrase.
	 *
	 * @param array<string, mixed> $event Event from matching().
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
	 * Paused wins: it is something the user chose. Then orphaned, then overdue by the clock.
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
