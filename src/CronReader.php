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

	public const STATUSES = array( 'scheduled', 'overdue', 'paused', 'orphaned' );
	public const OWNERS   = array( 'plugin', 'theme', 'mu-plugin', 'core', 'unknown', 'orphaned' );

	/**
	 * Status of one event, shared by the screens and the CLI. Paused wins: it is something the user chose.
	 *
	 * @param array{paused: bool, timestamp: int} $event      Event from events().
	 * @param string                              $owner_type Owner type from OwnerResolver.
	 * @param int                                 $now        Current time.
	 */
	public static function status_of( array $event, string $owner_type, int $now ): string {
		if ( $event['paused'] ) {
			return 'paused';
		}
		if ( 'orphaned' === $owner_type ) {
			return 'orphaned';
		}
		return $event['timestamp'] < $now ? 'overdue' : 'scheduled';
	}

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
}
