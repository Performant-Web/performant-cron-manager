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
	 * Matching events, soonest first, one row at a time, so a large cron array is never held twice (#228).
	 *
	 * @param string $status Only this status ('' for all).
	 * @param string $owner  Only this owner type ('' for all).
	 * @param string $search Only hooks containing this, case-insensitive ('' for all).
	 * @return \Generator<int, array<string, mixed>, void, void>
	 */
	public function rows( string $status = '', string $owner = '', string $search = '' ): \Generator {
		$now = time();
		foreach ( $this->reader->each( $this->owners, $now, $status, $owner, $search ) as $event ) {
			yield array(
				'hook'              => $event['hook'],
				'owner'             => $event['owner']['label'],
				'also'              => implode( '; ', $event['owner']['also'] ),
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
	}

	/**
	 * How many events match, without building their rows (`--format=count`).
	 *
	 * @param string $status Only this status ('' for all).
	 * @param string $owner  Only this owner type ('' for all).
	 * @param string $search Only hooks containing this, case-insensitive ('' for all).
	 */
	public function count( string $status = '', string $owner = '', string $search = '' ): int {
		return iterator_count( $this->reader->each( $this->owners, time(), $status, $owner, $search ) );
	}
}
