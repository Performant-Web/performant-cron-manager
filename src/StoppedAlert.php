<?php
/**
 * F8 free cron-stopped email (SPEC §8 F8, §9 #10): detect, debounce, recovery.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Diagnosis\Diagnosis;
use WP_Error;

/**
 * One email per outage, and one when cron runs again. On front-end pages and other admin pages the healthy
 * path reads two autoloaded options and writes nothing (SPEC §6.4, §10). The setting values it needs there are copied
 * into its own autoloaded state, because `perfcron_settings` is not autoloaded. The state also keeps
 * the last delivery result of a real and of a test send (SPEC §3 P7, the delivery log).
 *
 * @phpstan-type Delivery array{time: int, sent: bool, error: string}
 * @phpstan-type State array{status: string, since: int, flagged_at: int, enabled: bool, after: int, last: array<string, Delivery>}
 */
final class StoppedAlert {

	public const STATE_OPTION = 'perfcron_alert_state';
	public const CHECK_HOOK   = 'perfcron_check_stopped';

	/**
	 * The state when nothing is wrong. `status`: '' (none), pending, sent or failed.
	 *
	 * @var State
	 */
	private const IDLE = array(
		'status'     => '',
		'since'      => 0,
		'flagged_at' => 0,
		'enabled'    => false,
		'after'      => 7200,
		'last'       => array(),
	);

	/**
	 * Create the alert.
	 *
	 * @param RunLog $log Where a failed send is logged.
	 */
	public function __construct( private RunLog $log ) {}

	/**
	 * Register the hooks. Must run before TickRecorder::hook(), which records the tick at once.
	 */
	public function hook(): void {
		add_action( 'perfcron_tick_recorded', array( $this, 'recovered' ) );
		add_action( self::CHECK_HOOK, array( $this, 'check_in_cron' ) );
		add_action( 'add_option_perfcron_settings', array( $this, 'sync_settings' ) );
		add_action( 'update_option_perfcron_settings', array( $this, 'sync_settings' ) );
		// A theme-rendered page: REST, admin-ajax, cron and WP-CLI requests never reach it.
		add_action( 'template_redirect', array( $this, 'check_on_front_load' ) );
		if ( is_admin() ) {
			add_action( 'admin_init', array( $this, 'schedule' ) );
			add_action( 'admin_init', array( $this, 'check_on_admin_load' ) );
			add_action( 'load-tools_page_' . AdminScreens::SLUG, array( $this, 'send_pending' ) );
		}
	}

	/**
	 * Schedule the hourly check unless it is already scheduled (reads the autoloaded cron option only).
	 */
	public function schedule(): void {
		if ( false === wp_next_scheduled( self::CHECK_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CHECK_HOOK );
		}
	}

	/**
	 * Any admin load: one comparison while cron is healthy. When stale, flag the outage (one write,
	 * at most once per hour) and send after the response has been delivered.
	 */
	public function check_on_admin_load(): void {
		if ( $this->flag_if_stale( time() ) ) {
			add_action( 'shutdown', array( $this, 'send_after_response' ), PHP_INT_MAX );
		}
	}

	/**
	 * A visit to a front-end page (template_redirect): the same check as on admin loads, so a store
	 * nobody logs into still gets the email. Feeds and requests that only look like page loads are skipped.
	 */
	public function check_on_front_load(): void {
		if ( wp_doing_cron() || wp_doing_ajax() || wp_is_rest_endpoint() || is_feed() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$this->check_on_admin_load();
	}

	/**
	 * The hourly event. Cron is running when this fires, so it mostly confirms; it sends at once (no page to deliver).
	 */
	public function check_in_cron(): void {
		if ( $this->flag_if_stale( time() ) ) {
			$this->send_pending();
		}
	}

	/**
	 * Shutdown: deliver the page first, then send. Where the server can't end the response (mod_php),
	 * the page's output is flushed to the visitor and the send carries on if they leave.
	 */
	public function send_after_response(): void {
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		} else {
			ignore_user_abort( true );
			$this->end_output();
		}
		$this->send_pending();
	}

