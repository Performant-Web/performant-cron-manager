<?php
/**
 * The guide on performantweb.com for each detected problem (SPEC §8 F4, design-guidance #14).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

/**
 * The one map from check id to guide URL, and the "Learn more" link the screens print. Plain
 * links with no tracking parameters: clicking one is the user's choice, and nothing is sent
 * by the plugin (SPEC §6.6).
 */
final class Guides {

	public const BASE = 'https://performantweb.com/guides/';

	public const PAST_DUE = self::BASE . 'past-due-actions';

	// Checks without a guide yet get no link, rather than a guide that doesn't fit (decided on #200).
	private const BY_CHECK = array(
		'spawn'             => 'wp-cron-not-running',
		'last_tick'         => 'wp-cron-not-running',
		'alternate_wp_cron' => 'wp-cron-not-running',
		'disable_wp_cron'   => 'wordpress-cron-explained', // Both are fixed by a server cron, which that guide explains.
		'traffic'           => 'wordpress-cron-explained',
	);

	/**
	 * The guide for a check, or null when there is none.
	 *
	 * @param string $id Check id, such as spawn.
	 */
	public static function for_check( string $id ): ?string {
		return isset( self::BY_CHECK[ $id ] ) ? self::BASE . self::BY_CHECK[ $id ] : null;
	}

	/**
	 * A "Learn more" link as HTML, its accessible name naming what it is about.
	 *
	 * @param string $url   Guide URL.
	 * @param string $about The check or problem's label.
	 */
	public static function link( string $url, string $about ): string {
		return sprintf(
			'<a class="perfcron-learn-more" href="%1$s" aria-label="%2$s">%3$s</a>',
			esc_url( $url ),
			/* translators: %s: the check's label, such as "Spawn test". */
			esc_attr( sprintf( __( 'Learn more: %s', 'performant-cron-manager' ), $about ) ),
			esc_html__( 'Learn more', 'performant-cron-manager' )
		);
	}
}
