<?php
/**
 * F7 missed schedule: find and publish missed future posts (SPEC §8 F7, §9 #9, §12 P6).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\MissedSchedule;
use WP_UnitTestCase;

/**
 * Covers MissedSchedule::find() and publish(). The clock is fixed, so the 300 s boundary is exact.
 */
class MissedScheduleTest extends WP_UnitTestCase {

	private const NOW = 1800000000;

	/**
	 * Run log.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Component under test.
	 *
	 * @var MissedSchedule
	 */
	private MissedSchedule $missed;

	public function set_up() {
		global $wpdb;
		parent::set_up();
		$this->log = new RunLog( $wpdb );
		// A real table, not the test suite's temporary one (see RunLogTest).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->missed = new MissedSchedule( $this->log, static fn(): int => self::NOW );
		// Stop core publishing the posts on its own: wp_insert_post schedules publish_future_post.
		remove_all_actions( 'publish_future_post' );
		register_post_type( 'perfcron_public', array( 'public' => true ) );
		register_post_type( 'perfcron_private', array( 'public' => false ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		unregister_post_type( 'perfcron_public' );
		unregister_post_type( 'perfcron_private' );
		parent::tear_down();
		// After the rollback: DROP TABLE commits, which would keep the test's writes.
		$this->log->drop_table();
	}

	/**
	 * A post stuck in "future", scheduled the given number of seconds before NOW.
	 *
	 * @param int    $seconds_late Seconds before NOW.
	 * @param string $post_type    Post type.
	 */
	private function future_post( int $seconds_late, string $post_type = 'post' ): int {
		$gmt = gmdate( 'Y-m-d H:i:s', self::NOW - $seconds_late );
		$id  = self::factory()->post->create(
			array(
				'post_type'     => $post_type,
				'post_title'    => 'Late by ' . $seconds_late,
				'post_status'   => 'future',
				'post_date'     => get_date_from_gmt( $gmt ),
				'post_date_gmt' => $gmt,
			)
		);
		// wp_insert_post publishes a date that is past on the real clock at once: keep it "future".
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'future' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- wp_update_post would transition the status.
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * Ids found by find().
	 *
	 * @return int[]
	 */
	private function found_ids(): array {
		return array_column( $this->missed->find(), 'id' );
	}

	public function test_exactly_300_seconds_is_not_missed_and_301_is(): void {
		$on_time = $this->future_post( 300 );
		$late    = $this->future_post( 301 );

		$ids = $this->found_ids();

		$this->assertNotContains( $on_time, $ids );
		$this->assertContains( $late, $ids );
	}

	public function test_finds_public_post_types_only(): void {
		$post    = $this->future_post( 600 );
		$page    = $this->future_post( 600, 'page' );
		$public  = $this->future_post( 600, 'perfcron_public' );
		$private = $this->future_post( 600, 'perfcron_private' );

		$ids = $this->found_ids();

		$this->assertContains( $post, $ids );
		$this->assertContains( $page, $ids );
		$this->assertContains( $public, $ids );
		$this->assertNotContains( $private, $ids );
	}

	public function test_items_are_shaped_and_oldest_first(): void {
		$newer = $this->future_post( 400 );
		$older = $this->future_post( 4000, 'page' );

		$items = $this->missed->find();

		$this->assertSame( array( $older, $newer ), array_column( $items, 'id' ) );
		$this->assertSame( 'Late by 4000', $items[0]['title'] );
		$this->assertSame( 'page', $items[0]['post_type'] );
		$this->assertSame( gmdate( 'c', self::NOW - 4000 ), $items[0]['scheduled_gmt'] );
		$this->assertSame( 4000, $items[0]['seconds_late'] );
		$this->assertStringContainsString( 'post=' . $older, $items[0]['edit_link'] );
	}

	public function test_find_returns_at_most_100(): void {
		for ( $i = 0; $i < 101; $i++ ) {
			$this->future_post( 1000 + $i );
		}

		$items = $this->missed->find();

		$this->assertCount( 100, $items );
		$this->assertSame( 1100, $items[0]['seconds_late'] );
	}

	public function test_publish_fires_the_normal_hooks_and_logs(): void {
		$id          = $this->future_post( 600 );
		$transitions = array();
		add_action(
			'transition_post_status',
			function ( $new_status, $old_status, $post ) use ( &$transitions ) {
				$transitions[] = array( $post->ID, $old_status, $new_status );
			},
			10,
			3
		);

		$results = $this->missed->publish( array( $id ) );

		$this->assertSame(
			array(
				array(
					'id'     => $id,
					'status' => 'published',
					'reason' => '',
				),
			),
			$results
		);
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertContains( array( $id, 'future', 'publish' ), $transitions );
		$row = $this->log->recent( 1 )[0];
		$this->assertSame( 'publish_future_post', $row['hook'] );
		$this->assertSame( 'core', $row['owner'] );
		$this->assertSame( 'ok', $row['status'] );
		$this->assertSame( 'missed_schedule', $row['context'] );
	}

	public function test_publish_checks_each_post_again_and_skips_with_a_reason(): void {
		$published = $this->future_post( 600 );
		wp_publish_post( $published );
		$private = $this->future_post( 600, 'perfcron_private' );
		$not_due = $this->future_post( 100 );
		$good    = $this->future_post( 600 );

		$results = $this->missed->publish( array( $published, $private, $not_due, 999999, $good ) );

		$this->assertSame(
			array( 'not_future', 'not_public', 'not_due', 'not_found', '' ),
			array_column( $results, 'reason' )
		);
		$this->assertSame( array( 'skipped', 'skipped', 'skipped', 'skipped', 'published' ), array_column( $results, 'status' ) );
		$this->assertSame( 'future', get_post_status( $private ) );
		$this->assertSame( 'future', get_post_status( $not_due ) );
		$this->assertCount( 1, $this->log->recent( 10 ) );
	}

	public function test_publish_handles_each_id_once(): void {
		$id = $this->future_post( 600 );

		$results = $this->missed->publish( array( $id, $id ) );

		$this->assertCount( 1, $results );
		$this->assertCount( 1, $this->log->recent( 10 ) );
	}

	public function test_multisite_finds_only_the_current_sites_posts(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		$here    = $this->future_post( 600 );
		$blog_id = self::factory()->blog->create();
		switch_to_blog( $blog_id );
		$this->future_post( 600 );
		restore_current_blog();

		$ids = $this->found_ids();

		$this->assertContains( $here, $ids );
		$this->assertCount( 1, $ids );
	}
}
