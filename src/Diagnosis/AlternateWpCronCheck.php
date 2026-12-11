<?php
/**
 * ALTERNATE_WP_CRON check (SPEC §8 F4).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

/**
 * ALTERNATE_WP_CRON runs cron by redirecting visitors. It works, but it is usually a workaround for a blocked loopback.
 */
final class AlternateWpCronCheck implements Check {

	/**
	 * Create the check.
	 *
	 * @param bool $enabled Whether ALTERNATE_WP_CRON is true.
	 */
	public function __construct( private bool $enabled ) {}

	/**
	 * Run the check.
	 */
	public function run(): Result {
		$label = __( 'Alternate cron (ALTERNATE_WP_CRON)', 'performant-cron-manager' );
		if ( ! $this->enabled ) {
			return Result::pass( 'alternate_wp_cron', $label, array( 'enabled' => false ) );
		}
		return Result::warn(
			'alternate_wp_cron',
			$label,
			__( 'ALTERNATE_WP_CRON is set in wp-config.php: cron runs by redirecting visitors, which adds a redirect to page loads. Sites usually turn it on because the site can\'t call itself.', 'performant-cron-manager' ),
			sprintf(
				/* translators: %s: a crontab line. */
				__( 'Check the loopback test below. Once the site can call itself, or a server cron runs wp-cron.php (%s), remove ALTERNATE_WP_CRON from wp-config.php.', 'performant-cron-manager' ),
				ServerCron::line()
			),
			array( 'enabled' => true )
		);
	}
}