	/**
	 * End and flush every output buffer, then flush the server's. A buffer PHP won't let us remove
	 * (an extension's) stops the loop rather than raising a notice on every page of the outage.
	 */
	private function end_output(): void {
		while ( ob_get_level() > 0 ) {
			$status = ob_get_status();
			if ( 0 === ( (int) ( $status['flags'] ?? 0 ) & PHP_OUTPUT_HANDLER_REMOVABLE ) || ! ob_end_flush() ) {
				break;
			}
		}
		flush();
	}

	/**
	 * Send the stopped email if an outage is flagged and not yet emailed.
	 */
	public function send_pending(): void {
		$state = $this->read(); // Nothing pending means nothing to write.
		if ( 'pending' !== $state['status'] || ! $state['enabled'] ) {
			return;
		}
		// #295: the status and the delivery share one save (SPEC §8 F8: one write per change of state).
		$delivery               = $this->mail( $this->stopped_subject(), $this->stopped_body( $state['since'] ) );
		$state['status']        = $delivery['sent'] ? 'sent' : 'failed';
		$state['last']['alert'] = $delivery;
		$this->save( $state );
	}

	/**
	 * POST /alerts/test: send a test email to the alert address and say whether wp_mail took it.
	 * A refused send is a result to show, not a server error.
	 *
	 * @return array{sent: bool, to: string, error: string|null}
	 */
	public function send_test(): array {
		$delivery = $this->mail(
			/* translators: %s: site name. */
			sprintf( __( '[%s] Test email from Cron Manager', 'performant-cron-manager' ), $this->site_name() ),
			implode( "\n", array_merge( array( __( 'This is a test. If you can read it, the cron-stopped alert can reach this address.', 'performant-cron-manager' ) ), $this->footer() ) ),
			'test'
		);
		// read(), not state(): state() would write the option when it is absent, and this send writes once.
		$state                 = $this->read();
		$state['last']['test'] = $delivery;
		$this->save( $state );
		return array(
			'sent'  => $delivery['sent'],
			'to'    => self::recipient(),
			'error' => $delivery['sent'] ? null : $delivery['error'],
		);
	}

	/**
	 * A tick was recorded: end the outage. If its email went out, say cron is running again.
	 *
	 * @param int $tick Time of the tick.
	 */
	public function recovered( $tick = 0 ): void {
		$state = $this->state();
		if ( '' === $state['status'] ) {
			return;
		}
		if ( 'sent' === $state['status'] && $state['enabled'] ) {
			$state['last']['alert'] = $this->mail( $this->recovered_subject(), $this->recovered_body( $state['since'], (int) $tick ) );
		}
		$this->save( array_merge( $state, array_intersect_key( self::IDLE, array_flip( array( 'status', 'since', 'flagged_at' ) ) ) ) );
	}

	/**
	 * Copy the two settings this class reads on admin loads into its autoloaded state.
	 */
	public function sync_settings(): void {
		$this->save( $this->with_settings( $this->state() ) );
	}

	/**
	 * Flag the outage when the last tick is older than the setting and nothing is flagged yet.
	 * A failed or sent outage stays as it is until cron runs again; a pending one is re-flagged hourly at most.
	 *
	 * @param int $now Current time.
	 * @return bool Whether an email is now pending.
	 */
	public function flag_if_stale( int $now ): bool {
		$tick = (int) get_option( TickRecorder::LAST_TICK_OPTION, 0 );
		if ( $tick <= 0 ) {
			return false; // Never ran since activation: no baseline to measure an outage from.
		}
		// read(), not state(): with the alert off, a stale tick writes nothing (SPEC §8 F8: off means off).
		$state = $this->read();
		if ( ! $state['enabled'] || $now - $tick < $state['after'] ) {
			return false;
		}
		if ( '' !== $state['status'] && ( 'pending' !== $state['status'] || $now - $state['flagged_at'] < HOUR_IN_SECONDS ) ) {
			return false;
		}
		$state['status']     = 'pending';
		$state['since']      = $tick;
		$state['flagged_at'] = $now;
		$this->save( $state );
		return true;
	}

