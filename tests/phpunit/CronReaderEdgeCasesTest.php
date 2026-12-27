<?php
/**
 * SPEC §12 edge cases for the Events list: a DST change in the site timezone, a deactivated
 * plugin's past events, and 10,000 events (#171).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Cli\EventRows;
use Performant\CronManager\Cli\Format;
use Performant\CronManager\CronReader;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\Tests\Fixtures\Builder;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/Builder.php';

/**
 * Covers CronReader and the CLI rows on the edge cases production sites have.
 */
class CronReaderEdgeCasesTest extends WP_UnitTestCase {

	// Either side of Europe/Berlin's 2027 spring change at 01:00 UTC (CET +1 to CEST +2).
	public const BEFORE_DST = 1806193800; // 2027-03-28 00:30 UTC.
	public const AFTER_DST  = 1806197400; // 2027-03-28 01:30 UTC.

	private const FIXTURE_HOOK = 'perfcron_fixture_reminders_send';

	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
	}

	public function tear_down() {
		remove_all_actions( self::FIXTURE_HOOK );
		parent::tear_down();
	}

	public function test_dst_constants_are_the_utc_times_the_issue_names(): void {
		$this->assertSame( '2027-03-28 00:30', gmdate( 'Y-m-d H:i', self::BEFORE_DST ) );
		$this->assertSame( '2027-03-28 01:30', gmdate( 'Y-m-d H:i', self::AFTER_DST ) );
	}

	public function test_cli_rows_show_local_times_either_side_of_a_dst_change(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		wp_schedule_single_event( self::BEFORE_DST, 'perfcron_test_dst', array( 'before' ) );
		wp_schedule_single_event( self::AFTER_DST, 'perfcron_test_dst', array( 'after' ) );

		$rows = iterator_to_array( ( new EventRows( new CronReader(), new OwnerResolver() ) )->rows(), false );

		$this->assertSame( '2027-03-28 01:30:00 CET', $rows[0]['next_run'] );
		$this->assertSame( '2027-03-28 03:30:00 CEST', $rows[1]['next_run'] );
		$this->assertSame( self::BEFORE_DST, $rows[0]['timestamp'], 'The local time is display only: the stored time stays UTC.' );
	}

	public function test_the_relative_phrase_does_not_move_with_the_dst_change(): void {
		$now = self::BEFORE_DST - 2 * HOUR_IN_SECONDS;
		update_option( 'timezone_string', 'UTC' );
		$utc = array( Format::relative( self::BEFORE_DST, $now ), Format::relative( self::AFTER_DST, $now ) );
		update_option( 'timezone_string', 'Europe/Berlin' );
		$berlin = array( Format::relative( self::BEFORE_DST, $now ), Format::relative( self::AFTER_DST, $now ) );

		$this->assertSame( array( 'in 2 hours', 'in 3 hours' ), $berlin, 'One real hour apart, though the wall clock jumps two.' );
		$this->assertSame( $utc, $berlin );
	}

	/**
	 * #37: a plugin that adds its callback only on admin_init has no callback in a front-end cron
	 * request. The event is live, so it must not read as orphaned (or offer Remove as orphaned).
	 */
	public function test_a_handler_added_only_on_admin_init_does_not_read_as_orphaned(): void {
		$register = static function (): void {
			add_action( self::FIXTURE_HOOK, '__return_null' );
		};
		add_action( 'admin_init', $register );
		wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::FIXTURE_HOOK );
		remove_action( 'admin_init', $register );

		// No admin request here: admin_init never fires, as in a cron request.
		$events = ( new CronReader() )->matching( new OwnerResolver(), time() );

		$this->assertCount( 1, $events );
		$this->assertSame( 'Handler not seen on this request', $events[0]['owner']['label'], 'Must not claim nothing handles it.' );
	}

	/**
	 * A plugin schedules a recurring event, is deactivated (its file no longer loads, so its
	 * callback is gone), and the event's time passes by an hour.
	 */
	public function test_a_deactivated_plugins_past_event_is_orphaned_not_overdue(): void {
		add_action( self::FIXTURE_HOOK, '__return_null' );
		wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::FIXTURE_HOOK );
		$reader = new CronReader();
		$this->assertSame( array( 'scheduled' ), array_column( $reader->matching( new OwnerResolver(), time() ), 'status' ), 'While the plugin is active.' );

		remove_all_actions( self::FIXTURE_HOOK ); // Deactivated: the next request doesn't load it.
		$now = time() + MINUTE_IN_SECONDS + HOUR_IN_SECONDS;

		$events = $reader->matching( new OwnerResolver(), $now );
		$this->assertCount( 1, $events );
		$this->assertSame( 'orphaned', $events[0]['status'] );
		$this->assertSame( 'orphaned', $events[0]['owner']['type'] );

		foreach ( array( 'orphaned', 'overdue', 'scheduled', 'paused' ) as $status ) {
			$found = count( $reader->matching( new OwnerResolver(), $now, $status ) );
			$this->assertSame( 'orphaned' === $status ? 1 : 0, $found, "Status filter \"$status\"." );
		}
	}

	public function test_owner_filter_on_ten_thousand_events_matches_a_manual_count(): void {
		$builder = new Builder();
		$this->assertSame( 10000, $builder->cron_events( 10000 ) );
		// One fixture hook gets a core callback, so there are two owner types to count.
		add_action( 'fixture_cache_preload', '__return_null' );

		$manual = array(
			'core'     => 0,
			'orphaned' => 0,
		);
		foreach ( _get_cron_array() as $hooks ) {
			foreach ( $hooks as $hook => $events ) {
				$manual[ 'fixture_cache_preload' === $hook ? 'core' : 'orphaned' ] += count( $events );
			}
		}

		$reader = new CronReader();
		$owners = new OwnerResolver();
		$this->assertGreaterThan( 0, $manual['core'] );
		$this->assertSame( 10000, count( $reader->matching( $owners, time() ) ) );
		$this->assertSame( $manual['core'], count( $reader->matching( $owners, time(), '', 'core' ) ) );
		$this->assertSame( $manual['orphaned'], count( $reader->matching( $owners, time(), '', 'orphaned' ) ) );
		remove_action( 'fixture_cache_preload', '__return_null' );
		$builder->reset();
	}
}
