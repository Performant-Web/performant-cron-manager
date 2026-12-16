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

	// Owner types the Events filter can narrow to one owner of (#233), in the select's order.
	public const OWNER_TYPES = array( 'plugin', 'theme', 'mu-plugin' );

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
	 * @param string        $owner  Only this owner: a type, or `<type>:<slug>` for one plugin or theme ('' for all).
	 * @param string        $search Only events whose hook or owner label contains this, case-insensitive ('' for all).
	 * @return array<int, array{key: string, hook: string, args: array<int|string, mixed>, schedule: string|false, interval: int|null, timestamp: int, paused: bool, owner: array{type: string, slug: string, label: string, also: list<string>}, status: string}>
	 */
	public function matching( OwnerResolver $owners, int $now, string $status = '', string $owner = '', string $search = '' ): array {
		return iterator_to_array( $this->each( $owners, $now, $status, $owner, $search ), false );
	}

	/**
	 * The events matching() returns, one at a time: the caller never holds a second copy of the
	 * list, which a large site's WP-CLI run can't afford (#228).
	 *
	 * @param OwnerResolver $owners Owner resolver.
	 * @param int           $now    Current Unix time.
	 * @param string        $status Only this status ('' for all).
	 * @param string        $owner  Only this owner: a type, or `<type>:<slug>` ('' for all).
	 * @param string        $search Only events whose hook or owner label contains this ('' for all).
	 * @return \Generator<int, array{key: string, hook: string, args: array<int|string, mixed>, schedule: string|false, interval: int|null, timestamp: int, paused: bool, owner: array{type: string, slug: string, label: string, also: list<string>}, status: string}, void, void>
	 */
	public function each( OwnerResolver $owners, int $now, string $status = '', string $owner = '', string $search = '' ): \Generator {
		$grace  = self::overdue_grace();
		$search = strtolower( trim( $search ) );
		foreach ( $this->events() as $event ) {
			$event['owner']  = $owners->resolve( $event['hook'] );
			$event['status'] = self::status( $event['paused'], $event['owner']['type'], $event['timestamp'], $now, $grace );
			if ( self::matches( $event, $status, $owner, $search ) ) {
				yield $event;
			}
		}
	}

	/**
	 * Every event with its owner and status, soonest first, unfiltered.
	 *
	 * @param OwnerResolver $owners Owner resolver.
	 * @param int           $now    Current Unix time.
	 * @return array<int, array{key: string, hook: string, args: array<int|string, mixed>, schedule: string|false, interval: int|null, timestamp: int, paused: bool, owner: array{type: string, slug: string, label: string, also: list<string>}, status: string}>
	 */
	public function described( OwnerResolver $owners, int $now ): array {
		$grace  = self::overdue_grace();
		$events = $this->events();
		foreach ( $events as $i => $event ) {
			$owner                  = $owners->resolve( $event['hook'] );
			$events[ $i ]['owner']  = $owner;
			$events[ $i ]['status'] = self::status( $event['paused'], $owner['type'], $event['timestamp'], $now, $grace );
		}
		return $events;
	}

	/**
	 * The events from described() that match every filter given (see matching()).
	 *
	 * @template T of array{hook: string, owner: array{type: string, slug: string, label: string, also: list<string>}, status: string}
	 * @param array<int, T> $events Events with owner and status.
	 * @param string        $status Only this status ('' for all).
	 * @param string        $owner  Only this owner type, or `<type>:<slug>` ('' for all).
	 * @param string        $search Only hooks or owner labels containing this ('' for all).
	 * @return array<int, T>
	 */
	public static function filter( array $events, string $status = '', string $owner = '', string $search = '' ): array {
		$search = strtolower( trim( $search ) );
		return array_values( array_filter( $events, static fn( array $event ) => self::matches( $event, $status, $owner, $search ) ) );
	}

	/**
	 * Whether one event matches every filter given; $search is already trimmed and lowercased.
	 *
	 * @param array{hook: string, owner: array{type: string, slug: string, label: string, also: list<string>}, status: string} $event  Event with owner and status.
	 * @param string                                                                                                           $status Status filter.
	 * @param string                                                                                                           $owner  Owner filter.
	 * @param string                                                                                                           $search Search, lowercased.
	 */
	private static function matches( array $event, string $status, string $owner, string $search ): bool {
		if ( '' !== $search && ! str_contains( strtolower( $event['hook'] ), $search ) && ! str_contains( strtolower( $event['owner']['label'] ), $search ) ) {
			return false;
		}
		return ( '' === $status || $status === $event['status'] ) && ( '' === $owner || self::owned_by( $event['owner'], $owner ) );
	}

	/**
	 * Each plugin, theme and mu-plugin that owns events, with its count, for the owner filter (#233).
	 * Sorted by type, then label.
	 *
	 * @param array<int, array{owner: array{type: string, slug: string, label: string, also: list<string>}}> $events Events from described().
	 * @return list<array{value: string, type: string, label: string, count: int}>
	 */
	public static function owners( array $events ): array {
		$owners = array();
		foreach ( $events as $event ) {
			$owner = $event['owner'];
			if ( '' === $owner['slug'] || ! in_array( $owner['type'], self::OWNER_TYPES, true ) ) {
				continue;
			}
			$value = $owner['type'] . ':' . $owner['slug'];
			if ( ! isset( $owners[ $value ] ) ) {
				$owners[ $value ] = array(
					'value' => $value,
					'type'  => $owner['type'],
					'label' => $owner['label'],
					'count' => 0,
				);
			}
			++$owners[ $value ]['count'];
		}
		$owners = array_values( $owners );
		usort(
			$owners,
			static fn( array $a, array $b ) => array( array_search( $a['type'], self::OWNER_TYPES, true ), strtolower( $a['label'] ) ) <=> array( array_search( $b['type'], self::OWNER_TYPES, true ), strtolower( $b['label'] ) )
		);
		return $owners;
	}

	/**
	 * Whether an owner matches a filter value: its type, or `<type>:<slug>`.
	 *
	 * @param array{type: string, slug: string} $owner  Owner from OwnerResolver.
	 * @param string                            $filter Filter value.
	 */
	private static function owned_by( array $owner, string $filter ): bool {
		return str_contains( $filter, ':' ) ? $filter === $owner['type'] . ':' . $owner['slug'] : $filter === $owner['type'];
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
