<?php
/**
 * SPEC §8 F7, §9 (MissedSchedule): find missed future posts, publish them through wp_publish_post, log each one.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\MissedSchedule;
use WP_UnitTestCase;

/**
 * Covers MissedSchedule::find() and MissedSchedule::publish().
 */
class MissedScheduleTest extends WP_UnitTestCase {

	/**
	 * Fixed "now", so the 300-second boundary is exact and cannot flap on a second tick.
	 *
	 * @var int
	 */
	private int $now = 1800000000;

	/**
	 * Run log behind the publish() log rows.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	public function set_up() {
		parent::set_up();
		global $wpdb;
		// Real table, as in RunLogTest: SHOW TABLES cannot see the suite's temporary tables everywhere.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log = new RunLog( $wpdb );
		$this->log->drop_table();
		$this->log->create_table();
		register_post_type( 'perfcron_public', array( 'public' => true ) );
		register_post_type( 'perfcron_private', array( 'public' => false ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		// Roll the posts back first: DDL commits implicitly, so dropping the table before the rollback would keep them.
		parent::tear_down();
		unregister_post_type( 'perfcron_public' );
		unregister_post_type( 'perfcron_private' );
		$this->log->drop_table();
	}

	/**
	 * A MissedSchedule on the fixed clock.
	 */
	private function missed(): MissedSchedule {
		return new MissedSchedule( $this->log, fn(): int => $this->now );
	}

	/**
	 * Create a post that is still `future` with a publish time $seconds_past before the fixed now.
	 * wp_insert_post() would turn a past `future` date into `publish`, so the status is set directly.
	 *
	 * @param string $post_type     Post type.
	 * @param int    $seconds_past  Seconds before $this->now (negative: later).
	 * @param string $title         Post title.
	 */
	private function future_post( string $post_type, int $seconds_past, string $title = 'Scheduled' ): int {
		$id = self::factory()->post->create(
			array(
				'post_type'   => $post_type,
				'post_status' => 'draft',
				'post_title'  => $title,
			)
		);
		$this->set_schedule( $id, $this->now - $seconds_past );
		return $id;
	}

	/**
	 * Set a post to `future` with the given GMT publish time.
	 *
	 * @param int $id        Post ID.
	 * @param int $timestamp Publish time.
	 */
	private function set_schedule( int $id, int $timestamp ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- wp_insert_post() would turn a past `future` date into `publish`.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_status'   => 'future',
				'post_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $timestamp ) ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $timestamp ),
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
	}

	/**
	 * IDs in a find() result.
	 *
	 * @param array<int, array<string, mixed>> $found Result of find().
	 * @return int[]
	 */
	private function ids( array $found ): array {
		return array_map( 'intval', array_column( $found, 'id' ) );
	}

	public function test_a_post_exactly_300_seconds_late_is_not_missed_and_301_is(): void {
		$at_300 = $this->future_post( 'post', 300, 'exactly five minutes' );
		$at_301 = $this->future_post( 'post', 301, 'one second more' );

		$this->assertSame( array( $at_301 ), $this->ids( $this->missed()->find() ) );
		$this->assertNotContains( $at_300, $this->ids( $this->missed()->find() ) );
	}

	public function test_future_posts_not_yet_due_are_not_missed(): void {
		$this->future_post( 'post', -3600 );
		$this->assertSame( array(), $this->missed()->find() );
	}

	public function test_boundary_holds_in_a_non_utc_site_timezone(): void {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$at_300 = $this->future_post( 'post', 300 );
		$at_301 = $this->future_post( 'post', 301 );

		$this->assertSame( array( $at_301 ), $this->ids( $this->missed()->find() ) );
		$this->assertNotContains( $at_300, $this->ids( $this->missed()->find() ) );
	}

	public function test_finds_every_public_post_type_and_no_others(): void {
		$post    = $this->future_post( 'post', 600 );
		$custom  = $this->future_post( 'perfcron_public', 600 );
		$private = $this->future_post( 'perfcron_private', 600 );

		$ids = $this->ids( $this->missed()->find() );
		$this->assertContains( $post, $ids );
		$this->assertContains( $custom, $ids );
		$this->assertNotContains( $private, $ids );
	}

	public function test_oldest_first_and_at_most_100(): void {
		$oldest = $this->future_post( 'post', 100000 );
		for ( $i = 0; $i < 100; $i++ ) {
			$this->future_post( 'post', 1000 + $i );
		}

		$found = $this->missed()->find();
		$this->assertCount( 100, $found );
		$this->assertSame( $oldest, (int) $found[0]['id'] );
		$late = array_column( $found, 'seconds_late' );
		$this->assertSame( 100000, $late[0] );
		$this->assertSame( 1001, $late[99], 'The 101st, least late post is the one dropped.' );
		$newest_first = $late;
		rsort( $newest_first );
		$this->assertSame( $newest_first, $late, 'Most late first, i.e. oldest first.' );
	}

