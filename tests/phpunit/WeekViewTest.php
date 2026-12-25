<?php
/**
 * F13 WeekView, the coming-week half (SPEC §8 F13).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\WeekView;
use WP_UnitTestCase;

/**
 * Covers WeekView::upcoming().
 */
class WeekViewTest extends WP_UnitTestCase {

	/**
	 * Clean cron array, UTC site.
	 */
	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
		update_option( 'timezone_string', 'UTC' );
		delete_option( 'perfcron_paused_hooks' );
		add_filter(
			'cron_schedules', // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- a 5-minute schedule is the point of the test.
			static fn( $s ) => $s + array(
				'five_min' => array(
					'interval' => 300,
					'display'  => 'Every 5 minutes',
				),
			)
		);
	}

	/**
	 * Adds an event straight to the cron array.
	 *
	 * @param string    $hook     Hook.
	 * @param int       $time     Timestamp.
	 * @param int|false $interval Interval or false.
	 */
	private function add( string $hook, int $time, $interval = false ): void {
		$cron = _get_cron_array();
		$cron[ $time ][ $hook ][ md5( serialize( array() ) ) ] = array( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			'schedule' => false === $interval ? false : ( 300 === $interval ? 'five_min' : 'daily' ),
			'args'     => array(),
			'interval' => $interval,
		);
		ksort( $cron );
		_set_cron_array( $cron );
	}

	/**
	 * The view under test, run at $now.
	 *
	 * @param int $now Now.
	 * @return array<int, array<string, mixed>>
	 */
	private function run_at( int $now ): array {
		return ( new WeekView( new CronReader(), new OwnerResolver() ) )->upcoming( $now );
	}

	/**
	 * Daily event: once per day group, 7 groups.
	 */
	public function test_daily_event_appears_seven_times(): void {
		$now = gmmktime( 0, 0, 0, 6, 1, 2030 );
		$this->add( 'my_daily', $now + 3 * HOUR_IN_SECONDS, DAY_IN_SECONDS );
		$groups = $this->run_at( $now );
		$this->assertCount( 7, $groups );
		foreach ( $groups as $group ) {
			$this->assertCount( 1, $group['events'] );
			$this->assertSame( array(), $group['more'] );
			$this->assertSame( '03:00', wp_date( 'H:i', $group['events'][0]['timestamp'] ) );
		}
		$this->assertSame( '2030-06-01', $groups[0]['day'] );
		$this->assertSame( 'Once Daily', $groups[0]['events'][0]['recurrence'] );
	}

	/**
	 * A 5-minute event: 50 lines, the rest counted.
	 */
	public function test_five_minute_event_is_capped_at_fifty(): void {
		$now = gmmktime( 0, 0, 0, 6, 1, 2030 );
		$this->add( 'busy', $now + 60, 300 );
		$groups = $this->run_at( $now );
		$lines  = 0;
		$more   = 0;
		foreach ( $groups as $group ) {
			$lines += count( $group['events'] );
			foreach ( $group['more'] as $m ) {
				$this->assertSame( 'busy', $m['hook'] );
				$more += $m['count'];
			}
		}
		$this->assertSame( 50, $lines );
		$this->assertSame( 2016 - 50, $more );
	}

	/**
	 * Twelve busy hooks stop at 500 lines; the rest is counted.
	 */
	public function test_total_cap_of_500(): void {
		$now = gmmktime( 0, 0, 0, 6, 1, 2030 );
		for ( $i = 0; $i < 12; $i++ ) {
			$this->add( "busy_$i", $now + 60 + $i, 300 );
		}
		$groups = $this->run_at( $now );
		$lines  = 0;
		$more   = 0;
		foreach ( $groups as $group ) {
			$lines += count( $group['events'] );
			foreach ( $group['more'] as $m ) {
				$more += $m['count'];
			}
		}
		$this->assertSame( 500, $lines );
		$this->assertSame( 12 * 2016 - 500, $more );

		// busy_0 has 288 runs a day: its lines plus its "more" count fill every day group, and the days with no lines keep their group.
		$this->assertCount( 7, $groups );
		$per_day = array();
		foreach ( $groups as $group ) {
			$listed    = count( array_filter( $group['events'], static fn( array $line ) => 'busy_0' === $line['hook'] ) );
			$cut       = array_sum( array_column( array_filter( $group['more'], static fn( array $m ) => 'busy_0' === $m['hook'] ), 'count' ) );
			$per_day[] = $listed + $cut;
		}
		$this->assertSame( array_fill( 0, 7, 288 ), $per_day );
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->assertSame( array(), $groups[ $i ]['events'] );
		}
	}

	/**
	 * Paused flag and the overdue group.
	 */
	public function test_paused_and_overdue(): void {
		$now = gmmktime( 12, 0, 0, 6, 1, 2030 );
		$this->add( 'later', $now + 3600 );
		update_option( 'perfcron_paused_hooks', array( CronReader::pause_key( 'later', array() ) ) );
		add_action( 'late', '__return_true' ); // A hook with no callback is orphaned, not overdue.
		$this->add( 'late', $now - 20 * MINUTE_IN_SECONDS );
		$groups = $this->run_at( $now );
		$this->assertSame( 'overdue', $groups[0]['day'] );
		$this->assertTrue( $groups[0]['events'][0]['overdue'] );
		$this->assertSame( 'late', $groups[0]['events'][0]['hook'] );
		$this->assertSame( '2030-06-01', $groups[1]['day'] );
		$this->assertTrue( $groups[1]['events'][0]['paused'] );
	}

	/**
	 * DST change: seven distinct dates.
	 */
	public function test_dst_change_keeps_seven_dates(): void {
		update_option( 'timezone_string', 'America/Toronto' );
		$now = ( new \DateTimeImmutable( '2030-11-02 00:30:00', new \DateTimeZone( 'America/Toronto' ) ) )->getTimestamp();
		$this->add( 'daily', $now + HOUR_IN_SECONDS, DAY_IN_SECONDS );
		$days = array_column( $this->run_at( $now ), 'day' );
		$this->assertSame( array( '2030-11-02', '2030-11-03', '2030-11-04', '2030-11-05', '2030-11-06', '2030-11-07', '2030-11-08' ), $days );
	}

	/**
	 * Nothing scheduled, nothing written.
	 */
	public function test_empty_and_read_only(): void {
		$now = gmmktime( 0, 0, 0, 6, 1, 2030 );
		$this->add( 'far', $now + 30 * DAY_IN_SECONDS );
		$before = _get_cron_array();
		$this->assertSame( array(), $this->run_at( $now ) );
		$this->assertSame( $before, _get_cron_array() );
	}

	/**
	 * Store a failed run at a UTC time.
	 *
	 * @param RunLog $log    Log.
	 * @param string $hook   Hook.
	 * @param int    $at     Unix time.
	 * @param string $status Status.
	 * @param string $error  Error.
	 */
	private function run_row( RunLog $log, string $hook, int $at, string $status = 'failed', string $error = 'boom' ): void {
		$log->record(
			array(
				'run_id'     => 'abcdef0123456789',
				'hook'       => $hook,
				'owner'      => 'my-plugin',
				'started_at' => gmdate( 'Y-m-d H:i:s', $at ),
				'status'     => $status,
				'error'      => 'failed' === $status ? $error : null,
				'context'    => 'cron',
			)
		);
	}

	/**
	 * A log on a real table.
	 */
	private function real_log(): RunLog {
		global $wpdb;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$log = new RunLog( $wpdb );
		$log->drop_table();
		$log->create_table();
		return $log;
	}

	public function test_failures_group_by_day_and_leave_out_other_rows(): void {
		$log = $this->real_log();
		$now = gmmktime( 12, 0, 0, 6, 10, 2030 );
		$this->run_row( $log, 'h', $now - DAY_IN_SECONDS - 100, 'failed', "first\nsecond" );
		$this->run_row( $log, 'h', $now - DAY_IN_SECONDS, 'failed', "newest yesterday\nmore" );
		$this->run_row( $log, 'h', $now - 100, 'failed', 'today' );
		$this->run_row( $log, 'h', $now - 8 * DAY_IN_SECONDS, 'failed', 'old' );
		$this->run_row( $log, 'h', $now - 50, 'ok' );
		$this->run_row( $log, 'h', $now - 40, 'skipped' );
		$groups = ( new WeekView( new CronReader(), new OwnerResolver(), $log ) )->failures( $now );
		$log->drop_table();
		$log->create_table();
		$this->assertCount( 2, $groups );
		$this->assertSame( '2030-06-10', $groups[0]['day'] );
		$this->assertSame( 1, $groups[0]['hooks'][0]['count'] );
		$this->assertSame( 'today', $groups[0]['hooks'][0]['last_error'] );
		$this->assertSame( '2030-06-09', $groups[1]['day'] );
		$this->assertSame( 2, $groups[1]['hooks'][0]['count'] );
		$this->assertSame( 'newest yesterday', $groups[1]['hooks'][0]['last_error'] );
	}

	public function test_a_late_failure_stays_in_its_site_time_day_across_dst(): void {
		update_option( 'timezone_string', 'America/Toronto' );
		$log  = $this->real_log();
		$zone = new \DateTimeZone( 'America/Toronto' );
		// DST ended 2030-11-03; 23:30 on the 3rd is 04:30 UTC on the 4th.
		$late = ( new \DateTimeImmutable( '2030-11-03 23:30:00', $zone ) )->getTimestamp();
		$now  = ( new \DateTimeImmutable( '2030-11-05 10:00:00', $zone ) )->getTimestamp();
		$this->run_row( $log, 'late', $late );
		$groups = ( new WeekView( new CronReader(), new OwnerResolver(), $log ) )->failures( $now );
		$log->drop_table();
		$log->create_table();
		$this->assertCount( 1, $groups );
		$this->assertSame( '2030-11-03', $groups[0]['day'] );
	}

	/**
	 * A local date and time as a Unix time.
	 *
	 * @param string        $when Local date and time.
	 * @param \DateTimeZone $zone Zone.
	 */
	private function local( string $when, \DateTimeZone $zone ): int {
		return ( new \DateTimeImmutable( $when, $zone ) )->getTimestamp();
	}

	/**
	 * Each one-off event's site-time day, by hook.
	 *
	 * @param int $now Now.
	 * @return array<string, string>
	 */
	private function day_of_each( int $now ): array {
		$found = array();
		foreach ( $this->run_at( $now ) as $group ) {
			foreach ( $group['events'] as $line ) {
				$found[ $line['hook'] ] = $group['day'];
			}
		}
		ksort( $found );
		return $found;
	}

	/**
	 * Toronto 2031-03-09 is a 23-hour day: events either side of each midnight land on their own date.
	 */
	public function test_day_boundaries_on_a_23_hour_day(): void {
		update_option( 'timezone_string', 'America/Toronto' );
		$zone = new \DateTimeZone( 'America/Toronto' );
		$now  = $this->local( '2031-03-08 00:00:00', $zone );
		$this->add( 'before_midnight', $this->local( '2031-03-08 23:59:59', $zone ) );
		$this->add( 'midnight', $this->local( '2031-03-09 00:00:00', $zone ) );
		$this->add( 'late_day', $this->local( '2031-03-09 23:59:59', $zone ) );
		$this->add( 'next_midnight', $this->local( '2031-03-10 00:00:00', $zone ) );
		$this->assertSame(
			array(
				'before_midnight' => '2031-03-08',
				'late_day'        => '2031-03-09',
				'midnight'        => '2031-03-09',
				'next_midnight'   => '2031-03-10',
			),
			$this->day_of_each( $now )
		);
	}

	/**
	 * Toronto 2030-11-03 is a 25-hour day: the same boundary check.
	 */
	public function test_day_boundaries_on_a_25_hour_day(): void {
		update_option( 'timezone_string', 'America/Toronto' );
		$zone = new \DateTimeZone( 'America/Toronto' );
		$now  = $this->local( '2030-11-02 00:00:00', $zone );
		$this->add( 'before_midnight', $this->local( '2030-11-02 23:59:59', $zone ) );
		$this->add( 'midnight', $this->local( '2030-11-03 00:00:00', $zone ) );
		$this->add( 'late_day', $this->local( '2030-11-03 23:59:59', $zone ) );
		$this->add( 'next_midnight', $this->local( '2030-11-04 00:00:00', $zone ) );
		$this->assertSame(
			array(
				'before_midnight' => '2030-11-02',
				'late_day'        => '2030-11-03',
				'midnight'        => '2030-11-03',
				'next_midnight'   => '2030-11-04',
			),
			$this->day_of_each( $now )
		);
	}

	/**
	 * A manual offset (no zone name, gmt_offset -5): a second either side of site-time midnight.
	 */
	public function test_day_boundaries_with_manual_offset_minus_five(): void {
		$this->check_manual_offset( -5 );
	}

	/**
	 * A manual offset (no zone name, gmt_offset 5.5): a second either side of site-time midnight.
	 */
	public function test_day_boundaries_with_manual_offset_plus_five_and_a_half(): void {
		$this->check_manual_offset( 5.5 );
	}

	/**
	 * Events a second either side of site-time midnight under a manual offset.
	 *
	 * @param float $offset gmt_offset, in hours.
	 */
	private function check_manual_offset( float $offset ): void {
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', $offset );
		$zone = wp_timezone();
		$now  = $this->local( '2030-06-01 00:00:00', $zone );
		$this->add( 'next_midnight', $this->local( '2030-06-02 00:00:00', $zone ) );
		$this->add( 'before_midnight', $this->local( '2030-06-01 23:59:59', $zone ) );
		$this->assertSame(
			array(
				'before_midnight' => '2030-06-01',
				'next_midnight'   => '2030-06-02',
			),
			$this->day_of_each( $now )
		);
	}
}
