<?php
/**
 * Run now without touching the schedule (SPEC §8 F3, §9 component 4).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\RunLog\ErrorFormat;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Core\Rest\Rest;
use Throwable;
use WP_Error;
use WP_REST_Request;

/**
 * Fires a hook with its arguments in a background loopback request, or inside the current request
 * when the site can't call itself. It never reads or writes the cron array, so the next run stays put.
 */
final class SafeRunner {

	private const ACTION   = 'perfcron_run_now';
	private const TTL      = 120;
	private const TIMEOUT  = 30;
	private const CTX_LOOP = 'run_now_loopback';
	private const CTX_INL  = 'run_now_inline';

	/**
	 * Counts HTTP requests, emails and queries of the hook being run (F14).
	 *
	 * @var RunActivity
	 */
	private RunActivity $activity;

	/**
	 * Create the runner.
	 *
	 * @param RunLog           $log      Where each run is recorded.
	 * @param OwnerResolver    $owners   Who handles a hook: the core confirmation and the log's owner.
	 * @param RunActivity|null $activity Activity counters (new ones by default).
	 */
	public function __construct( private RunLog $log, private OwnerResolver $owners, ?RunActivity $activity = null ) {
		$this->activity = $activity ?? new RunActivity();
	}

	/**
	 * Register the loopback endpoint and the REST route.
	 *
	 * @param Rest $rest REST base.
	 */
	public function add_to( Rest $rest ): void {
		// Not logged in on purpose: the loopback carries a signed one-time token, not cookies.
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( $this, 'handle_loopback' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle_loopback' ) );
		$rest->route(
			'/events/run',
			'POST',
			'manage_options',
			fn( WP_REST_Request $request ) => $this->handle_route( $request ),
			array(
				'hook'      => array(
					'type'      => 'string',
					'required'  => true,
					'minLength' => 1,
				),
				'args'      => array( 'type' => 'array' ),
				'confirmed' => array( 'type' => 'boolean' ),
			)
		);
	}

	/**
	 * Whether the hook belongs to WordPress core and needs an explicit confirmation to run.
	 *
	 * @param string $hook Hook name.
	 */
	public function requires_confirmation( string $hook ): bool {
		return 'core' === $this->owners->resolve( $hook )['type'];
	}

	/**
	 * REST handler for POST /events/run.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private function handle_route( WP_REST_Request $request ): array|WP_Error {
		$hook = (string) $request->get_param( 'hook' );
		if ( $this->requires_confirmation( $hook ) && true !== $request->get_param( 'confirmed' ) ) {
			return new WP_Error( 'perfcron_confirm_required', __( 'This event belongs to WordPress core. Confirm to run it.', 'performant-cron-manager' ), array( 'status' => 409 ) );
		}
		$args = $request->get_param( 'args' );
		return $this->run( $hook, is_array( $args ) ? array_values( $args ) : array() );
	}

	/**
	 * Run a hook now. Tries a loopback request first; falls back to running it here.
	 *
	 * @param string       $hook Hook name.
	 * @param array<mixed> $args Arguments the event was scheduled with.
	 * @return array{status: string, context: string, duration_ms: int, error: string, message: string}
	 */
	public function run( string $hook, array $args = array() ): array {
		$token = $this->issue_token( $hook, $args );
		$reply = wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => self::TIMEOUT,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter, as wp-cron.php's spawn uses.
				'body'      => array(
					'action' => self::ACTION,
					'token'  => $token,
				),
			)
		);

		$decoded = is_wp_error( $reply ) || 200 !== wp_remote_retrieve_response_code( $reply )
			? null
			: json_decode( wp_remote_retrieve_body( $reply ), true );
		if ( is_array( $decoded ) && isset( $decoded['status'], $decoded['context'] ) && 'invalid' !== $decoded['status'] ) {
			return 'no_handler' === $decoded['status']
				? $this->run_where_handled( $hook, $args )
				: $this->shape( $decoded, __( 'Ran in a background request.', 'performant-cron-manager' ) );
		}