	/**
	 * The stored state, created from the settings the first time.
	 *
	 * @return State
	 */
	public function state(): array {
		$state = $this->read();
		if ( ! is_array( get_option( self::STATE_OPTION, null ) ) ) {
			$this->save( $state );
		}
		return $state;
	}

	/**
	 * The stored state in a known shape, without writing it. The idle state with the settings when absent.
	 *
	 * @return State
	 */
	private function read(): array {
		$stored = get_option( self::STATE_OPTION, null );
		if ( ! is_array( $stored ) ) {
			return $this->with_settings( self::IDLE );
		}
		return array(
			'status'     => (string) ( $stored['status'] ?? '' ),
			'since'      => (int) ( $stored['since'] ?? 0 ),
			'flagged_at' => (int) ( $stored['flagged_at'] ?? 0 ),
			'enabled'    => (bool) ( $stored['enabled'] ?? false ),
			'after'      => (int) ( $stored['after'] ?? self::IDLE['after'] ),
			'last'       => $this->deliveries( $stored['last'] ?? array() ),
		);
	}

	/**
	 * The stored delivery results, keyed `alert` and `test`, in a known shape.
	 *
	 * @param mixed $stored Stored value.
	 * @return array<string, Delivery>
	 */
	private function deliveries( $stored ): array {
		$last = array();
		foreach ( array( 'alert', 'test' ) as $kind ) {
			if ( is_array( $stored ) && isset( $stored[ $kind ] ) && is_array( $stored[ $kind ] ) ) {
				$last[ $kind ] = array(
					'time'  => (int) ( $stored[ $kind ]['time'] ?? 0 ),
					'sent'  => (bool) ( $stored[ $kind ]['sent'] ?? false ),
					'error' => (string) ( $stored[ $kind ]['error'] ?? '' ),
				);
			}
		}
		return $last;
	}

	/**
	 * The state with the current settings copied in.
	 *
	 * @param array<string, mixed> $state State.
	 * @phpstan-param State $state
	 * @return State
	 */
	private function with_settings( array $state ): array {
		$settings         = Plugin::settings();
		$state['enabled'] = (bool) $settings->get( 'stopped_alert' );
		$state['after']   = (int) $settings->get( 'stopped_after_hours' ) * HOUR_IN_SECONDS;
		return $state;
	}

	/**
	 * Store the state (autoloaded: it is read on admin loads).
	 *
	 * @param array<string, mixed> $state State.
	 */
	private function save( array $state ): void {
		update_option( self::STATE_OPTION, $state, true );
	}

	/**
	 * Send one plain-text email to the alert address and return its delivery record. It does not store
	 * the record: the caller saves it with the state change it belongs to (#295: one write each).
	 * A failed alert is logged in the run log (context `alert`).
	 *
	 * @param string $subject Subject.
	 * @param string $body    Body.
	 * @param string $kind    `alert` or `test`.
	 * @return Delivery
	 */
	private function mail( string $subject, string $body, string $kind = 'alert' ): array {
		$error   = '';
		$capture = static function ( WP_Error $e ) use ( &$error ): void {
			$error = $e->get_error_message();
		};
		add_action( 'wp_mail_failed', $capture );
		$sent = wp_mail( self::recipient(), $subject, $body );
		remove_action( 'wp_mail_failed', $capture );
		$delivery = array(
			'time'  => time(),
			'sent'  => $sent,
			'error' => $sent ? '' : $error,
		);
		if ( ! $sent && 'alert' === $kind ) {
			$this->log->record(
				array(
					'run_id'     => bin2hex( random_bytes( 8 ) ),
					'hook'       => self::CHECK_HOOK,
					'owner'      => 'performant-cron-manager',
					'started_at' => gmdate( 'Y-m-d H:i:s' ),
					'status'     => 'failed',
					/* translators: %s: the mail error, or empty. */
					'error'      => trim( sprintf( __( 'The alert email could not be sent. %s', 'performant-cron-manager' ), $error ) ),
					'context'    => 'alert',
				)
			);
		}
		return $delivery;
	}

