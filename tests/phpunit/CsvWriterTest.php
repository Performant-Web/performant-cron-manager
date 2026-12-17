<?php
/**
 * SPEC §8 F11: CSV cells never start a spreadsheet formula.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- in-memory streams, not files.

namespace Performant\CronManager\Tests;

use Performant\CronManager\CsvWriter;
use WP_UnitTestCase;

/**
 * Covers CsvWriter.
 */
class CsvWriterTest extends WP_UnitTestCase {

	/**
	 * Values a spreadsheet would run as a formula.
	 *
	 * @return array<string, array{string}>
	 */
	public function formulas(): array {
		return array(
			'equals' => array( '=SUM(A1)' ),
			'plus'   => array( '+1' ),
			'minus'  => array( '-1' ),
			'at'     => array( '@x' ),
			'tab'    => array( "\tx" ),
			'cr'     => array( "\rx" ),
		);
	}

	/**
	 * Each formula start gets the quote.
	 *
	 * @dataProvider formulas
	 *
	 * @param string $value Cell value.
	 */
	public function test_formula_starts_get_a_quote( string $value ): void {
		$this->assertSame( "'" . $value, CsvWriter::cell( $value ) );
	}

	public function test_other_values_are_kept(): void {
		$this->assertSame( 'a=b', CsvWriter::cell( 'a=b' ) );
		$this->assertSame( '', CsvWriter::cell( '' ) );
		$this->assertSame( '15', CsvWriter::cell( 15 ) );
	}

	public function test_comma_quote_and_newline_round_trip(): void {
		$value  = "one, \"two\"\nthree \\";
		$handle = fopen( 'php://memory', 'w+' );
		CsvWriter::row( $handle, array( $value, 'next' ) );
		rewind( $handle );
		$line = stream_get_contents( $handle );
		fclose( $handle );

		$this->assertStringEndsWith( "\n", $line );
		$this->assertSame( array( $value, 'next' ), str_getcsv( rtrim( $line, "\n" ), ',', '"', '' ) );
	}
}
