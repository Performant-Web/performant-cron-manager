<?php
/**
 * SPEC §8 F1, §9 #17: the status summary behind `wp performant-cron status`.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\CronReader;
use Performant\CronManager\EventListing;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\StatusReport;
use Performant\CronManager\Diagnosis\Diagnosis;
use Performant\CronManager\Diagnosis\LastTickCheck;
use WP_UnitTestCase;

/**
 * Covers the report: overall status from the checks, event counts, the next run and the problems.
 */
class StatusReportTest extends WP_UnitTestCase {

	private const NOW         = 1_800_000_000;
	private const STALE_AFTER = 2 * HOUR_IN_SECONDS;

	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
		delete_option( 'perfcron_last_tick' );
		delete_option( 'perfcron_paused_hooks' );
	}

	public function tear_down() {
		_set_cron_array( array() );
		delete_option( 'perfcron_last_tick' );
		delete_option( 'perfcron_paused_hooks' );
		parent::tear_down();
	}

	/**
	 * A report whose only check is the last tick, judged at NOW, the way the command builds it.
	 */
	private function report(): StatusReport {
		$listing = new EventListing( new CronReader(), new OwnerResolver() );
		$last    = (int) get_option( 'perfcron_last_tick', 0 );
		$checks  = new Diagnosis( new LastTickCheck( $last, self::NOW, self::STALE_AFTER ) );
		return new StatusReport( $checks, $listing );
	}

	/**
	 * Give a hook a callback, so its events are not orphaned.
	 *
	 * @param string $hook Hook name.
	 */
	private function handle( string $hook ): void {
		add_action( $hook, static function (): void {} );
	}

	public function test_healthy_site_passes_with_counts_and_next_run(): void {
		update_option( 'perfcron_last_tick', self::NOW - 60 );
		foreach ( array( 'perfcron_overdue', 'perfcron_soon', 'perfcron_later' ) as $hook ) {
			$this->handle( $hook );
		}
		_set_cron_array(
			array(
				self::NOW - 600  => array(
					'perfcron_overdue' => array(
						'a' => array(
							'schedule' => false,
							'args'     => array(),
						),
					),
				),
				self::NOW + 1800 => array(
					'perfcron_soon' => array(
						'b' => array(
							'schedule' => 'hourly',
							'interval' => 3600,
							'args'     => array(),
						),
					),
				),
				self::NOW + 7200 => array(
					'perfcron_later' => array(
						'c' => array(
							'schedule' => false,
							'args'     => array(),
						),
					),
				),
			)
		);

		$report = $this->report()->build( self::NOW );

		$this->assertSame( 'pass', $report['status'] );
		$this->assertSame( self::NOW - 60, $report['last_tick'] );
		$this->assertSame( 3, $report['events'] );
		$this->assertSame( 1, $report['overdue'] );
		$this->assertSame( 0, $report['paused'] );
		$this->assertSame( 0, $report['orphaned'] );
		$this->assertSame( self::NOW + 1800, $report['next_run'] );
		$this->assertNotSame( '', $report['next_run_local'] );
		$this->assertSame( array(), $report['problems'] );
	}

	public function test_stopped_cron_fails_and_names_the_cause_and_fix(): void {
		update_option( 'perfcron_last_tick', self::NOW - 3 * HOUR_IN_SECONDS );

		$report = $this->report()->build( self::NOW );

		$this->assertSame( 'fail', $report['status'] );
		$this->assertCount( 1, $report['problems'] );
		$this->assertSame( 'last_tick', $report['problems'][0]['id'] );
		$this->assertSame( 'fail', $report['problems'][0]['status'] );
		$this->assertNotSame( '', $report['problems'][0]['cause'] );
		$this->assertNotSame( '', $report['problems'][0]['fix'] );
	}

	public function test_no_recorded_tick_warns_and_reports_zero(): void {
		$report = $this->report()->build( self::NOW );

		$this->assertSame( 'warn', $report['status'] );
		$this->assertSame( 0, $report['last_tick'] );
		$this->assertSame( '', $report['last_tick_local'] );
		$this->assertSame( 0, $report['events'] );
		$this->assertNull( $report['next_run'] );
		$this->assertSame( '', $report['next_run_local'] );
	}

	public function test_paused_events_are_counted_and_not_the_next_run(): void {
		update_option( 'perfcron_last_tick', self::NOW - 60 );
		update_option( 'perfcron_paused_hooks', array( CronReader::pause_key( 'perfcron_paused', array() ) ) );
		$this->handle( 'perfcron_next' );
		_set_cron_array(
			array(
				self::NOW + 60   => array(
					'perfcron_paused' => array(
						'a' => array(
							'schedule' => false,
							'args'     => array(),
						),
					),
				),
				self::NOW + 9000 => array(
					'perfcron_next' => array(
						'b' => array(
							'schedule' => false,
							'args'     => array(),
						),
					),
				),
			)
		);

		$report = $this->report()->build( self::NOW );

		$this->assertSame( 1, $report['paused'] );
		$this->assertSame( self::NOW + 9000, $report['next_run'] );
	}
}
