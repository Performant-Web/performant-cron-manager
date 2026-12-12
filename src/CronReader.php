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

	/**
	 * Every status find() gives an event.
	 *
	 * @var string[]
	 */
	public const STATUSES = array( 'scheduled', 'overdue', 'paused', 'orphaned' );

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
	 * Events with their owner and status, filtered, soonest first. Shared by the REST route and WP-CLI.
	 *
	 * @param OwnerResolver         $owners  Owner resolver.
	 * @param array<string, string> $filters Optional `status`, `owner` (type) and `search` (hook substring, any case).
	 * @param int                   $now     Current Unix time.
	 * @return array<int, array<string, mixed>> Events as from events(), plus `owner` and `status`.
	 */
	public function find( OwnerResolver $owners, array $filters, int $now ): array {
		$status  = (string) ( $filters['status'] ?? '' );
		$owner   = (string) ( $filters['owner'] ?? '' );
		$search  = strtolower( trim( (string) ( $filters['search'] ?? '' ) ) );
		$matches = array();

		foreach ( $this->events() as $event ) {
			if ( '' !== $search && ! str_contains( strtolower( $event['hook'] ), $search ) ) {
				continue;
			}
			$event['owner']  = $owners->resolve( $event['hook'] );
			$event['status'] = self::status( $event['paused'], $event['owner']['type'], $event['timestamp'], $now );
			if ( ( '' !== $status && $status !== $event['status'] ) || ( '' !== $owner && $owner !== $event['owner']['type'] ) ) {
				continue;
			}
			$matches[] = $event;
		}
		return $matches;
	}

	/**
	 * Status of one event. Paused wins: it is something the user chose.
	 *
	 * @param bool   $paused     Whether the event is paused.
	 * @param string $owner_type Owner type from OwnerResolver.
	 * @param int    $timestamp  Next run.
	 * @param int    $now        Current Unix time.
	 */
	private static function status( bool $paused, string $owner_type, int $timestamp, int $now ): string {
		if ( $paused ) {
			return 'paused';
		}
		if ( 'orphaned' === $owner_type ) {
			return 'orphaned';
		}
		return $timestamp < $now ? 'overdue' : 'scheduled';
	}
}
