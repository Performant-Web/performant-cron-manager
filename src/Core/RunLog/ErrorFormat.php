<?php
/**
 * One format for a failed run's error, whichever runner logged it (SPEC §8 F3, F6).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Core\RunLog;

use Throwable;

/**
 * First line `<Class>: <message> (<file>:<line>)` for an exception, `<message> (<file>:<line>)` for
 * a fatal; then, when a trace is known, `Stack trace:` and up to 20 frames. PHP's own "Uncaught …"
 * fatal text is parsed into the same shape, so cron, WP-CLI and Run now log one exception alike.
 */
final class ErrorFormat {

	/**
	 * Error types that end the request.
	 *
	 * @var int[]
	 */
	public const FATAL_TYPES = array( E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE, E_RECOVERABLE_ERROR );

	private const MAX_FRAMES = 20;
	private const MAX_BYTES  = 65535; // The error column is TEXT.

	/**
	 * Format an exception or error object.
	 *
	 * @param Throwable $error The throwable.
	 */
	public static function from_throwable( Throwable $error ): string {
		$first = self::first_line( get_class( $error ), $error->getMessage(), $error->getFile(), $error->getLine() );
		return self::with_trace( $first, $error->getTraceAsString() );
	}

	/**
	 * Whether error_get_last() holds an error that ended the request.
	 *
	 * @param array{type: int, message: string, file: string, line: int}|null $error error_get_last().
	 * @phpstan-assert-if-true array{type: int, message: string, file: string, line: int} $error
	 */
	public static function is_fatal( ?array $error ): bool {
		return null !== $error && in_array( $error['type'], self::FATAL_TYPES, true );
	}

	/**
	 * Format a fatal from error_get_last(); an uncaught exception's fatal gets its class and trace back.
	 *
	 * @param array{type: int, message: string, file: string, line: int} $error error_get_last().
	 */
	public static function from_last_error( array $error ): string {
		$uncaught = self::parse_uncaught( $error['message'] );
		if ( null === $uncaught ) {
			return self::fit( self::first_line( '', $error['message'], $error['file'], (int) $error['line'] ) );
		}
		[ $class_name, $message, $file, $line, $trace ] = $uncaught;
		return self::with_trace( self::first_line( $class_name, $message, $file, $line ), $trace );
	}

	/**
	 * Split PHP's "Uncaught Class: message in file:line\nStack trace:\n…\n  thrown" text.
	 * With chained exceptions PHP lists the previous ones first, so the thrown one is the last "Next".
	 *
	 * @param string $message The fatal's message.
	 * @return array{0: string, 1: string, 2: string, 3: int, 4: string}|null Class, message, file, line, trace.
	 */
	private static function parse_uncaught( string $message ): ?array {
		if ( ! str_starts_with( $message, 'Uncaught ' ) ) {
			return null;
		}
		$text  = (string) preg_replace( '/\n\s*thrown$/', '', substr( $message, strlen( 'Uncaught ' ) ) );
		$parts = explode( "\n\nNext ", $text );
		$text  = (string) end( $parts );
		$split = explode( "\nStack trace:\n", $text, 2 );
		if ( ! preg_match( '/^([\w\\\\]+)(?:: (.*))? in (.+):(\d+)$/s', $split[0], $m ) ) {
			return null;
		}
		return array( $m[1], $m[2], $m[3], (int) $m[4], $split[1] ?? '' );
	}

	/**
	 * The first line.
	 *
	 * @param string $class_name Exception class, or '' for a plain fatal.
	 * @param string $message    Message.
	 * @param string $file       File path.
	 * @param int    $line       Line.
	 */
	private static function first_line( string $class_name, string $message, string $file, int $line ): string {
		$text = implode( ': ', array_filter( array( $class_name, $message ), array( self::class, 'not_empty' ) ) );
		return sprintf( '%s (%s:%d)', $text, basename( $file ), $line );
	}

	/**
	 * Add the trace under the first line, capped at MAX_FRAMES frames and the column's size.
	 *
	 * @param string $first First line.
	 * @param string $trace Trace lines, as getTraceAsString() gives them.
	 */
	private static function with_trace( string $first, string $trace ): string {
		$frames = array_values( array_filter( explode( "\n", trim( $trace ) ), array( self::class, 'not_empty' ) ) );
		if ( ! $frames ) {
			return self::fit( $first );
		}
		$more = count( $frames ) - self::MAX_FRAMES;
		$kept = array_slice( $frames, 0, self::MAX_FRAMES );
		if ( $more > 0 ) {
			$kept[] = sprintf( '… %d more', $more );
		}
		return self::fit( $first . "\nStack trace:\n" . implode( "\n", $kept ) );
	}

	/**
	 * Whether a string has anything in it (an array_filter() callback).
	 *
	 * @param string $text Text.
	 */
	private static function not_empty( string $text ): bool {
		return '' !== $text;
	}

	/**
	 * Cut the text to MAX_BYTES, at a character boundary.
	 *
	 * @param string $text Text.
	 */
	private static function fit( string $text ): string {
		$end = self::MAX_BYTES;
		if ( strlen( $text ) <= $end ) {
			return $text;
		}
		while ( $end > 0 && 0x80 === ( ord( $text[ $end ] ) & 0xC0 ) ) {
			--$end;
		}
		return substr( $text, 0, $end );
	}
}
