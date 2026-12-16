<?php
/**
 * Keeps the error WP-CLI reports while a recorded `wp cron event run` hook is running (SPEC §8 F6, #231).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Cli;

/**
 * WP-CLI catches an `\Exception` from a command and passes it to `WP_CLI::error()`, which prints
 * "Error: <Class>: <message>" and exits: no exception handler runs and error_get_last() is empty.
 * While installed, this object is WP-CLI's logger: it passes every call to the logger it replaced,
 * unchanged, and keeps the first `error()` message made while a hook runs. File and line are lost.
 * WP-CLI's own fatal handler reports a fatal the same way and exits inside shutdown, before later
 * shutdown functions run, so the recorder is told at once (`$on_error`) to write its rows.
 */
final class ErrorCapture {

	/**
	 * The logger this one wraps (kept after restore(), so a stale reference still prints).
	 *
	 * @var object|null
	 */
	private ?object $inner = null;

	/**
	 * Whether this is WP-CLI's logger now.
	 *
	 * @var bool
	 */
	private bool $installed = false;

	/**
	 * Whether a recorded hook is running now.
	 *
	 * @var callable(): bool
	 */
	private $is_running;

	/**
	 * Called once, with the message, when error() is called while a hook runs.
	 *
	 * @var callable(string): void
	 */
	private $on_error;

	/**
	 * The first error() message made while a hook ran.
	 *
	 * @var string|null
	 */
	private ?string $message = null;

	/**
	 * Reads WP-CLI's logger.
	 *
	 * @var callable(): object
	 */
	private $get_logger;

	/**
	 * Sets WP-CLI's logger.
	 *
	 * @var callable(object): void
	 */
	private $set_logger;

	/**
	 * Create a capture; the logger accessors are WP-CLI's unless a test passes its own.
	 *
	 * @param callable|null $get_logger Returns the current logger.
	 * @param callable|null $set_logger Replaces the logger.
	 */
	public function __construct( ?callable $get_logger = null, ?callable $set_logger = null ) {
		$this->get_logger = $get_logger ?? array( \WP_CLI::class, 'get_logger' );
		$this->set_logger = $set_logger ?? array( \WP_CLI::class, 'set_logger' );
		$this->is_running = static fn(): bool => false;
		$this->on_error   = static function (): void {};
	}

	/**
	 * Become WP-CLI's logger.
	 *
	 * @param callable(): bool       $is_running Whether a recorded hook is running.
	 * @param callable(string): void $on_error   Told of the first error() while a hook runs.
	 */
	public function install( callable $is_running, callable $on_error ): void {
		if ( $this->installed ) {
			return;
		}
		$this->is_running = $is_running;
		$this->on_error   = $on_error;
		$this->inner      = ( $this->get_logger )();
		$this->installed  = true;
		( $this->set_logger )( $this );
	}

	/**
	 * Put the previous logger back, and return the message kept, if any.
	 */
	public function restore(): ?string {
		if ( $this->installed && null !== $this->inner ) {
			( $this->set_logger )( $this->inner );
		}
		$this->installed = false;
		return $this->message;
	}

	/**
	 * WP-CLI's error(): print it as before, then, the first time while a hook runs, keep it and tell
	 * the recorder (WP_CLI::error() exits next).
	 *
	 * @param string $message Message, e.g. "RuntimeException: sync failed".
	 * @return mixed What the wrapped logger returns.
	 */
	public function error( $message ) {
		$result = $this->__call( 'error', array( $message ) );
		if ( null === $this->message && ( $this->is_running )() ) {
			$this->message = (string) $message;
			( $this->on_error )( $this->message );
		}
		return $result;
	}

	/**
	 * Every other logger call goes to the wrapped logger unchanged.
	 *
	 * @param string            $name Method name.
	 * @param array<int, mixed> $args Arguments.
	 * @return mixed
	 */
	public function __call( string $name, array $args ) {
		if ( null === $this->inner ) {
			return null;
		}
		return $this->inner->$name( ...$args );
	}
}