	/**
	 * The alert address: the setting, or the site's admin email. F12's daily summary uses it too.
	 */
	public static function recipient(): string {
		$email = (string) Plugin::settings()->get( 'alert_email' );
		return '' !== $email ? $email : (string) get_option( 'admin_email' );
	}

	/**
	 * Subject of the stopped email, prefixed with the site name as core's notification emails are.
	 */
	private function stopped_subject(): string {
		/* translators: %s: site name. */
		return sprintf( __( '[%s] Scheduled tasks have stopped running', 'performant-cron-manager' ), $this->site_name() );
	}

	/**
	 * Subject of the recovery email.
	 */
	private function recovered_subject(): string {
		/* translators: %s: site name. */
		return sprintf( __( '[%s] Scheduled tasks are running again', 'performant-cron-manager' ), $this->site_name() );
	}

	/**
	 * Body of the stopped email: when cron last ran, what that means, the likely cause and its fix.
	 *
	 * @param int $since Last tick before the outage.
	 */
	private function stopped_body( int $since ): string {
		$lines = array(
			/* translators: 1: site address, 2: date and time, 3: how long ago, e.g. "3 hours". */
			sprintf( __( 'Scheduled tasks (WP-Cron) on %1$s last ran at %2$s, %3$s ago.', 'performant-cron-manager' ), home_url(), $this->date( $since ), human_time_diff( $since ) ),
			'',
			__( 'Until they run again, scheduled posts are not published, and emails and background jobs from WordPress and your plugins are waiting.', 'performant-cron-manager' ),
		);
		$cause = $this->top_cause();
		if ( null !== $cause ) {
			/* translators: %s: the cause found by the diagnosis. */
			array_push( $lines, '', sprintf( __( 'Most likely cause: %s', 'performant-cron-manager' ), $cause['cause'] ) );
			/* translators: %s: how to fix it. */
			$lines[] = sprintf( __( 'Fix: %s', 'performant-cron-manager' ), $cause['fix'] );
		}
		return implode( "\n", array_merge( $lines, $this->footer() ) );
	}

	/**
	 * Body of the recovery email.
	 *
	 * @param int $since Last tick before the outage.
	 * @param int $tick  The tick that ended it.
	 */
	private function recovered_body( int $since, int $tick ): string {
		$lines = array(
			/* translators: 1: site address, 2: date and time of the run, 3: date and time of the run before the outage. */
			sprintf( __( 'Scheduled tasks (WP-Cron) on %1$s are running again: they ran at %2$s, after stopping at %3$s.', 'performant-cron-manager' ), home_url(), $this->date( $tick > 0 ? $tick : time() ), $this->date( $since ) ),
			'',
			__( 'Anything that was waiting runs now.', 'performant-cron-manager' ),
		);
		return implode( "\n", array_merge( $lines, $this->footer() ) );
	}

	/**
	 * The link to our screen and the one-line opt-out, in every email.
	 *
	 * @return string[]
	 */
	private function footer(): array {
		return array(
			'',
			__( 'Details: Tools > Cron Manager', 'performant-cron-manager' ),
			admin_url( 'tools.php?page=' . AdminScreens::SLUG ),
			'',
			__( 'To stop these emails, turn off "Email the site admin when cron stops running" in Cron Manager\'s settings.', 'performant-cron-manager' ),
		);
	}

	/**
	 * The first failing check (else the first warning) from the quick diagnosis, without the loopback test.
	 *
	 * @return array{cause: string, fix: string}|null
	 */
	private function top_cause(): ?array {
		$checks = Diagnosis::for_site( false )->run()['checks'];
		foreach ( array( 'fail', 'warn' ) as $status ) {
			foreach ( $checks as $check ) {
				if ( $status === $check['status'] && '' !== $check['cause'] ) {
					return array(
						'cause' => (string) $check['cause'],
						'fix'   => (string) $check['fix'],
					);
				}
			}
		}
		return null;
	}

	/**
	 * A time in the site's timezone and formats.
	 *
	 * @param int $timestamp Unix time.
	 */
	private function date( int $timestamp ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	/**
	 * The site name, decoded for a plain-text subject.
	 */
	private function site_name(): string {
		return wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
	}
}
