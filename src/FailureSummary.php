<?php
/**
 * F12 free daily summary of failed events (SPEC §8 F12, §9).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\RunLog\RunLog;
use WP_Error;

/**
 * Once a day, one plain-text email listing the hooks whose runs failed since the last summary.
 * No failures, no email. The event always runs and returns at once when the setting is off, so
 * switching it needs no rescheduling; a day missed while cron was stopped runs on the first tick after.
 *
 * @phpstan-type State array{window_end: int, last: array{at: int, sent: bool, error: string}}
 */
final class FailureSummary {

	public const HOOK         = 'perfcron_failure_summary';
	public const STATE_OPTION = 'perfcron_summary_state';
	public const MAX_HOOKS    = 20;

	/**
	 * Create the summary.
	 *
	 * @param RunLog        $log    The run log it reads, and where a failed send is logged.
	 * @param OwnerResolver $owners Labels for the stored owners.
	 */
	public function __construct( private RunLog $log, private OwnerResolver $owners ) {}

	/**
	 * Register the event handler, the reset when the setting is switched on, and the schedule on admin loads.
	 */
	public function hook(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'update_option_perfcron_settings', array( $this, 'settings_changed' ), 10, 2 );
		if ( is_admin() ) {
			add_action( 'admin_init', array( $this, 'schedule' ) );
		}
	}

	/**
	 * Schedule the daily event unless it is already scheduled (reads the autoloaded cron option only).
	 */
	public function schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/**
	 * Switched on: forget the old window, so the first summary covers the last 24 hours, not the time it was off.
	 *
	 * @param mixed $old_value Old settings.
	 * @param mixed $value     New settings.
	 */
	public function settings_changed( $old_value, $value ): void {
		if ( empty( $old_value['failure_summary'] ) && ! empty( $value['failure_summary'] ) ) {
			delete_option( self::STATE_OPTION );
		}
	}

	/**
	 * The daily event: send the summary when the setting is on and runs failed since the last one.
	 *
	 * @param int|null $now Current time (tests).
	 */
	public function run( $now = null ): void {
		if ( ! Plugin::settings()->get( 'failure_summary' ) ) {
			return;
		}
		$now   = is_int( $now ) ? $now : time();
		$state = $this->state();
		$since = $state['window_end'] > 0 ? $state['window_end'] : $now - DAY_IN_SECONDS;
		$found = $this->log->failed_hooks_since( $since, $now, self::MAX_HOOKS, array( self::HOOK ) );
		if ( null === $found ) {
			return; // The table is missing: the Overview says so, and tomorrow's run tries again.
		}
		if ( 0 === $found['total_hooks'] ) {
			$this->save( $now, $now, false, '' );
			return;
		}
		$error = $this->mail( $this->subject( $found['total_hooks'] ), $this->body( $since, $found ) );
		// A failed send keeps the window, so the next summary covers both days.
		$this->save( null === $error ? $now : $state['window_end'], $now, null === $error, (string) $error );
	}

	/**
	 * The stored state in a known shape.
	 *
	 * @return State
	 */
	public function state(): array {
		$stored = get_option( self::STATE_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$last   = isset( $stored['last'] ) && is_array( $stored['last'] ) ? $stored['last'] : array();
		return array(
			'window_end' => (int) ( $stored['window_end'] ?? 0 ),
			'last'       => array(
				'at'    => (int) ( $last['at'] ?? 0 ),
				'sent'  => (bool) ( $last['sent'] ?? false ),
				'error' => (string) ( $last['error'] ?? '' ),
			),
		);
	}

	/**
	 * Store the state in one write (not autoloaded: only this event reads it).
	 *
	 * @param int    $window_end Where the next summary starts.
	 * @param int    $at         When this run happened.
	 * @param bool   $sent       Whether it sent an email.
	 * @param string $error      The mail error, or empty.
	 */
	private function save( int $window_end, int $at, bool $sent, string $error ): void {
		update_option(
			self::STATE_OPTION,
			array(
				'window_end' => $window_end,
				'last'       => array(
					'at'    => $at,
					'sent'  => $sent,
					'error' => $error,
				),
			),
			false
		);
	}

	/**
	 * Send the email to F8's address. Null when sent, else the mail error, logged in the run log (context `alert`).
	 *
	 * @param string $subject Subject.
	 * @param string $body    Body.
	 */
	private function mail( string $subject, string $body ): ?string {
		$error   = '';
		$capture = static function ( WP_Error $e ) use ( &$error ): void {
			$error = $e->get_error_message();
		};
		add_action( 'wp_mail_failed', $capture );
		$sent = wp_mail( StoppedAlert::recipient(), $subject, $body );
		remove_action( 'wp_mail_failed', $capture );
		if ( $sent ) {
			return null;
		}
		$this->log->record(
			array(
				'run_id'     => bin2hex( random_bytes( 8 ) ),
				'hook'       => self::HOOK,
				'owner'      => 'performant-cron-manager',
				'started_at' => gmdate( 'Y-m-d H:i:s' ),
				'status'     => 'failed',
				/* translators: %s: the mail error, or empty. */
				'error'      => trim( sprintf( __( 'The daily summary email could not be sent. %s', 'performant-cron-manager' ), $error ) ),
				'context'    => 'alert',
			)
		);
		return $error;
	}

	/**
	 * The subject: the site name, then how many hooks failed.
	 *
	 * @param int $hooks Hooks that failed.
	 */
	private function subject( int $hooks ): string {
		$site = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		/* translators: 1: site name, 2: number of scheduled events. */
		return sprintf( _n( '[%1$s] %2$d scheduled event failed', '[%1$s] %2$d scheduled events failed', $hooks, 'performant-cron-manager' ), $site, $hooks );
	}

	/**
	 * The body: one block per hook, the count of the rest, the Log tab link and how to turn it off.
	 *
	 * @param int                                                                                                                                $since Window start.
	 * @param array{total_hooks: int, hooks: array<int, array{hook: string, count: int, last_at: int, owner: string, error_first_line: string}>} $found The failed hooks.
	 */
	private function body( int $since, array $found ): string {
		$labels = $this->owners->stored_labels( array_column( $found['hooks'], 'owner' ) );
		/* translators: %s: date and time. */
		$lines = array( sprintf( __( 'These scheduled events failed since %s:', 'performant-cron-manager' ), $this->date( $since ) ) );
		foreach ( $found['hooks'] as $hook ) {
			$owner   = $labels[ $hook['owner'] ] ?? '';
			$lines[] = '';
			$lines[] = '' !== $owner ? sprintf( '%1$s (%2$s)', $hook['hook'], $owner ) : $hook['hook'];
			/* translators: 1: number of failures, 2: date and time. */
			$lines[] = sprintf( _n( 'Failed %1$d time, last at %2$s:', 'Failed %1$d times, last at %2$s:', $hook['count'], 'performant-cron-manager' ), $hook['count'], $this->date( $hook['last_at'] ) );
			$lines[] = '' !== $hook['error_first_line'] ? $hook['error_first_line'] : __( '(no error message)', 'performant-cron-manager' );
		}
		$more = $found['total_hooks'] - count( $found['hooks'] );
		if ( $more > 0 ) {
			/* translators: %d: number of other scheduled events that failed. */
			array_push( $lines, '', sprintf( _n( 'and %d more event', 'and %d more events', $more, 'performant-cron-manager' ), $more ) );
		}
		array_push(
			$lines,
			'',
			/* translators: %s: link to the run log. */
			sprintf( __( 'See the run log: %s', 'performant-cron-manager' ), admin_url( 'tools.php?page=' . AdminScreens::SLUG . '&tab=log&status=failed' ) ),
			'',
			__( 'To stop these emails, turn off "Email a daily summary of failed events" in Cron Manager\'s settings.', 'performant-cron-manager' )
		);
		return implode( "\n", $lines );
	}

	/**
	 * A time in the site's timezone and formats.
	 *
	 * @param int $timestamp Unix time.
	 */
	private function date( int $timestamp ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}
}
