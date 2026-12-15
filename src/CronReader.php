<?php
/**
 * Reads the WP-Cron array (SPEC §9 component 1). Read-only: writes go through EventActions.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Normalises the cron array into a flat, sorted list of events.
 */
final class CronReader {

	// Default for the perfcron_overdue_grace filter, in seconds.
	private const OVERDUE_GRACE = 600;

	/**
	 * Key used in perfcron_paused_hooks for one event (hook + args hash, SPEC §9).
	 *
	 * The hash is WordPress's own event signature, md5( serialize( $args ) ), so keys count:
	 * two events WordPress treats as different never share a pause key.
	 *
	 * @param string                   $hook Hook name.
	 * @param array<int|string, mixed> $args Event arguments, exactly as stored.
	 */
	public static function pause_key( string $hook, array $args ): string {
		return $hook . ':' . md5( serialize( $args ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- matches the signature WordPress stores (wp-includes/cron.php).
	}

	/**
	 * Every event, soonest first. Malformed entries are skipped, never fatal.
	 *
	 * @return array<int, array{key: string, hook: string, args: array<int|string, mixed>, schedule: string|false, interval: int|null, timestamp: int, paused: bool}>
	 */
	public function events(): array {
		// WordPress documents a tidy shape, but the option can hold anything after a bad write.
		/**
		 * Untyped on purpose.
		 *
		 * @var array<mixed, mixed> $cron
		 */
		$cron   = (array) _get_cron_array();
		$paused = (array) get_option( 'perfcron_paused_hooks', array() );
		$events = array();

		foreach ( $cron as $timestamp => $hooks ) {
			if ( ! is_int( $timestamp ) || ! is_array( $hooks ) ) {
				continue; // The "version" entry, or junk.
			}
			foreach ( $hooks as $hook => $entries ) {
				foreach ( is_array( $entries ) ? $entries : array() as $signature => $event ) {
					if ( ! is_array( $event ) ) {
						continue;
					}
					// Kept exactly as stored: WordPress passes args on as given, keys included.
					$args     = isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array();
					$events[] = array(
						'key'       => $timestamp . ':' . $hook . ':' . $signature,
						'hook'      => (string) $hook,
						'args'      => $args,
						'schedule'  => ! empty( $event['schedule'] ) ? (string) $event['schedule'] : false,
						'interval'  => isset( $event['interval'] ) ? (int) $event['interval'] : null,
						'timestamp' => $timestamp,
						'paused'    => in_array( self::pause_key( (string) $hook, $args ), $paused, true ),
					);
				}
			}
		}

		usort( $events, static fn( array $a, array $b ) => $a['timestamp'] <=> $b['timestamp'] );
		return $events;
	}

	/**
	 * Every event with its owner and status, soonest first, filtered. Shared by the screen and the CLI.
	 *
	 * @param OwnerResolver $owners Owner resolver.
	 * @param int           $now    Current Unix time.
	 * @param string        $status Only this status ('' for all).
	 * @param string        $owner  Only this owner type ('' for all).
	 * @param string        $search Only hooks containing this, case-insensitive ('' for all).
	 * @return array<int, array{key: string, hook: string, args: array<int|string, mixed>, schedule: string|false, interval: int|null, timestamp: int, paused: bool, owner: array{type: string, slug: string, label: string, also: list<string>}, status: string}>
	 */
	public function matching( OwnerResolver $owners, int $now, string $status = '', string $owner = '', string $search = '' ): array {
		$search  = strtolower( trim( $search ) );
		$grace   = self::overdue_grace();
		$matches = array();
		foreach ( $this->events() as $event ) {
			if ( '' !== $search && ! str_contains( strtolower( $event['hook'] ), $search ) ) {
				continue;
			}
			$event['owner']  = $owners->resolve( $event['hook'] );
			$event['status'] = self::status( $event['paused'], $event['owner']['type'], $event['timestamp'], $now, $grace );
			if ( ( '' !== $status && $status !== $event['status'] ) || ( '' !== $owner && $owner !== $event['owner']['type'] ) ) {
				continue;
			}
			$matches[] = $event;
		}
		return $matches;
	}

	/**
	 * Status of one event: paused, orphaned, overdue or scheduled. Paused wins: it is something the user chose.
	 *
	 * @param bool   $paused     Whether the event is paused.
	 * @param string $owner_type Owner type from OwnerResolver.
	 * @param int    $timestamp  Next run.
	 * @param int    $now        Current Unix time.
	 * @param int    $grace      Seconds past due before an event is overdue.
	 */
	private static function status( bool $paused, string $owner_type, int $timestamp, int $now, int $grace ): string {
		if ( $paused ) {
			return 'paused';
		}
		if ( 'orphaned' === $owner_type ) {
			return 'orphaned';
		}
		return $timestamp < $now - $grace ? 'overdue' : 'scheduled';
	}

	/**
	 * Seconds past due before an event counts as overdue. WP-Cron runs on page loads, so a
	 * healthy site always has events a little late; 10 minutes matches WP Crontrol (#39).
	 */
	public static function overdue_grace(): int {
		return max( 0, (int) apply_filters( 'perfcron_overdue_grace', self::OVERDUE_GRACE ) );
	}
}
