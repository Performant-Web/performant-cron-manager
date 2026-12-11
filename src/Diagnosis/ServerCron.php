<?php
/**
 * The server cron line that several fixes recommend (SPEC §8 F4).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

/**
 * Builds the crontab line for this site.
 */
final class ServerCron {

	/**
	 * A crontab line that calls this site's wp-cron.php every 5 minutes.
	 */
	public static function line(): string {
		return '*/5 * * * * wget -q -O - ' . site_url( 'wp-cron.php?doing_wp_cron' ) . ' >/dev/null 2>&1';
	}
}
