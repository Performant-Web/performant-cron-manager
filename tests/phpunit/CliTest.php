<?php
/**
 * SPEC §9 #14 (Cli): option checks and the rows `wp performant-cron events` prints.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Cli;
use Performant\CronManager\CronReader;
use Performant\CronManager\EventTable;
use Performant\CronManager\OwnerResolver;
use WP_UnitTestCase;

/**
 * Covers the parts of Cli that don't need WP-CLI: validation and row shape.
 */
class CliTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
		add_action( 'perfcron_test_handled', static function (): void {} );
	}

	public function tear_down() {
		remove_all_actions( 'perfcron_test_handled' );
		_set_cron_array( array() );
		parent::tear_down();
	}

	private function cli(): Cli {
		return new Cli( new EventTable( new CronReader(), new OwnerResolver() ) );
	}

	public function test_events_defaults_are_every_event_in_a_table(): void {
		$this->assertSame(
			array(
				'status' => '',
				'owner'  => '',
				'search' => '',
				'fields' => array( 'hook', 'owner', 'status', 'next_run_local', 'next_run_relative', 'schedule' ),
				'format' => 'table',
			),
			Cli::event_options( array() )
		);
	}

	public function test_events_accepts_each_filter_and_format(): void {
		$options = Cli::event_options(
			array(
				'status' => 'overdue',
				'owner'  => 'mu-plugin',
				'search' => 'woo',
				'format' => 'count',
			)
		);

		$this->assertSame( 'overdue', $options['status'] );
		$this->assertSame( 'mu-plugin', $options['owner'] );
		$this->assertSame( 'woo', $options['search'] );
		$this->assertSame( 'count', $options['format'] );
	}

	/**
	 * Each bad option set, with the message it must produce.
	 *
	 * @return array<string, array{0: array<string, string>, 1: string}>
	 */
	public function bad_event_options(): array {
		return array(
			'unknown status' => array( array( 'status' => 'late' ), "Unknown status 'late'" ),
			'unknown owner'  => array( array( 'owner' => 'me' ), "Unknown owner 'me'" ),
			'unknown field'  => array( array( 'fields' => 'hook,nope' ), "Unknown field 'nope'" ),
			'unknown format' => array( array( 'format' => 'ids' ), "Unknown format 'ids'" ),
		);
	}

	/**
	 * Unknown values are refused with a message that names them.
	 *
	 * @dataProvider bad_event_options
	 * @param array<string, string> $assoc   Options as typed.
	 * @param string                $message What the error must say.
	 */
	public function test_events_rejects_unknown_values_with_a_message( array $assoc, string $message ): void {
		$error = Cli::event_options( $assoc );

		$this->assertIsString( $error );
		$this->assertStringContainsString( $message, $error );
	}

	public function test_fields_keep_the_order_asked_for(): void {
		$options = Cli::event_options( array( 'fields' => 'next_run,hook' ) );

		$this->assertSame( array( 'next_run', 'hook' ), $options['fields'] );
	}

	public function test_status_takes_only_the_table_csv_json_and_yaml_formats(): void {
		$this->assertSame( array( 'format' => 'json' ), Cli::status_options( array( 'format' => 'json' ) ) );
		$this->assertSame( array( 'format' => 'table' ), Cli::status_options( array() ) );
		$this->assertIsString( Cli::status_options( array( 'format' => 'count' ) ) );
	}

	public function test_rows_hold_only_the_fields_asked_for_in_that_order(): void {
		$now = time();
		wp_schedule_single_event( $now + 600, 'perfcron_test_handled', array( 'x' ) );
		$table   = new EventTable( new CronReader(), new OwnerResolver() );
		$matched = $table->matching( '', '', '', $now );

		$rows = $this->cli()->event_rows( $matched, $now, array( 'owner_type', 'hook', 'args', 'next_run_relative' ) );

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'owner_type', 'hook', 'args', 'next_run_relative' ), array_keys( $rows[0] ) );
		$this->assertSame( 'plugin', $rows[0]['owner_type'] );
		$this->assertSame( 'perfcron_test_handled', $rows[0]['hook'] );
		$this->assertSame( '["x"]', $rows[0]['args'] );
		$this->assertSame( 'in 10 minutes', $rows[0]['next_run_relative'] );
	}

	public function test_owner_and_schedule_are_plain_text_in_rows(): void {
		$now = time();
		wp_schedule_single_event( $now + 60, 'perfcron_test_nobody' );
		$table   = new EventTable( new CronReader(), new OwnerResolver() );
		$matched = $table->matching( '', '', '', $now );

		$rows = $this->cli()->event_rows( $matched, $now, array( 'owner', 'owner_type', 'schedule', 'interval' ) );

		$this->assertSame( 'Orphaned: nothing handles this event', $rows[0]['owner'] );
		$this->assertSame( 'orphaned', $rows[0]['owner_type'] );
		$this->assertSame( '', $rows[0]['schedule'] );
		$this->assertSame( '', $rows[0]['interval'] );
	}
}