	public function test_each_item_has_title_type_schedule_lateness_and_edit_link(): void {
		$id = $this->future_post( 'post', 900, 'Launch day' );

		$item = $this->missed()->find()[0];
		$this->assertSame( $id, $item['id'] );
		$this->assertSame( 'Launch day', $item['title'] );
		$this->assertSame( 'post', $item['post_type'] );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', $this->now - 900 ), $item['scheduled'] );
		$this->assertSame( 900, $item['seconds_late'] );
		$this->assertStringContainsString( 'post.php?post=' . $id, $item['edit_link'] );
	}

	public function test_publish_uses_wp_publish_post_so_the_normal_hooks_fire(): void {
		$id   = $this->future_post( 'post', 900 );
		$seen = array();
		add_action(
			'transition_post_status',
			function ( $to, $from, $post ) use ( &$seen, $id ): void {
				if ( $post->ID === $id ) {
					$seen[] = array( $from, $to );
				}
			},
			10,
			3
		);
		$promoted = array();
		add_action(
			'future_to_publish',
			function ( $post ) use ( &$promoted, $id ): void {
				if ( $post->ID === $id ) {
					$promoted[] = $id;
				}
			}
		);

		$results = $this->missed()->publish( array( $id ) );

		$this->assertSame(
			array(
				array(
					'id'     => $id,
					'status' => 'published',
					'reason' => null,
				),
			),
			$results
		);
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertContains( array( 'future', 'publish' ), $seen );
		$this->assertSame( array( $id ), $promoted );
	}

	public function test_each_published_post_gets_a_log_row(): void {
		$first  = $this->future_post( 'post', 900 );
		$second = $this->future_post( 'perfcron_public', 1200 );

		$this->missed()->publish( array( $first, $second ) );

		$rows = $this->log->recent( 10 );
		$this->assertCount( 2, $rows );
		foreach ( $rows as $row ) {
			$this->assertSame( 'publish_future_post', $row['hook'] );
			$this->assertSame( 'core', $row['owner'] );
			$this->assertSame( 'ok', $row['status'] );
			$this->assertSame( 'missed_schedule', $row['context'] );
		}
	}

	public function test_a_post_published_meanwhile_is_skipped_with_a_reason(): void {
		$id = $this->future_post( 'post', 900 );
		$this->missed()->find();
		wp_publish_post( $id );

		$results = $this->missed()->publish( array( $id ) );

		$this->assertSame( 'skipped', $results[0]['status'] );
		$this->assertSame( 'not_scheduled', $results[0]['reason'] );
		$this->assertSame( array(), $this->log->recent( 10 ) );
	}

	public function test_a_post_rescheduled_into_the_future_or_inside_the_grace_period_is_skipped(): void {
		$future = $this->future_post( 'post', 900 );
		$inside = $this->future_post( 'post', 900 );
		$this->set_schedule( $future, $this->now + 3600 );
		$this->set_schedule( $inside, $this->now - 300 );

		$results = $this->missed()->publish( array( $future, $inside ) );

		$this->assertSame( 'not_missed', $results[0]['reason'] );
		$this->assertSame( 'not_missed', $results[1]['reason'] );
		$this->assertSame( 'future', get_post_status( $future ) );
		$this->assertSame( 'future', get_post_status( $inside ) );
	}

	public function test_non_public_types_and_unknown_ids_are_skipped(): void {
		$private = $this->future_post( 'perfcron_private', 900 );

		$results = $this->missed()->publish( array( $private, 987654 ) );

		$this->assertSame( 'not_public', $results[0]['reason'] );
		$this->assertSame( 'not_found', $results[1]['reason'] );
		$this->assertSame( 'future', get_post_status( $private ) );
		$this->assertSame( array(), $this->log->recent( 10 ) );
	}

	public function test_find_on_multisite_sees_only_the_current_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		$here       = $this->future_post( 'post', 900 );
		$other_site = self::factory()->blog->create();

		switch_to_blog( $other_site );
		$there = $this->future_post( 'post', 900 );
		$found = $this->ids( $this->missed()->find() );
		restore_current_blog();

		$this->assertSame( array( $there ), $found );
		$this->assertSame( array( $here ), $this->ids( $this->missed()->find() ) );
	}
}
