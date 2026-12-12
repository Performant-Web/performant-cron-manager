<?php
/**
 * SPEC §9 #14 (Cli): the output shapes and exit code of `wp performant-cron status` and `events`.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Cli;
use WP_UnitTestCase;

/**
 * The WP-CLI commands are thin; their rows and exit code are plain functions, tested here
 * (WP_CLI itself is not loaded under PHPUnit).
 */
class CliTest extends WP_UnitTestCase {

	private const NOW = 1_800_000_000;

	/**
	 * A presented event, as EventListing::present() returns it.
	 *
	 * @param array<string, mixed> $overrides Fields to change.
	 * @return array<string, mixed>
	 */
	private function presented( array $overrides = array() ): array {
		return array_merge(
			array(
				'key'               => self::NOW . ':perfcron_hook:abc',
				'hook'              => 'perfcron_hook',
				'owner'             => array(
					'type'  => 'plugin',
					'slug'  => 'shop',
					'label' => 'Plugin: Shop',
				),
				'schedule'          => false,
				'interval'          => null,
				'next_run'          => self::NOW,
				'next_run_local'    => '2026-12-12 10:00:00 UTC',
				'next_run_relative' => 'in 5 minutes',
				'args'              => array( 'x' => 1 ),
				'status'            => 'scheduled',
			),
			$overrides
		);
	}

	public function test_event_rows_are_flat_for_tables_and_csv(): void {
		$row = Cli::event_rows( array( $this->presented() ) )[0];

		$this->assertSame(
			array(
				'key'        => self::NOW . ':perfcron_hook:abc',
				'hook'       => 'perfcron_hook',
				'owner'      => 'Plugin: Shop',
				'owner_type' => 'plugin',
				'status'     => 'scheduled',
				'next_run'   => '2026-12-12 10:00:00 UTC',
				'timestamp'  => self::NOW,
				'schedule'   => 'single',
				'args'       => '{"x":1}',
			),
			$row
		);
	}

	public function test_recurring_events_show_their_schedule_and_empty_args_as_json_list(): void {
		$row = Cli::event_rows(
			array(
				$this->presented(
					array(
						'schedule' => 'hourly',
						'args'     => array(),
					)
				),
			)
		)[0];

		$this->assertSame( 'hourly', $row['schedule'] );
		$this->assertSame( '[]', $row['args'] );
	}

	public function test_status_rows_show_yes_no_and_problems_in_one_cell(): void {
		$report = array(
			'status'              => 'fail',
			'last_tick'           => 0,
			'last_tick_local'     => '',
			'stopped_after_hours' => 2,
			'disable_wp_cron'     => true,
			'alternate_wp_cron'   => false,
			'events'              => 4,
			'overdue'             => 1,
			'paused'              => 0,
			'orphaned'            => 1,
			'next_run'            => null,
			'next_run_local'      => '',
			'problems'            => array(
				array(
					'id'     => 'disable_wp_cron',
					'status' => 'fail',
					'cause'  => 'Cron is off.',
					'fix'    => 'Add a server cron.',
				),
			),
		);

		$rows = array_column( Cli::status_rows( $report ), 'value', 'field' );

		$this->assertSame( 'fail', $rows['status'] );
		$this->assertSame( 'yes', $rows['disable_wp_cron'] );
		$this->assertSame( 'no', $rows['alternate_wp_cron'] );
		$this->assertSame( '-', $rows['last_tick'] );
		$this->assertSame( '-', $rows['next_run'] );
		$this->assertSame( 'disable_wp_cron (fail): Cron is off. Fix: Add a server cron.', $rows['problems'] );
	}

	public function test_exit_code_is_zero_only_when_everything_passes(): void {
		$this->assertSame( 0, Cli::exit_code( array( 'status' => 'pass' ) ) );
		$this->assertSame( 1, Cli::exit_code( array( 'status' => 'warn' ) ) );
		$this->assertSame( 1, Cli::exit_code( array( 'status' => 'fail' ) ) );
		$this->assertSame( 1, Cli::exit_code( array( 'status' => 'error' ) ) );
	}
}
