<?php
/**
 * SPEC §8 F7, §12 P6: missed `future` posts are found and published through wp_publish_post.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\MissedSchedule;
use WP_UnitTestCase;

/**
 * Find and publish against real posts; the clock is passed in so the boundary is exact.
 */
class MissedScheduleTest extends WP_UnitTestCase {

	/**
	 * The clock for find() and publish(), fixed when the test starts.
	 *
	 * @var int
	 */
	private int $now;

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
		$this->now = time();
		$this->log = new RunLog( $wpdb );
		// A real table, not the test suite's temporary one (see SafeRunnerRouteTest).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->missed = new MissedSchedule( $this->log );
		register_post_type( 'perfcron_private', array( 'public' => false ) );
		register_post_type( 'perfcron_book', array( 'public' => true ) );
	}

	public function tear_down() {
		unregister_post_type( 'perfcron_private' );
		unregister_post_type( 'perfcron_book' );
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * A scheduled post whose time was some seconds before the test's clock.
	 *
	 * @param int    $seconds_late Seconds before the clock.
	 * @param string $post_type    Post type.
	 */
	private function future_post( int $seconds_late, string $post_type = 'post' ): int {
		$gmt = gmdate( 'Y-m-d H:i:s', $this->now - $seconds_late );
		// wp_insert_post would publish a past-dated `future` post at once, so the status is set after.
		$id = self::factory()->post->create(
			array(
				'post_type'     => $post_type,
				'post_status'   => 'draft',
				'post_title'    => "Late by {$seconds_late}",
				'post_date'     => get_date_from_gmt( $gmt ),
				'post_date_gmt' => $gmt,
			)
		);
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'future' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * The ids find() returns.
	 *
	 * @return int[]
	 */
	private function found_ids(): array {
		return array_column( $this->missed->find( $this->now ), 'id' );
	}

	public function test_300_seconds_late_is_not_missed_301_is(): void {
		$on_time = $this->future_post( 300 );
		$late    = $this->future_post( 301 );

		$this->assertSame( array( $late ), $this->found_ids() );
		$this->assertNotContains( $on_time, $this->found_ids() );
	}

	public function test_item_shape(): void {
		$id = $this->future_post( 3600 );
		// get_edit_post_link() is empty for a user who can't edit the post.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$item = $this->missed->find( $this->now )[0];

		$this->assertSame( $id, $item['id'] );
		$this->assertSame( 'Late by 3600', $item['title'] );
		$this->assertSame( 'post', $item['post_type'] );
		$this->assertSame( gmdate( 'c', $this->now - 3600 ), $item['scheduled_gmt'] );
		$this->assertSame( 3600, $item['seconds_late'] );
		$this->assertStringContainsString( "post={$id}", $item['edit_link'] );
	}

	public function test_public_types_only_oldest_first(): void {
		$book   = $this->future_post( 400, 'perfcron_book' );
		$page   = $this->future_post( 900, 'page' );
		$hidden = $this->future_post( 9000, 'perfcron_private' );
		$post   = $this->future_post( 600 );

		$this->assertSame( array( $page, $post, $book ), $this->found_ids() );
		$this->assertNotContains( $hidden, $this->found_ids() );
	}

	public function test_published_and_draft_posts_are_not_missed(): void {
		$id = $this->future_post( 1000 );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( array(), $this->found_ids() );
	}

	public function test_at_most_100_are_returned(): void {
		for ( $i = 0; $i < 101; $i++ ) {
			$this->future_post( 1000 + $i );
		}

		$found = $this->missed->find( $this->now );

		$this->assertCount( 100, $found );
		$this->assertSame( 1100, $found[0]['seconds_late'] );
	}

	public function test_publish_fires_core_hooks_and_logs(): void {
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

		$results = $this->missed->publish( array( $id ), $this->now );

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
		$rows = $this->log->recent( 5 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'publish_future_post', $rows[0]['hook'] );
		$this->assertSame( 'core', $rows[0]['owner'] );
		$this->assertSame( 'ok', $rows[0]['status'] );
		$this->assertSame( 'missed_schedule', $rows[0]['context'] );
	}

	public function test_publish_checks_each_post_again(): void {
		$published = $this->future_post( 600 );
		wp_publish_post( $published );
		$not_due = $this->future_post( 300 );
		$hidden  = $this->future_post( 600, 'perfcron_private' );
		$missed  = $this->future_post( 600 );

		$results = $this->missed->publish( array( $published, $not_due, $hidden, 999999, $missed ), $this->now );

		$this->assertSame(
			array( 'not_future', 'not_due', 'not_public', 'not_found', '' ),
			array_column( $results, 'reason' )
		);
		$this->assertSame( array( 'skipped', 'skipped', 'skipped', 'skipped', 'published' ), array_column( $results, 'status' ) );
		$this->assertSame( 'future', get_post_status( $not_due ) );
		$this->assertSame( 'future', get_post_status( $hidden ) );
		$this->assertCount( 1, $this->log->recent( 10 ) );
	}

	/**
	 * Each site has its own posts table; find() reads only the current one.
	 *
	 * @group ms-required
	 */
	public function test_find_sees_only_the_current_sites_posts(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		$here    = $this->future_post( 600 );
		$site_id = self::factory()->blog->create();
		switch_to_blog( $site_id );
		$this->future_post( 700 );
		restore_current_blog();

		// Both sites' tables can hand out the same ID, so the titles tell the posts apart.
		$this->assertSame( array( 'Late by 600' ), array_column( $this->missed->find( $this->now ), 'title' ) );
		$this->assertSame( $here, $this->found_ids()[0] );
	}
}
