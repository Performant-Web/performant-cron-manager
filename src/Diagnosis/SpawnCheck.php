<?php
/**
 * Spawn test (SPEC §8 F4, pain P5): can the site call its own wp-cron.php, the way WordPress starts cron?
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

use WP_Error;

/**
 * POSTs to wp-cron.php like spawn_cron(), with a doing_wp_cron value that isn't the cron lock:
 * wp-cron.php then returns before it runs anything, so the test never runs events.
 * Names HTTP authentication and firewalls (Cloudflare by its headers) when they answer instead.
 */
final class SpawnCheck implements Check {

	// SPEC §8 F4: the whole diagnosis returns within 10 s.
	private const TIMEOUT = 5;

	/**
	 * Run the check.
	 */
	public function run(): Result {
		$url   = add_query_arg( 'doing_wp_cron', 'perfcron-diagnosis', site_url( 'wp-cron.php' ) );
		$start = microtime( true );
		// Same TLS setting core uses for its own cron request.
		$response = wp_remote_post(
			$url,
			array(
				'timeout'   => self::TIMEOUT,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook.
			)
		);
		$time_ms  = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( $response instanceof WP_Error ) {
			return $this->blocked( $response->get_error_message(), $time_ms );
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$details = array(
			'url'     => $url,
			'status'  => $status,
			'time_ms' => $time_ms,
		);
		if ( $status >= 200 && $status < 300 ) {
			return Result::pass( 'spawn', $this->label(), $details );
		}
		if ( 401 === $status ) {
			return $this->http_auth( $details );
		}
		return $this->firewall( $details, $this->is_cloudflare( $response ) );
	}

	/**
	 * Label for the check.
	 */
	private function label(): string {
		return __( 'The site can call itself (loopback to wp-cron.php)', 'performant-cron-manager' );
	}

	/**
	 * The request never got an answer.
	 *
	 * @param string $error   Transport error.
	 * @param int    $time_ms Time spent.
	 */
	private function blocked( string $error, int $time_ms ): Result {
		return Result::fail(
			'spawn',
			$this->label(),
			/* translators: %s: the HTTP error, such as "cURL error 7: Failed to connect". */
			sprintf( __( 'Your host blocks the site from calling itself (%s), so WordPress can\'t start cron.', 'performant-cron-manager' ), $error ),
			sprintf(
				/* translators: %s: a crontab line. */
				__( 'Ask the host to allow loopback requests, or set up a server cron: %s', 'performant-cron-manager' ),
				ServerCron::line()
			),
			array(
				'reason'  => 'loopback_blocked',
				'error'   => $error,
				'time_ms' => $time_ms,
			)
		);
	}

	/**
	 * HTTP authentication answered for wp-cron.php.
	 *
	 * @param array<string, mixed> $details Details.
	 */
	private function http_auth( array $details ): Result {
		return Result::fail(
			'spawn',
			$this->label(),
			__( 'The site is behind HTTP authentication (a username and password prompt), so WordPress can\'t call its own wp-cron.php.', 'performant-cron-manager' ),
			sprintf(
				/* translators: %s: a crontab line. */
				__( 'Let requests from the server itself reach wp-cron.php without the password (ask your host), or set up a server cron: %s', 'performant-cron-manager' ),
				ServerCron::line()
			),
			array( 'reason' => 'http_auth' ) + $details
		);
	}

	/**
	 * Something answered with an error status: a firewall, a security plugin or the CDN.
	 *
	 * @param array<string, mixed> $details    Details.
	 * @param bool                 $cloudflare Whether Cloudflare answered.
	 */
	private function firewall( array $details, bool $cloudflare ): Result {
		$cause = $cloudflare
			/* translators: %d: HTTP status code. */
			? sprintf( __( 'Cloudflare answered the site\'s call to its own wp-cron.php with HTTP %d, so cron can\'t start.', 'performant-cron-manager' ), $details['status'] )
			/* translators: %d: HTTP status code. */
			: sprintf( __( 'The site\'s call to its own wp-cron.php got HTTP %d: a firewall or security plugin is probably blocking it, so cron can\'t start.', 'performant-cron-manager' ), $details['status'] );
		$fix = $cloudflare
			? __( 'Add a Cloudflare rule that skips security checks for /wp-cron.php, or set up a server cron: ', 'performant-cron-manager' )
			: __( 'Allow /wp-cron.php in your firewall or security plugin (or ask your host), or set up a server cron: ', 'performant-cron-manager' );

		return Result::fail(
			'spawn',
			$this->label(),
			$cause,
			$fix . ServerCron::line(),
			array(
				'reason'     => 'firewall',
				'cloudflare' => $cloudflare,
			) + $details
		);
	}

	/**
	 * Whether Cloudflare answered, from its response headers.
	 *
	 * @param array<string, mixed> $response Response.
	 */
	private function is_cloudflare( array $response ): bool {
		return 'cloudflare' === strtolower( $this->header( $response, 'server' ) ) || '' !== $this->header( $response, 'cf-ray' );
	}

	/**
	 * One response header as a string (repeated headers are joined).
	 *
	 * @param array<string, mixed> $response Response.
	 * @param string               $name     Header name.
	 */
	private function header( array $response, string $name ): string {
		$value = wp_remote_retrieve_header( $response, $name );
		return is_array( $value ) ? implode( ', ', $value ) : $value;
	}
}
