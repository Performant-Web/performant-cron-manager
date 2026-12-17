<?php
/**
 * The input of "Add event", parsed and checked (SPEC §8 F10, §9 component 3).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use DateTimeImmutable;
use WP_Error;

/**
 * A valid event to add: hook, args, first run and recurrence. Never PHP code and never a URL:
 * WP Crontrol's code-running hooks are refused (SPEC §7, Must never 2).
 */
final class NewEvent {

	/**
	 * Hooks that, with WP Crontrol active, run PHP or fetch a URL taken from the arguments.
	 */
	private const CODE_HOOKS = array( 'crontrol_cron_job', 'crontrol_url_cron_job' );

	/**
	 * The log's `hook` column length.
	 */
	private const MAX_HOOK = 191;

	/**
	 * A checked event. Properties are public, not readonly: the plugin supports PHP 8.0.
	 *
	 * @param string       $hook      Hook name.
	 * @param array<mixed> $args      Arguments, passed positionally.
	 * @param int          $timestamp First run (Unix time).
	 * @param string       $schedule  A key of wp_get_schedules(), or '' for once.
	 */
	private function __construct(
		public string $hook,
		public array $args,
		public int $timestamp,
		public string $schedule
	) {}

	/**
	 * Parse POST /events/add's fields: hook, args (JSON text), first_run (site time), schedule.
	 *
	 * @param array<string, mixed> $input Request fields.
	 */
	public static function from_input( array $input ): self|WP_Error {
		$hook = trim( is_string( $input['hook'] ?? null ) ? $input['hook'] : '' );
		if ( '' === $hook || strlen( $hook ) > self::MAX_HOOK ) {
			return self::invalid( 'perfcron_invalid_hook', 'hook', __( 'Enter a hook name of 1 to 191 characters.', 'performant-cron-manager' ) );
		}
		if ( in_array( $hook, self::CODE_HOOKS, true ) ) {
			return self::invalid( 'perfcron_invalid_hook', 'hook', __( "Cron Manager doesn't add PHP or URL events.", 'performant-cron-manager' ) );
		}
		$args = self::args( is_string( $input['args'] ?? null ) ? trim( $input['args'] ) : '' );
		if ( null === $args ) {
			return self::invalid( 'perfcron_invalid_args', 'args', __( 'Enter the arguments as a JSON array, for example ["a", 2], or leave them empty.', 'performant-cron-manager' ) );
		}
		$timestamp = self::time( is_string( $input['first_run'] ?? null ) ? trim( $input['first_run'] ) : '' );
		if ( null === $timestamp ) {
			return self::invalid( 'perfcron_invalid_time', 'first_run', __( 'Enter the first run as YYYY-MM-DD HH:MM in site time, or leave it empty for now.', 'performant-cron-manager' ) );
		}
		$schedule = is_string( $input['schedule'] ?? null ) ? $input['schedule'] : '';
		if ( '' !== $schedule && ! isset( wp_get_schedules()[ $schedule ] ) ) {
			return self::invalid( 'perfcron_invalid_schedule', 'schedule', __( 'That schedule does not exist on this site.', 'performant-cron-manager' ) );
		}
		return new self( $hook, $args, $timestamp, $schedule );
	}

	/**
	 * "once at 2026-12-20 03:00" or "hourly from 2026-12-20 03:00", in site time, for the log.
	 */
	public function describe(): string {
		$when = wp_date( 'Y-m-d H:i', $this->timestamp );
		/* translators: %s: date and time. */
		$once = sprintf( __( 'once at %s', 'performant-cron-manager' ), $when );
		/* translators: 1: schedule name, 2: date and time. */
		return '' === $this->schedule ? $once : sprintf( __( '%1$s from %2$s', 'performant-cron-manager' ), $this->schedule, $when );
	}

	/**
	 * A JSON list, or null. Empty is none. Objects are refused: WordPress passes args positionally.
	 *
	 * @param string $json JSON text.
	 * @return array<mixed>|null
	 */
	private static function args( string $json ): ?array {
		if ( '' === $json ) {
			return array();
		}
		$args = json_decode( $json, true );
		return is_array( $args ) && array_values( $args ) === $args && '{' !== $json[0] ? $args : null;
	}

	/**
	 * `Y-m-d H:i` in the site's timezone as a Unix time; empty is now; anything else is null.
	 *
	 * @param string $text Site time.
	 */
	private static function time( string $text ): ?int {
		if ( '' === $text ) {
			return time();
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $text, wp_timezone() );
		// createFromFormat rolls "2026-13-01" over into the next year; a round trip catches it.
		return false !== $date && $date->format( 'Y-m-d H:i' ) === $text ? $date->getTimestamp() : null;
	}

	/**
	 * A 400 naming the field, so the form can show it beside that field.
	 *
	 * @param string $code    Error code.
	 * @param string $field   Field name.
	 * @param string $message What to fix.
	 */
	private static function invalid( string $code, string $field, string $message ): WP_Error {
		return new WP_Error(
			$code,
			$message,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}
}
