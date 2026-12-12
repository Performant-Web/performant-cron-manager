<?php
/**
 * The status and owner labels for a cron event (SPEC §8 F2). The REST list and the CLI share them.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * One place for the status rules, so the screen and `wp performant-cron events` always agree.
 */
final class EventStatus {

	public const STATUSES = array( 'scheduled', 'overdue', 'paused', 'orphaned' );
	public const OWNERS   = array( 'plugin', 'theme', 'mu-plugin', 'core', 'unknown', 'orphaned' );

	/**
	 * Status of one event. Paused wins: it is something the user chose.
	 *
	 * @param array<string, mixed>  $event Event from CronReader.
	 * @param array<string, string> $owner Owner from OwnerResolver.
	 * @param int                   $now   Current time.
	 */
	public static function for_event( array $event, array $owner, int $now ): string {
		if ( $event['paused'] ) {
			return 'paused';
		}
		if ( 'orphaned' === $owner['type'] ) {
			return 'orphaned';
		}
		return $event['timestamp'] < $now ? 'overdue' : 'scheduled';
	}
}
