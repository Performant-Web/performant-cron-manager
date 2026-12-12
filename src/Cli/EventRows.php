<?php
/**
 * The rows `wp performant-cron events` prints (SPEC §9 #14, §8 F2).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Cli;

use Performant\CronManager\CronReader;
use Performant\CronManager\OwnerResolver;

/**
 * One flat row per event, with owner and status, filtered like the Events screen.
 */
final class EventRows {

	/**
	 * Fields shown when --fields isn't given.
	 *
	 * @var string[]
	 */
	public const DEFAULT_FIELDS = array( 'hook', 'owner', 'status', 'next_run', 'next_run_relative', 'recurrence', 'args' );

	/**
	 * Create the row builder.
	 *
	 * @param CronReader    $reader Cron array reader.
	 * @param OwnerResolver $owners Owner resolver.
	 */
	public function __construct( private CronReader $reader, private OwnerResolver $owners ) {}

	/**
	 * Matching events, soonest first.
	 *
	 * @param string $status Only this status ('' for all).
	 * @param string $owner  Only this owner type ('' for all).
	 * @param string $search Only hooks containing this, case-insensitive ('' for all).
	 * @return array<int, array<string, mixed>>
	 */
	public function rows( string $status = '', string $owner = '', string $search = '' ): array {
		$now  = time();
		$rows = array();
		foreach ( $this->reader->matching( $this->owners, $now, $status, $owner, $search ) as $event ) {
			$rows[] = array(
				'hook'              => $event['hook'],
				'owner'             => $event['owner']['label'],
				'status'            => $event['status'],
				'next_run'          => Format::local( $event['timestamp'] ),
				'next_run_relative' => Format::relative( $event['timestamp'], $now ),
				// WP-CLI's own `wp cron event list` says "Non-repeating" too.
				'recurrence'        => false === $event['schedule'] ? 'Non-repeating' : $event['schedule'],
				'args'              => $event['args'],
				'owner_type'        => $event['owner']['type'],
				'owner_slug'        => $event['owner']['slug'],
				'timestamp'         => $event['timestamp'],
				'schedule'          => false === $event['schedule'] ? '' : $event['schedule'],
				'interval'          => $event['interval'],
				'key'               => $event['key'],
			);
		}
		return $rows;
	}
}