		// The loopback failed. If it already took the token, the hook started over there: don't run it twice.
		if ( ! $this->forget_token( $token ) ) {
			return $this->shape(
				array(
					'status'  => 'unknown',
					'context' => self::CTX_LOOP,
				),
				__( 'The background request started but did not answer in time. Check the Log for the result.', 'performant-cron-manager' )
			);
		}
		$result = $this->execute( $hook, $args, self::CTX_INL );
		return $this->shape( $result, __( "Ran directly because this site can't call itself; see Diagnosis.", 'performant-cron-manager' ) );
	}

	/**
	 * The background request had no callback for the hook (#270). WordPress adds some core
	 * handlers, such as the update checks, only outside admin-ajax, so run it here if this
	 * request has one; otherwise log the one no_handler row the loopback left to us.
	 *
	 * @param string       $hook Hook name.
	 * @param array<mixed> $args Arguments.
	 * @return array{status: string, context: string, duration_ms: int, error: string, message: string}
	 */
	private function run_where_handled( string $hook, array $args ): array {
		if ( has_action( $hook ) ) {
			$result = $this->execute( $hook, $args, self::CTX_INL );
			return $this->shape( $result, __( "Ran directly because WordPress doesn't load this event's handler in a background request.", 'performant-cron-manager' ) );
		}
		$result = array(
			'status'      => 'no_handler',
			'context'     => self::CTX_LOOP,
			'duration_ms' => 0,
			'error'       => TickRecorder::no_handler_error(),
		);
		// Nothing ran, so nothing was counted: five zeros, not the "not recorded" dashes of older rows.
		$zeros = array_fill_keys( array( 'http_count', 'http_failed', 'mail_count', 'mail_failed', 'query_count' ), 0 );
		$this->record( $hook, OwnerResolver::stored( $this->owners->resolve( $hook ) ), microtime( true ), $result, $zeros );
		return $this->shape( $result, __( 'Ran in a background request.', 'performant-cron-manager' ) );
	}

	/**
	 * Create a signed one-time token holding what to run.
	 *
	 * @param string       $hook Hook name.
	 * @param array<mixed> $args Arguments.
	 */
	public function issue_token( string $hook, array $args ): string {
		$id = bin2hex( random_bytes( 8 ) );
		set_transient(
			'perfcron_run_' . $id,
			array(
				'hook' => $hook,
				'args' => $args,
			),
			self::TTL
		);
		return $id . '.' . $this->sign( $id );
	}

	/**
	 * Redeem a token and run what it holds. Works once; a bad or used token runs nothing.
	 *
	 * @param string $token Token from issue_token().
	 * @return array{status: string, context: string, duration_ms: int, error: string}
	 */
	public function serve( string $token ): array {
		$invalid = array(
			'status'      => 'invalid',
			'context'     => self::CTX_LOOP,
			'duration_ms' => 0,
			'error'       => '',
		);
		$parts   = explode( '.', $token );
		if ( 2 !== count( $parts ) || ! hash_equals( $this->sign( $parts[0] ), $parts[1] ) ) {
			return $invalid;
		}
		$job = get_transient( 'perfcron_run_' . $parts[0] );
		if ( ! is_array( $job ) || ! $this->forget_token( $token ) ) {
			return $invalid;
		}
		if ( ! has_action( (string) $job['hook'] ) ) {
			// Nothing to fire here; the caller runs it if its own request has a callback (#270).
			return array( 'status' => 'no_handler' ) + $invalid;
		}
		return $this->execute( (string) $job['hook'], (array) $job['args'], self::CTX_LOOP );
	}

	/**
	 * The loopback endpoint (admin-ajax): serve the posted token and answer in JSON.
	 */
	public function handle_loopback(): void {
		// The signed one-time token is the authorisation, not a nonce.
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		// Finish and log the run even if the caller stops waiting after TIMEOUT seconds.
		ignore_user_abort( true );
		// Anything the hook prints would corrupt the JSON answer, so it is dropped.
		ob_start();
		$result = $this->serve( $token );
		ob_end_clean();
		wp_send_json( $result );
	}

	/**
	 * Fire the hook, time it, capture an exception or fatal, and log it.
	 *
	 * Unlike a real cron run, this runs under admin-ajax (loopback) or REST (inline), not DOING_CRON,
	 * so a hook that checks wp_doing_cron() sees false. A fatal kills the loopback before it answers,
	 * so the caller reports "unknown" and the shutdown handler's log row has the details.
	 *
	 * @param string       $hook    Hook name.
	 * @param array<mixed> $args    Arguments.
	 * @param string       $context Log context.
	 * @return array{status: string, context: string, duration_ms: int, error: string}
	 */
	private function execute( string $hook, array $args, string $context ): array {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Not allowed on every host; failing is fine.
		}
		$started = microtime( true );
		$state   = array(
			'done'  => false,
			'error' => '',
		);
		// Resolved before the hook runs, as TickRecorder does, so the row says whose hook it was (#230).
		$resolved = $this->owners->resolve( $hook );
		$owner    = OwnerResolver::stored( $resolved );
		$orphaned = 'orphaned' === $resolved['type'];
		// Only here, while a run is recorded (SPEC §6.4); the snapshot leaves out what this request did before.
		$this->activity->listen();
		$snapshot = $this->activity->snapshot();
		$this->log_fatal_on_shutdown( $hook, $owner, $context, $started, $state, $snapshot );

		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Running a cron hook is the point.
			do_action_ref_array( $hook, $args ); // @phpstan-ignore argument.type
		} catch ( Throwable $e ) {
			$state['error'] = ErrorFormat::from_throwable( $e );
		}
		$state['done'] = true;
		$status        = '' === $state['error'] ? 'ok' : 'failed';
		// Nothing handled it (#232): say so rather than report a 0 ms success.
		if ( $orphaned && 'ok' === $status && ! has_action( $hook ) ) {
			$status         = 'no_handler';
			$state['error'] = TickRecorder::no_handler_error();
		}

		$result = array(
			'status'      => $status,
			'context'     => $context,
			'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
			'error'       => $state['error'],
		);
		$this->record( $hook, $owner, $started, $result, $this->activity->since( $snapshot ) );
		// The Run now notice shows the first line; the Log has the trace.
		$result['error'] = explode( "\n", $result['error'], 2 )[0];
		return $result;
	}

	/**
	 * If PHP dies inside the hook, a shutdown handler still logs the fatal with file:line.
	 *
	 * @param string               $hook    Hook name.
	 * @param string               $owner   Owner as the log stores it.
	 * @param string               $context Log context.
	 * @param float                $started Start time.
	 * @param array<string, mixed> $state   Shared flag, set when the run finished normally.
	 * @param array<string, int>   $snapshot Activity snapshot taken before the hook.
	 */
	private function log_fatal_on_shutdown( string $hook, string $owner, string $context, float $started, array &$state, array $snapshot ): void {
		register_shutdown_function(
			function () use ( $hook, $owner, $context, $started, &$state, $snapshot ) {
				$error = error_get_last();
				if ( $state['done'] || ! ErrorFormat::is_fatal( $error ) ) {
					return;
				}
				$this->record(
					$hook,
					$owner,
					$started,
					array(
						'status'      => 'failed',
						'context'     => $context,
						'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
						'error'       => ErrorFormat::from_last_error( $error ),
					),
					$this->activity->since( $snapshot )
				);
			}
		);
	}

	/**
	 * Write one row to the run log.
	 *
	 * @param string               $hook    Hook name.
	 * @param string               $owner   Owner as the log stores it.
	 * @param float                $started Start time.
	 * @param array<string, mixed> $result  Status, context, duration, error.
	 * @param array<string, int>   $activity The run's five activity counts, if it ran a hook.
	 */
	private function record( string $hook, string $owner, float $started, array $result, array $activity = array() ): void {
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => substr( $hook, 0, 191 ),
				'owner'       => $owner,
				'started_at'  => gmdate( 'Y-m-d H:i:s', (int) $started ),
				'duration_ms' => $result['duration_ms'],
				'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
				'status'      => $result['status'],
				'error'       => '' === $result['error'] ? null : $result['error'],
				'context'     => $result['context'],
			) + $activity
		);
	}

	/**
	 * Delete the token's stored job. True only if it was still there (nobody used it yet).
	 * Not atomic: two requests in the same instant could both pass, but only the loopback
	 * and its caller ever hold the signed token, so that race isn't reachable from outside.
	 *
	 * @param string $token Token.
	 */
	private function forget_token( string $token ): bool {
		$id  = (string) strtok( $token, '.' );
		$key = 'perfcron_run_' . $id;
		if ( false === get_transient( $key ) ) {
			return false;
		}
		return delete_transient( $key );
	}

	/**
	 * Signature for a token id.
	 *
	 * @param string $id Token id.
	 */
	private function sign( string $id ): string {
		return hash_hmac( 'sha256', $id, wp_salt( 'auth' ) );
	}

	/**
	 * Fill the fields the screen needs.
	 *
	 * @param array<string, mixed> $result  Status and context at least.
	 * @param string               $message Human message.
	 * @return array{status: string, context: string, duration_ms: int, error: string, message: string}
	 */
	private function shape( array $result, string $message ): array {
		return array(
			'status'      => (string) $result['status'],
			'context'     => (string) $result['context'],
			'duration_ms' => (int) ( $result['duration_ms'] ?? 0 ),
			'error'       => (string) ( $result['error'] ?? '' ),
			'message'     => $message,
		);
	}
}
