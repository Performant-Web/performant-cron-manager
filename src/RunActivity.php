<?php
/**
 * F14 per-run activity: request-local counts of HTTP requests, emails and queries (SPEC §8 F14, §9 #20).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Counts, never content: the listeners only bump integers and keep no URL, host, address, subject,
 * body or SQL. They are added by listen(), which TickRecorder calls only while it records a run, so
 * no other load has them (SPEC §6.4). A hook's counts are since( snapshot() taken when it started ).
 *
 * Which requests are counted (SPEC §15.9): `http_api_debug` fires for every request WordPress sends
 * and for one it refuses before sending (an invalid or blocked URL); a request a `pre_http_request`
 * filter answers returns before it, so a last-priority `pre_http_request` listener counts those.
 * A request failed when its result is a WP_Error; an HTTP 4xx or 5xx is an answer.
 */
final class RunActivity {

	private const SMALLINT_MAX = 65535;

	private const INT_MAX = 4294967295;

	/**
	 * The counters, by log column (query_count comes from `$wpdb->num_queries`).
	 *
	 * @var array{http_count: int, http_failed: int, mail_count: int, mail_failed: int}
	 */
	private array $counts = array(
		'http_count'  => 0,
		'http_failed' => 0,
		'mail_count'  => 0,
		'mail_failed' => 0,
	);

	/**
	 * Whether the listeners are on.
	 *
	 * @var bool
	 */
	private bool $listening = false;

	/**
	 * Add the listeners, once.
	 */
	public function listen(): void {
		if ( $this->listening ) {
			return;
		}
		$this->listening = true;
		add_filter( 'pre_http_request', array( $this, 'count_answered_request' ), PHP_INT_MAX );
		add_action( 'http_api_debug', array( $this, 'count_request' ) );
		add_filter( 'pre_wp_mail', array( $this, 'count_answered_mail' ), PHP_INT_MAX );
		add_action( 'wp_mail_succeeded', array( $this, 'count_sent_mail' ), 10, 0 );
		add_action( 'wp_mail_failed', array( $this, 'count_failed_mail' ), 10, 0 );
	}

	/**
	 * The five totals so far in this request.
	 *
	 * @return array{http_count: int, http_failed: int, mail_count: int, mail_failed: int, query_count: int}
	 */
	public function snapshot(): array {
		global $wpdb;
		return $this->counts + array( 'query_count' => (int) $wpdb->num_queries );
	}

	/**
	 * The five counts since a snapshot, clamped to the log columns' ranges.
	 *
	 * @param array<string, int> $snapshot An earlier snapshot().
	 * @return array{http_count: int, http_failed: int, mail_count: int, mail_failed: int, query_count: int}
	 */
	public function since( array $snapshot ): array {
		$since = array();
		foreach ( $this->snapshot() as $key => $now ) {
			$max           = 'query_count' === $key ? self::INT_MAX : self::SMALLINT_MAX;
			$since[ $key ] = min( $max, max( 0, $now - (int) ( $snapshot[ $key ] ?? $now ) ) );
		}
		return $since;
	}

	/**
	 * Last `pre_http_request` filter: a non-false value answers the request without sending it.
	 *
	 * @param mixed $pre The answer so far.
	 * @return mixed The same value.
	 */
	public function count_answered_request( $pre ) {
		if ( false !== $pre ) {
			$this->count_request( $pre );
		}
		return $pre;
	}

	/**
	 * A request WordPress sent or refused (`http_api_debug`), or one a filter answered.
	 *
	 * @param mixed $response The response or WP_Error.
	 */
	public function count_request( $response ): void {
		++$this->counts['http_count'];
		if ( is_wp_error( $response ) ) {
			++$this->counts['http_failed'];
		}
	}

	/**
	 * Last `pre_wp_mail` filter: a non-null value (an SMTP plugin) means the email was handled; false, that it failed.
	 *
	 * @param mixed $pre The result so far.
	 * @return mixed The same value.
	 */
	public function count_answered_mail( $pre ) {
		if ( null !== $pre ) {
			++$this->counts['mail_count'];
			if ( false === $pre ) {
				++$this->counts['mail_failed'];
			}
		}
		return $pre;
	}

	/**
	 * One email sent (`wp_mail_succeeded`).
	 */
	public function count_sent_mail(): void {
		++$this->counts['mail_count'];
	}

	/**
	 * One email failed (`wp_mail_failed`): it counts as an email too.
	 */
	public function count_failed_mail(): void {
		++$this->counts['mail_count'];
		++$this->counts['mail_failed'];
	}
}
