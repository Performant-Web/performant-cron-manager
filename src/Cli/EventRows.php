<?php
/**
 * The rows `wp performant-cron events` prints (SPEC §9 #14, §8 F2): the same events and statuses as the screen.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Cli;

use Performant\CronManager\CronReader;
use Performant\CronManager\EventStatus;
use Performant\CronManager\OwnerResolver;

/**
 * Filters and shapes events for the CLI. Read-only, like every other reader (SPEC §6.1).
 */
final class EventRows {

	/**
	 * Create the builder.
	 *
	 * @param CronReader    $reader Cron array reader.
	 * @param OwnerResolver $owners Owner resolver.
	 */
	public function __construct( private CronReader $reader, private OwnerResolver $owners ) {}

	/**
	 * Events soonest first, after the filters.
	 *
	 * @param array<string, string> $filters Keys: status and owner (exact, '' for any), search (hook text, case-insensitive).
	 * @param int                   $now     Current time.
	 * @return array<int, array<string, string>>
	 */
	public function rows( array $filters, int $now ): array {
		$search = strtolower( trim( $filters['search'] ?? '' ) );
		$rows   = array();

		foreach ( $this->reader->events() as $event ) {
			if ( '' !== $search && ! str_contains( strtolower( $event['hook'] ), $search ) ) {
				continue;
			}
			$owner  = $this->owners->resolve( $event['hook'] );
			$status = EventStatus::for_event( $event, $owner, $now );
			if ( $this->filtered_out( $filters, $status, $owner['type'] ) ) {
				continue;
			}
			$rows[] = $this->present( $event, $owner, $status, $now );
		}

		return $rows;
	}

	/**
	 * Whether a non-empty status or owner filter excludes this event.
	 *
	 * @param array<string, string> $filters Filters.
	 * @param string                $status  Event status.
	 * @param string                $type    Owner type.
	 */
	private function filtered_out( array $filters, string $status, string $type ): bool {
		$wanted_status = $filters['status'] ?? '';
		$wanted_owner  = $filters['owner'] ?? '';
		return ( '' !== $wanted_status && $wanted_status !== $status ) || ( '' !== $wanted_owner && $wanted_owner !== $type );
	}

	/**
	 * One row. Time columns follow `wp cron event list` (GMT, relative), so the two commands read alike.
	 *
	 * @param array<string, mixed>  $event  Event from CronReader.
	 * @param array<string, string> $owner  Owner.
	 * @param string                $status Status.
	 * @param int                   $now    Current time.
	 * @return array<string, string>
	 */
	private function present( array $event, array $owner, string $status, int $now ): array {
		$timestamp = (int) $event['timestamp'];
		$distance  = human_time_diff( $now, $timestamp );

		return array(
			'hook'              => (string) $event['hook'],
			'owner'             => $owner['label'],
			'owner_type'        => $owner['type'],
			'status'            => $status,
			'schedule'          => false === $event['schedule'] ? '' : (string) $event['schedule'],
			'recurrence'        => empty( $event['interval'] ) ? 'Non-repeating' : human_time_diff( 0, (int) $event['interval'] ),
			'next_run_gmt'      => gmdate( 'Y-m-d H:i:s', $timestamp ),
			/* translators: %s: time span such as "5 minutes". */
			'next_run_relative' => $timestamp < $now ? sprintf( __( '%s ago', 'performant-cron-manager' ), $distance ) : sprintf( __( 'in %s', 'performant-cron-manager' ), $distance ),
			'args'              => (string) wp_json_encode( $event['args'] ),
		);
	}
}
