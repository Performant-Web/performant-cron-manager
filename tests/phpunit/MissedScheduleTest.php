<?php
/**
 * SPEC §8 F7, §12 P6: find missed `future` posts of every public post type and publish them through wp_publish_post.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\MissedSchedule;
use WP_UnitTestCase;

/**
 * Real posts in the test database; the run log is a real table.
 */
class MissedScheduleTest extends WP_UnitTestCase {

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
		// A real table, not the test suite's temporary one (see SafeRunnerRouteTest).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->missed = new MissedSchedule( $this->log );

		register_post_type( 'perfcron_public', array( 'public' => true ) );
		register_post_type( 'perfcron_private', array( 'public' => false ) );
		// The edit link is only given to a user who can edit the post.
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
	 * A `future` post whose GMT date is $seconds_ago in the past (negative: in the future).
	 *
	 * Status set afterwards: wp_insert_post() would publish a past-dated `future` post at once, and this is
	 * the state a site is in when the publish event never ran.
	 *
	 * @param int    $seconds_ago Seconds since the scheduled time.
	 * @param string $post_type   Post type.
	 * @param string $title       Title; by default "Missed <seconds>".
	 */
	private function missed_post( int $seconds_ago, string $post_type = 'post', string $title = '' ): int {
		global $wpdb;
		$gmt = gmdate( 'Y-m-d H:i:s', time() - $seconds_ago );
		$id  = self::factory()->post->create(
			array(
				'post_type'     => $post_type,
				'post_status'   => 'draft',
				'post_title'    => '' !== $title ? $title : "Missed {$seconds_ago}",
				'post_date'     => get_date_from_gmt( $gmt ),
				'post_date_gmt' => $gmt,
			)
		);
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'future' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * IDs from find().
	 *
	 * @return int[]
	 */
	private function found_ids(): array {
		return array_column( $this->missed->find(), 'id' );
	}

	public function test_300_seconds_late_is_not_missed_and_301_is(): void {
		$on_time = $this->missed_post( 300 );
		$late    = $this->missed_post( 301 );

		$ids = $this->found_ids();

		$this->assertNotContains( $on_time, $ids );
		$this->assertContains( $late, $ids );
	}

	public function test_future_posts_not_yet_due_are_not_missed(): void {
		$this->missed_post( -3600 );

		$this->assertSame( array(), $this->missed->find() );
	}

	public function test_public_custom_post_types_are_found_and_non_public_are_not(): void {
		$public  = $this->missed_post( 600, 'perfcron_public' );
		$private = $this->missed_post( 600, 'perfcron_private' );
		$page    = $this->missed_post( 600, 'page' );

		$ids = $this->found_ids();

		$this->assertContains( $public, $ids );
		$this->assertContains( $page, $ids );
		$this->assertNotContains( $private, $ids );
	}

	public function test_items_are_oldest_first_with_the_fields_the_screen_needs(): void {
		$newer = $this->missed_post( 600 );
		$older = $this->missed_post( 7200 );

		$items = $this->missed->find();

		$this->assertSame( array( $older, $newer ), array_column( $items, 'id' ) );
		$item = $items[0];
		$this->assertSame( 'Missed 7200', $item['title'] );
		$this->assertSame( 'post', $item['post_type'] );
		$this->assertSame( gmdate( 'c', strtotime( get_post( $older )->post_date_gmt . ' UTC' ) ), $item['scheduled_gmt'] );
		$this->assertEqualsWithDelta( 7200, $item['seconds_late'], 5 );
		$this->assertStringContainsString( 'post=' . $older, $item['edit_link'] );
	}

	public function test_find_returns_at_most_100(): void {
		for ( $i = 0; $i < 101; $i++ ) {
			$this->missed_post( 1000 + $i );
		}

		$this->assertCount( 100, $this->missed->find() );
	}

	public function test_publish_fires_the_normal_hooks_and_logs_the_post(): void {
		$id          = $this->missed_post( 900 );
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
		$published = $this->missed_post( 900 );
		wp_publish_post( $published );
		$not_due = $this->missed_post( 60 );
		$private = $this->missed_post( 900, 'perfcron_private' );
		$ok      = $this->missed_post( 900 );

		$results = $this->missed->publish( array( $published, $not_due, $private, 999999, $ok ) );

		$this->assertSame(
			array(
				$published => 'not_scheduled',
				$not_due   => 'not_due',
				$private   => 'not_public',
				999999     => 'not_found',
				$ok        => '',
			),
			array_column( $results, 'reason', 'id' )
		);
		$this->assertSame( array( 'skipped', 'skipped', 'skipped', 'skipped', 'published' ), array_column( $results, 'status' ) );
		$this->assertSame( 'future', get_post_status( $not_due ) );
		$this->assertSame( 'future', get_post_status( $private ) );
		$this->assertCount( 1, $this->log->recent( 10 ), 'Only the published post is logged.' );
	}

	public function test_find_sees_only_the_current_sites_posts(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		$this->missed_post( 900, 'post', 'Here' );
		$site_id = self::factory()->blog->create();
		switch_to_blog( $site_id );
		$this->missed_post( 900, 'post', 'There' );
		restore_current_blog();

		// Titles, not IDs: each site has its own posts table, so IDs can repeat across sites.
		$this->assertSame( array( 'Here' ), array_column( $this->missed->find(), 'title' ) );
	}
}
