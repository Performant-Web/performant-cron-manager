<?php
/**
 * The records `wp performant-cron diagnose` prints (SPEC §9 #14, §8 F4).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Cli;

use Performant\CronManager\Diagnosis\Diagnosis;

/**
 * One record per check from Diagnosis::for_site( true ), the same call as the Diagnosis screen and
 * POST /diagnose, so the checks, the perfcron_diagnosis_checks filter and the order match.
 */
final class DiagnosisRows {

	/**
	 * Fields shown when --fields isn't given.
	 *
	 * @var string[]
	 */
	public const DEFAULT_FIELDS = array( 'id', 'label', 'status', 'cause', 'fix' );

	/**
	 * Run the full diagnosis, the loopback spawn test included.
	 *
	 * @param string $format WP-CLI output format: table and csv get `details` as JSON text.
	 * @return array{status: string, fails: bool, rows: array<int, array<string, mixed>>, problems: string[]}
	 */
	public function build( string $format ): array {
		$diagnosis = Diagnosis::for_site( true )->run();
		$as_text   = in_array( $format, array( 'table', 'csv' ), true );
		$rows      = array_map( fn( array $check ): array => $this->row( $check, $as_text ), $diagnosis['checks'] );
		$problems  = array_filter( $diagnosis['checks'], static fn( array $check ): bool => 'pass' !== $check['status'] );

		return array(
			'status'   => $diagnosis['status'],
			// Exit 1 only for `fail`, as `status` does, so a monitor can use either command.
			'fails'    => 'fail' === $diagnosis['status'],
			'rows'     => $rows,
			'problems' => array_values( array_map( array( self::class, 'problem' ), $problems ) ),
		);
	}

	/**
	 * One CLI record from a check result.
	 *
	 * @param array<string, mixed> $check   Result::to_array().
	 * @param bool                 $as_text Encode details as JSON (table, CSV).
	 * @return array<string, mixed>
	 */
	private function row( array $check, bool $as_text ): array {
		$details = is_array( $check['details'] ) ? $check['details'] : array();
		return array(
			'id'      => (string) $check['id'],
			'label'   => (string) $check['label'],
			'status'  => (string) $check['status'],
			'cause'   => (string) $check['cause'],
			'fix'     => (string) $check['fix'],
			// An empty object, not [], so table and CSV read the same for every row.
			'details' => $as_text ? (string) wp_json_encode( (object) $details, JSON_UNESCAPED_SLASHES ) : $details,
		);
	}

	/**
	 * The warning for a check that didn't pass: its label, cause and fix (an `error` has no fix), and
	 * the line to copy, when there is one, on a line of its own.
	 *
	 * @param array<string, mixed> $check Result::to_array().
	 */
	public static function problem( array $check ): string {
		$label = (string) $check['label'];
		$cause = (string) $check['cause'];
		$fix   = (string) $check['fix'];
		if ( '' === $fix ) {
			/* translators: 1: check label, 2: what is wrong. */
			return sprintf( __( '%1$s: %2$s', 'performant-cron-manager' ), $label, $cause );
		}
		/* translators: 1: check label, 2: what is wrong, 3: how to fix it. */
		$text = sprintf( __( '%1$s: %2$s Fix: %3$s', 'performant-cron-manager' ), $label, $cause, $fix );
		return is_string( $check['command'] ?? null ) ? $text . "\n" . $check['command'] : $text;
	}
}
