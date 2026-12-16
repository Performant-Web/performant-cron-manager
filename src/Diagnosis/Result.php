<?php
/**
 * One diagnosis check's outcome (SPEC §8 F4: status, plain cause, fix).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

/**
 * One result (properties are public, not readonly: the plugin supports PHP 8.0). `pass` has no cause or fix; `warn` and `fail` always have both.
 */
final class Result {

	public const STATUSES = array( 'pass', 'warn', 'fail', 'error' );

	/**
	 * Create a result. Use the named constructors.
	 *
	 * @param string               $id      Check id, such as last_tick.
	 * @param string               $label   Short label for the screen.
	 * @param string               $status  pass, warn, fail or error.
	 * @param string               $cause   What is wrong, in plain words.
	 * @param string               $fix     What to do about it.
	 * @param array<string, mixed> $details Raw facts behind the verdict (status codes, times).
	 * @param string|null          $command A line to copy (the server cron line), shown on its own after the fix; null when there is none.
	 */
	private function __construct(
		public string $id,
		public string $label,
		public string $status,
		public string $cause,
		public string $fix,
		public array $details,
		public ?string $command = null
	) {}

	/**
	 * A passing check.
	 *
	 * @param string               $id      Check id.
	 * @param string               $label   Label.
	 * @param array<string, mixed> $details Details.
	 */
	public static function pass( string $id, string $label, array $details = array() ): self {
		return new self( $id, $label, 'pass', '', '', $details );
	}

	/**
	 * Something to look at; cron may still work.
	 *
	 * @param string               $id      Check id.
	 * @param string               $label   Label.
	 * @param string               $cause   Cause.
	 * @param string               $fix     Fix.
	 * @param array<string, mixed> $details Details.
	 * @param string|null          $command A line to copy, such as ServerCron::line(), or null.
	 */
	public static function warn( string $id, string $label, string $cause, string $fix, array $details = array(), ?string $command = null ): self {
		return new self( $id, $label, 'warn', $cause, $fix, $details, $command );
	}

	/**
	 * Cron is broken, or will be.
	 *
	 * @param string               $id      Check id.
	 * @param string               $label   Label.
	 * @param string               $cause   Cause.
	 * @param string               $fix     Fix.
	 * @param array<string, mixed> $details Details.
	 * @param string|null          $command A line to copy, such as ServerCron::line(), or null.
	 */
	public static function fail( string $id, string $label, string $cause, string $fix, array $details = array(), ?string $command = null ): self {
		return new self( $id, $label, 'fail', $cause, $fix, $details, $command );
	}

	/**
	 * The check itself broke, so it says nothing about cron.
	 *
	 * @param string $id    Check id.
	 * @param string $cause What went wrong.
	 */
	public static function error( string $id, string $cause ): self {
		return new self( $id, __( 'Check could not run', 'performant-cron-manager' ), 'error', $cause, '', array() );
	}

	/**
	 * The REST shape. `learn_more` is the guide for a problem (`warn` or `fail`), or null; `command` is
	 * the line to copy that the fix points to (it ends with a colon), or null.
	 *
	 * @return array{id: string, label: string, status: string, cause: string, fix: string, command: string|null, details: array<string, mixed>, learn_more: string|null}
	 */
	public function to_array(): array {
		return array(
			'id'         => $this->id,
			'label'      => $this->label,
			'status'     => $this->status,
			'cause'      => $this->cause,
			'fix'        => $this->fix,
			'command'    => $this->command,
			'details'    => $this->details,
			'learn_more' => in_array( $this->status, array( 'warn', 'fail' ), true ) ? Guides::for_check( $this->id ) : null,
		);
	}
}
