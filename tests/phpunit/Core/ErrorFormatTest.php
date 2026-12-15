<?php
/**
 * One error format for every runner (SPEC §8 F3, F6; #231).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests\Core;

use Performant\CronManager\Core\RunLog\ErrorFormat;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Covers Core\RunLog\ErrorFormat.
 */
class ErrorFormatTest extends WP_UnitTestCase {

	/**
	 * An exception thrown a few calls deep, with its line.
	 *
	 * @param int $depth Calls left before the throw.
	 */
	private function throw_at( int $depth ): RuntimeException {
		if ( $depth > 0 ) {
			return $this->throw_at( $depth - 1 );
		}
		return new RuntimeException( 'boom in the middle' );
	}

	/**
	 * What error_get_last() holds after PHP dies of this uncaught exception.
	 *
	 * @param \Throwable $e The exception.
	 * @return array{type: int, message: string, file: string, line: int}
	 */
	private function uncaught( \Throwable $e ): array {
		return array(
			'type'    => E_ERROR,
			'message' => 'Uncaught ' . $e . "\n  thrown",
			'file'    => $e->getFile(),
			'line'    => $e->getLine(),
		);
	}

	public function test_exception_and_its_uncaught_fatal_give_the_same_first_line(): void {
		$e     = $this->throw_at( 2 );
		$first = sprintf( 'RuntimeException: boom in the middle (ErrorFormatTest.php:%d)', $e->getLine() );

		$from_exception = ErrorFormat::from_throwable( $e );
		$from_fatal     = ErrorFormat::from_last_error( $this->uncaught( $e ) );

		$this->assertSame( $first, strtok( $from_exception, "\n" ) );
		$this->assertSame( $first, strtok( $from_fatal, "\n" ) );
		$this->assertStringContainsString( "\nStack trace:\n#0 ", $from_exception );
		$this->assertStringContainsString( "\nStack trace:\n#0 ", $from_fatal );
		$this->assertStringNotContainsString( 'thrown', $from_fatal );
	}

	public function test_plain_fatal_is_message_and_file_line(): void {
		$error = array(
			'type'    => E_ERROR,
			'message' => "Call to undefined function it's_gone()",
			'file'    => '/var/www/wp-content/plugins/demo/demo.php',
			'line'    => 7,
		);

		$this->assertSame( "Call to undefined function it's_gone() (demo.php:7)", ErrorFormat::from_last_error( $error ) );
		$this->assertTrue( ErrorFormat::is_fatal( $error ) );
		$this->assertFalse( ErrorFormat::is_fatal( array( 'type' => E_WARNING ) + $error ) );
		$this->assertFalse( ErrorFormat::is_fatal( null ) );
	}

	public function test_namespaced_exception_without_a_message(): void {
		$error = array(
			'type'    => E_ERROR,
			'message' => "Uncaught Demo\\Sync\\Failed in /var/www/demo.php:12\nStack trace:\n#0 {main}\n  thrown",
			'file'    => '/var/www/demo.php',
			'line'    => 12,
		);

		$this->assertSame( "Demo\\Sync\\Failed (demo.php:12)\nStack trace:\n#0 {main}", ErrorFormat::from_last_error( $error ) );
	}

	public function test_chained_uncaught_exception_reports_the_one_thrown(): void {
		$e = new RuntimeException( 'outer', 0, new \LogicException( 'inner' ) );

		$this->assertSame(
			sprintf( 'RuntimeException: outer (ErrorFormatTest.php:%d)', $e->getLine() ),
			strtok( ErrorFormat::from_last_error( $this->uncaught( $e ) ), "\n" )
		);
	}

	public function test_trace_is_capped_at_twenty_frames(): void {
		$e      = $this->throw_at( 40 );
		$lines  = explode( "\n", ErrorFormat::from_throwable( $e ) );
		$frames = preg_grep( '/^#\d+ /', $lines );

		$this->assertCount( 20, $frames );
		$this->assertMatchesRegularExpression( '/^… \d+ more$/', end( $lines ) );
		$this->assertSame( $lines, explode( "\n", ErrorFormat::from_last_error( $this->uncaught( $e ) ) ) );
	}

	public function test_text_is_capped_at_the_column_size_on_a_character_boundary(): void {
		$e    = new RuntimeException( str_repeat( 'é', 40000 ) );
		$text = ErrorFormat::from_throwable( $e );

		$this->assertLessThanOrEqual( 65535, strlen( $text ) );
		$this->assertTrue( wp_check_invalid_utf8( $text ) === $text, 'The cut must not split a character.' );
	}
}
