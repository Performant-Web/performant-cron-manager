<?php
/**
 * DISABLE_WP_CRON check (SPEC §8 F1, F4).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

/**
 * Turning WP-Cron off is fine while a server cron runs it; it is the cause when nothing does.
 */
final class DisableWpCronCheck implements Check {

	/**
	 * Create the check.
	 *
	 * @param bool $disabled    Whether DISABLE_WP_CRON is true.
	 * @param int  $last_tick   Last recorded cron run (Unix time), 0 if none.
	 * @param int  $now         Current Unix time.
	 * @param int  $stale_after Seconds without a run before cron counts as stopped.
	 */
	public function __construct( private bool $disabled, private int $last_tick, private int $now, private int $stale_after ) {}

	/**
	 * Run the check.
	 */
	public function run(): Result {
		$label = __( 'WP-Cron on page loads (DISABLE_WP_CRON)', 'performant-cron-manager' );
		if ( ! $this->disabled ) {
			return Result::pass( 'disable_wp_cron', $label, array( 'disabled' => false ) );
		}
		$details = array(
			'disabled'  => true,
			'last_tick' => $this->last_tick,
		);
		if ( $this->last_tick > 0 && $this->now - $this->last_tick <= $this->stale_after ) {
			return Result::pass( 'disable_wp_cron', $label, $details );
		}
		return Result::fail(
			'disable_wp_cron',
			$label,
			sprintf(
				/* translators: %s: time span such as "2 hours". */
				__( 'DISABLE_WP_CRON is set in wp-config.php, so page loads never start cron, and no server cron has run it in the last %s.', 'performant-cron-manager' ),
				human_time_diff( 0, $this->stale_after )
			),
			sprintf(
				/* translators: %s: a crontab line. */
				__( 'Set up a server cron that calls wp-cron.php (ask your host if you are unsure how): %s. Or remove DISABLE_WP_CRON from wp-config.php.', 'performant-cron-manager' ),
				ServerCron::line()
			),
			$details
		);
	}
}
