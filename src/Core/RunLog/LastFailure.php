<?php
/**
 * C5 Run-log storage: the last failed write or table creation, for the Overview (SPEC §6.7, §9 RunLog).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Core\RunLog;

/**
 * Part of RunLog: the log's own failures, kept apart from its table access.
 */
final class LastFailure {

	// A transient with an expiry, so it is never autoloaded. The name is unchanged from RunLog's, so stored data and uninstall still match.
	public const TRANSIENT = 'perfcron_log_failure';

	// SPEC §8 F6: 7 days. Its own constant, so a longer run-log retention doesn't stretch it.
	public const EXPIRES_DAYS = 7;

	/**
	 * Keep the last failure for the Overview for EXPIRES_DAYS.
	 *
	 * @param string $during write, activate or upgrade.
	 * @param string $error  The database's error message.
	 */
	public function remember( string $during, string $error ): void {
		$failure = array(
			'at'     => time(),
			'during' => $during,
			'error'  => mb_substr( $error, 0, 500 ),
		);
		set_transient( self::TRANSIENT, $failure, self::EXPIRES_DAYS * DAY_IN_SECONDS );
	}

	/**
	 * The last failed write or table creation, if one is stored. Read on our own screen only (SPEC §10).
	 *
	 * @return array{at: int, during: string, error: string}|null
	 */
	public function get(): ?array {
		$failure = get_transient( self::TRANSIENT );
		if ( ! is_array( $failure ) || ! isset( $failure['at'], $failure['during'], $failure['error'] ) ) {
			return null;
		}
		return array(
			'at'     => (int) $failure['at'],
			'during' => (string) $failure['during'],
			'error'  => (string) $failure['error'],
		);
	}
}
