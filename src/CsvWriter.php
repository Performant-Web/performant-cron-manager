<?php
/**
 * One CSV row at a time, safe to open in a spreadsheet (SPEC §8 F11).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Writes rows with fputcsv (comma, `"` quoting, `\n` line ends) after the formula guard, so a hook
 * name or an error message can never run as a spreadsheet formula.
 */
final class CsvWriter {

	// The first characters a spreadsheet reads as the start of a formula (OWASP CSV injection).
	private const FORMULA_STARTS = array( '=', '+', '-', '@', "\t", "\r" );

	/**
	 * A cell as written: with a leading `'` when it would start a formula.
	 *
	 * @param string|int $value Cell value.
	 */
	public static function cell( string|int $value ): string {
		$value = (string) $value;
		if ( '' !== $value && in_array( $value[0], self::FORMULA_STARTS, true ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Write one row.
	 *
	 * @param resource               $handle Open, writable stream.
	 * @param array<int, string|int> $cells  The row's cells, in column order.
	 */
	public static function row( $handle, array $cells ): void {
		// An empty escape character: RFC 4180 quoting only, so a backslash is never special.
		fputcsv( $handle, array_map( array( self::class, 'cell' ), $cells ), ',', '"', '' );
	}

	/**
	 * Write the UTF-8 byte order mark, so spreadsheets read non-ASCII hooks and errors as UTF-8.
	 *
	 * @param resource $handle Open, writable stream.
	 */
	public static function bom( $handle ): void {
		fwrite( $handle, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- a stream, not a file.
	}
}
