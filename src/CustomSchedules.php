<?php
/**
 * Custom schedules: stored in `perfcron_schedules`, registered on `cron_schedules`, added and removed
 * with the F10 rules (SPEC §8 F10, §9 component 17).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Rest\Rest;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The option is autoloaded because `cron_schedules` can fire on any request; reading it costs no query (SPEC §10).
 * Ours never replace a schedule another plugin or WordPress defines: theirs wins.
 */
final class CustomSchedules {

	public const OPTION       = 'perfcron_schedules';
	public const MIN_INTERVAL = 60;
	public const MAX_INTERVAL = 31536000;

	private const CORE      = array( 'hourly', 'twicedaily', 'daily', 'weekly' );
	private const MAX_NAMED = 20;

	/**
	 * Set while others() reads the schedules without ours. Static: every instance's filter must step aside.
	 *
	 * @var bool
	 */
	private static bool $muted = false;

	/**
	 * Register ours on `cron_schedules`.
	 */
	public function hook(): void {
		add_filter( 'cron_schedules', array( $this, 'register' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- validated: at least 60 seconds.
	}

	/**
	 * Register GET /schedules, POST /schedules and POST /schedules/delete.
	 *
	 * @param Rest $rest REST base.
	 */
	public function add_to( Rest $rest ): void {
		$name = array(
			'type'     => 'string',
			'required' => true,
		);
		$rest->route( '/schedules', 'GET', 'manage_options', fn() => array( 'schedules' => $this->all() ) );
		$rest->route(
			'/schedules',
			'POST',
			'manage_options',
			fn( WP_REST_Request $r ) => $this->created( $this->add( (string) $r->get_param( 'name' ), (string) $r->get_param( 'label' ), $r->get_param( 'interval' ) ) ),
			array(
				'name'     => $name,
				'label'    => array(
					'type'     => 'string',
					'required' => true,
				),
				'interval' => array(
					'type'     => array( 'integer', 'string' ),
					'required' => true,
				),
			)
		);
		$rest->route(
			'/schedules/delete',
			'POST',
			'manage_options',
			fn( WP_REST_Request $r ) => $this->remove( (string) $r->get_param( 'name' ) ),
			compact( 'name' )
		);
	}

	/**
	 * `cron_schedules`: add ours, never over a name that is already there.
	 *
	 * @param mixed $schedules Schedules so far.
	 * @return array<string, mixed>
	 */
	public function register( $schedules ): array {
		$schedules = is_array( $schedules ) ? $schedules : array();
		if ( self::$muted ) {
			return $schedules;
		}
		foreach ( $this->stored() as $name => $schedule ) {
			if ( ! isset( $schedules[ $name ] ) ) {
				$schedules[ $name ] = array(
					'interval' => $schedule['interval'],
					'display'  => $schedule['label'],
				);
			}
		}
		return $schedules;
	}

	/**
	 * Add a schedule.
	 *
	 * @param string $name     Name: lowercase letters, digits and underscores.
	 * @param string $label    Label shown in lists.
	 * @param mixed  $interval Seconds between runs.
	 * @return array{name: string, label: string, interval: int}|WP_Error
	 */
	public function add( string $name, string $label, mixed $interval ): array|WP_Error {
		$label = sanitize_text_field( $label );
		$error = $this->invalid( $name, $label, $interval );
		if ( $error ) {
			return $error;
		}
		$stored = $this->stored();
		if ( isset( $stored[ $name ] ) || isset( $this->others()[ $name ] ) ) {
			/* translators: %s: schedule name. */
			return new WP_Error( 'perfcron_schedule_exists', sprintf( __( 'WordPress or another plugin already has a schedule called %s.', 'performant-cron-manager' ), $name ), array( 'status' => 409 ) );
		}
		$interval        = (int) $interval;
		$stored[ $name ] = compact( 'label', 'interval' );
		update_option( self::OPTION, $stored, true );
		return compact( 'name', 'label', 'interval' );
	}

	/**
	 * Remove one of our schedules, unless events still use it.
	 *
	 * @param string $name Schedule name.
	 * @return array{deleted: string}|WP_Error
	 */
	public function remove( string $name ): array|WP_Error {
		$stored = $this->stored();
		if ( ! isset( $stored[ $name ] ) ) {
			/* translators: %s: schedule name. */
			return new WP_Error( 'perfcron_schedule_not_found', sprintf( __( 'Cron Manager has no schedule called %s.', 'performant-cron-manager' ), $name ), array( 'status' => 404 ) );
		}
		$events = $this->events_using( $name );
		if ( $events ) {
			return $this->in_use( $stored[ $name ]['label'], $events );
		}
		unset( $stored[ $name ] );
		update_option( self::OPTION, $stored, true );
		return array( 'deleted' => $name );
	}

	/**
	 * Every schedule WordPress knows, ours included, sorted by interval then name.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		$counts = $this->usage();
		$others = $this->others();
		$rows   = array();
		foreach ( wp_get_schedules() as $name => $schedule ) {
			$rows[ $name ] = array(
				'name'     => (string) $name,
				'label'    => (string) $schedule['display'],
				'interval' => (int) $schedule['interval'],
				'source'   => $this->source( (string) $name, $others ),
				'in_use'   => $counts[ $name ] ?? 0,
			);
		}
		foreach ( $this->stored() as $name => $schedule ) {
			if ( isset( $others[ $name ] ) ) {
				$rows[ $name . ' (ours)' ] = array(
					'name'     => $name,
					'label'    => $schedule['label'],
					'interval' => $schedule['interval'],
					'source'   => 'ours',
					'in_use'   => 0,
					/* translators: %s: schedule name. */
					'note'     => sprintf( __( 'Not registered: %s is also defined by another plugin', 'performant-cron-manager' ), $name ),
				);
			}
		}
		usort( $rows, static fn( array $a, array $b ): int => array( $a['interval'], $a['name'] ) <=> array( $b['interval'], $b['name'] ) );
		return $rows;
	}

	/**
	 * Where a registered schedule comes from.
	 *
	 * @param string                   $name   Schedule name.
	 * @param array<int|string, mixed> $others Schedules without ours.
	 */
	private function source( string $name, array $others ): string {
		if ( ! isset( $others[ $name ] ) ) {
			return 'ours';
		}
		return in_array( $name, self::CORE, true ) ? 'core' : 'other';
	}

	/**
	 * Why a new schedule is refused, or null when it is valid.
	 *
	 * @param string $name     Name.
	 * @param string $label    Sanitized label.
	 * @param mixed  $interval Interval.
	 */
	private function invalid( string $name, string $label, mixed $interval ): ?WP_Error {
		if ( ! preg_match( '/^[a-z0-9_]{1,64}$/', $name ) ) {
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

	/**
	 * The 409 for a schedule events still use: up to 20 of them, and how many in all.
	 *
	 * @param string                                            $label  Schedule label.
	 * @param array<int, array{hook: string, next_run: string}> $events Events on the schedule.
	 */
	private function in_use( string $label, array $events ): WP_Error {
		$shown = array_slice( $events, 0, self::MAX_NAMED );
		$hooks = implode( ', ', array_unique( array_column( $shown, 'hook' ) ) );
		/* translators: 1: schedule label, 2: comma-separated hook names. */
		$message = sprintf( __( 'These events still use %1$s: %2$s. Delete them or change their recurrence first.', 'performant-cron-manager' ), $label, $hooks );
		return new WP_Error(
			'perfcron_schedule_in_use',
			$message,
			array(
				'status' => 409,
				'events' => $shown,
				'total'  => count( $events ),
			)
		);
	}

	/**
	 * Events on a schedule, from one pass over the cron array.
	 *
	 * @param string $name Schedule name.
	 * @return array<int, array{hook: string, next_run: string}>
	 */
	private function events_using( string $name ): array {
		$events = array();
		$this->each_event(
			static function ( int $timestamp, string $hook, string $schedule ) use ( $name, &$events ): void {
				if ( $schedule === $name ) {
					$events[] = array(
						'hook'     => $hook,
						'next_run' => (string) wp_date( 'Y-m-d H:i:s', $timestamp ),
					);
				}
			}
		);
		return $events;
	}

	/**
	 * How many events use each schedule, from one pass over the cron array.
	 *
	 * @return array<string, int>
	 */
	private function usage(): array {
		$counts = array();
		$this->each_event(
			static function ( int $timestamp, string $hook, string $schedule ) use ( &$counts ): void {
				$counts[ $schedule ] = ( $counts[ $schedule ] ?? 0 ) + 1;
			}
		);
		return $counts;
	}

	/**
	 * Call back once per recurring event in the cron array.
	 *
	 * @param callable $callback fn( int $timestamp, string $hook, string $schedule ): void.
	 */
	private function each_event( callable $callback ): void {
		foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
			foreach ( (array) $hooks as $hook => $events ) {
				foreach ( (array) $events as $event ) {
					if ( ! empty( $event['schedule'] ) ) {
						$callback( (int) $timestamp, (string) $hook, (string) $event['schedule'] );
					}
				}
			}
		}
	}

	/**
	 * Our stored schedules, dropping any entry that isn't well formed.
	 *
	 * @return array<string, array{label: string, interval: int}>
	 */
	private function stored(): array {
		$stored = get_option( self::OPTION, array() );
		$valid  = array();
		foreach ( is_array( $stored ) ? $stored : array() as $name => $schedule ) {
			if ( is_array( $schedule ) && isset( $schedule['label'], $schedule['interval'] ) ) {
				$valid[ (string) $name ] = array(
					'label'    => (string) $schedule['label'],
					'interval' => (int) $schedule['interval'],
				);
			}
		}
		return $valid;
	}

	/**
	 * The schedules WordPress and other plugins define, without ours.
	 *
	 * @return array<int|string, mixed>
	 */
	private function others(): array {
		self::$muted = true;
		try {
			return wp_get_schedules();
		} finally {
			self::$muted = false;
		}
	}

	/**
	 * A 201 for a schedule just added; an error as it is.
	 *
	 * @param array<string, mixed>|WP_Error $result Result of add().
	 */
	private function created( array|WP_Error $result ): WP_REST_Response|WP_Error {
		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 201 );
	}
}
