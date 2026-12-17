<?php
/**
 * The F10 rules for a custom schedule's name, label and interval (SPEC §8 F10, §9 component 17).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use WP_Error;

/**
 * Kept apart from CustomSchedules so that class stays under the file-size guideline (AGENTS.md).
 */
final class ScheduleRules {

	public const MIN_INTERVAL = 60;
	public const MAX_INTERVAL = 31536000;

	/**
	 * Why a new schedule is refused, or null when it is valid.
	 *
	 * The `D` modifier stops `$` matching before a final newline: without it "every_five\n" would pass
	 * and be stored with the newline in its name.
	 *
	 * @param string $name     Name.
	 * @param string $label    Sanitized label.
	 * @param mixed  $interval Interval.
	 */
	public static function invalid( string $name, string $label, mixed $interval ): ?WP_Error {
		if ( ! preg_match( '/^[a-z0-9_]{1,64}$/D', $name ) ) {
			$message = __( 'Name: use 1 to 64 lowercase letters, digits or underscores.', 'performant-cron-manager' );
		} elseif ( '' === $label || mb_strlen( $label ) > 100 ) {
			$message = __( 'Label: use 1 to 100 characters.', 'performant-cron-manager' );
		} elseif ( ! is_int( $interval ) && ! ( is_string( $interval ) && ctype_digit( $interval ) ) ) {
			$message = __( 'Interval: enter a whole number of seconds.', 'performant-cron-manager' );
		} elseif ( (int) $interval < self::MIN_INTERVAL || (int) $interval > self::MAX_INTERVAL ) {
			/* translators: 1: minimum seconds, 2: maximum seconds. */
			$message = sprintf( __( 'Interval: use %1$s to %2$s seconds (one minute to one year).', 'performant-cron-manager' ), number_format_i18n( self::MIN_INTERVAL ), number_format_i18n( self::MAX_INTERVAL ) );
		} else {
			return null;
		}
		return new WP_Error( 'perfcron_schedule_invalid', $message, array( 'status' => 400 ) );
	}
}
