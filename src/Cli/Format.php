<?php
/**
 * Time formats shared by the WP-CLI commands (SPEC §9 #14).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Cli;

/**
 * The same phrases and site-timezone dates the Events screen shows, so CLI and screen agree.
 */
final class Format {

	/**
	 * A date in the site timezone, with its abbreviation.
	 *
	 * @param int $timestamp Unix time.
	 */
	public static function local( int $timestamp ): string {
		return (string) wp_date( 'Y-m-d H:i:s T', $timestamp );
	}

	/**
	 * "in 5 mins" or "5 mins ago".
	 *
	 * @param int $timestamp Unix time.
	 * @param int $now       Current Unix time.
	 */
	public static function relative( int $timestamp, int $now ): string {
		$distance = human_time_diff( $now, $timestamp );
		if ( $timestamp <= $now ) {
			/* translators: %s: time span such as "5 minutes". */
			return sprintf( __( '%s ago', 'performant-cron-manager' ), $distance );
		}
		/* translators: %s: time span such as "5 minutes". */
		return sprintf( __( 'in %s', 'performant-cron-manager' ), $distance );
	}
}
