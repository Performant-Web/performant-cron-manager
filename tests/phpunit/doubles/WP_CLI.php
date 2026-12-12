<?php
/**
 * Test double for WP-CLI's WP_CLI class (the plugin has no WP-CLI dependency). PHPUnit loads it
 * when WP-CLI isn't there; PHPStan reads it for the signatures (phpstan.neon.dist scanFiles).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, Generic.CodeAnalysis.UnusedFunctionParameter, Universal.NamingConventions.NoReservedKeywordParameterNames, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WP-CLI's own names and signatures; nothing is printed.

use WP_CLI\ExitException;

/**
 * Records what the commands register and print instead of printing it.
 */
class WP_CLI {

	/**
	 * Registered commands, by name.
	 *
	 * @var array<string, mixed>
	 */
	public static array $commands = array();

	/**
	 * Messages, in order: each is [type, message].
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	public static array $messages = array();

	/**
	 * Forget everything recorded.
	 */
	public static function reset(): void {
		self::$commands = array();
		self::$messages = array();
	}

	/**
	 * Register a command.
	 *
	 * @param string               $name     Command name.
	 * @param mixed                $callable Class name, object or callable.
	 * @param array<string, mixed> $args     Registration arguments.
	 * @return bool
	 */
	public static function add_command( $name, $callable, $args = array() ) {
		self::$commands[ $name ] = $callable;
		return true;
	}

	/**
	 * Informational message (STDOUT).
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public static function log( $message ) {
		self::$messages[] = array( 'log', (string) $message );
	}

	/**
	 * Warning (STDERR).
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public static function warning( $message ) {
		self::$messages[] = array( 'warning', (string) $message );
	}

	/**
	 * Error (STDERR), then exit 1.
	 *
	 * @param string $message Message.
	 * @param bool   $exit    Whether to exit; always true in the plugin.
	 * @return never
	 * @throws ExitException Always, standing in for exit( 1 ).
	 */
	public static function error( $message, $exit = true ) {
		self::$messages[] = array( 'error', (string) $message );
		throw new ExitException( (string) $message, 1 );
	}

	/**
	 * Exit with a code.
	 *
	 * @param int $return_code Exit code.
	 * @return never
	 * @throws ExitException Always, standing in for exit().
	 */
	public static function halt( $return_code ) {
		throw new ExitException( '', (int) $return_code );
	}
}
