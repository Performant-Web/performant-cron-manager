<?php
/**
 * SPEC §8 F7, §12 P6: missed `future` posts across post types are found, and publishing them fires the normal hooks.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\MissedSchedule;
use WP_UnitTestCase;

/**
 * Covers MissedSchedule::find() and publish() on a fixed clock.
 */
class MissedScheduleTest extends WP_UnitTestCase {

	// A fixed "now", so the 300-second boundary can't drift while the test runs.
	private const NOW = 1893456000; // 2030-01-01 00:00:00 UTC.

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
		$this->missed = new MissedSchedule( $this->log, static fn(): int => self::NOW );
		register_post_type( 'perfcron_public', array( 'public' => true ) );
		register_post_type( 'perfcron_hidden', array( 'public' => false ) );
		// Edit links are only given to a user who can edit the post.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		unregister_post_type( 'perfcron_public' );
		unregister_post_type( 'perfcron_hidden' );
		parent::tear_down();
		// After the rollback: DROP TABLE commits, which would keep the test's writes.
		$this->log->drop_table();
	}

	/**
	 * A `future` post scheduled the given number of seconds before NOW.
	 *
	 * @param int    $seconds_ago Seconds before NOW.
	 * @param string $post_type   Post type.
	 */
	private function future_post( int $seconds_ago, string $post_type = 'post' ): int {
		$gmt = gmdate( 'Y-m-d H:i:s', self::NOW - $seconds_ago );
		// Inserted as future directly: wp_insert_post() would publish a post whose date has passed.
		$id = self::factory()->post->create(
			array(
				'post_type'  => $post_type,
				'post_title' => "Late by {$seconds_ago}",
			)
		);
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->posts,
			array(
				'post_status'   => 'future',
				'post_date'     => get_date_from_gmt( $gmt ),
				'post_date_gmt' => $gmt,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}

	public function test_more_than_300_seconds_is_missed_and_300_exactly_is_not(): void {
		$on_time = $this->future_post( 300 );
		$late    = $this->future_post( 301 );

		$ids = array_column( $this->missed->find(), 'id' );

		$this->assertSame( array( $late ), $ids );
		$this->assertNotContains( $on_time, $ids );
	}

	public function test_item_has_title_type_time_lateness_and_edit_link(): void {
		$id = $this->future_post( 3600, 'perfcron_public' );

		$items = $this->missed->find();

		$this->assertCount( 1, $items );
		$this->assertSame(
			array(
				'id'            => $id,
				'title'         => 'Late by 3600',
				'post_type'     => 'perfcron_public',
				'scheduled_gmt' => gmdate( 'c', self::NOW - 3600 ),
				'seconds_late'  => 3600,
				'edit_link'     => admin_url( 'post.php?post=' . $id . '&action=edit' ),
			),
			$items[0]
		);
	}

	public function test_every_public_post_type_and_no_other_is_found(): void {
		$post   = $this->future_post( 600, 'post' );
		$page   = $this->future_post( 600, 'page' );
		$custom = $this->future_post( 600, 'perfcron_public' );
		$hidden = $this->future_post( 600, 'perfcron_hidden' );

		$ids = array_column( $this->missed->find(), 'id' );

		$this->assertEqualsCanonicalizing( array( $post, $page, $custom ), $ids );
		$this->assertNotContains( $hidden, $ids );
	}

	public function test_finds_the_oldest_100_oldest_first(): void {
		$ids = array();
		for ( $i = 0; $i < 101; $i++ ) {
			$ids[] = $this->future_post( 1000 + $i );
		}

		$found = array_column( $this->missed->find(), 'id' );

		// The newest one (1000 s late) is the one left out; the oldest (1100 s) comes first.
		$this->assertCount( 100, $found );
		$this->assertSame( array_reverse( array_slice( $ids, 1 ) ), $found );
	}

	public function test_publish_fires_the_normal_hooks_and_logs_the_post(): void {
		$id          = $this->future_post( 900 );
		$transitions = array();
		add_action(
			'transition_post_status',
			static function ( $new_status, $old_status, $post ) use ( &$transitions ) {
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
					'result' => 'published',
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
		$this->assertNull( $rows[0]['error'] );
	}

	public function test_post_published_meanwhile_is_skipped(): void {
		$id = $this->future_post( 900 );
		wp_publish_post( $id );
		$fired = did_action( 'transition_post_status' );

		$results = $this->missed->publish( array( $id ) );

		$this->assertSame( 'skipped', $results[0]['result'] );
		$this->assertSame( 'not_future', $results[0]['reason'] );
		$this->assertSame( $fired, did_action( 'transition_post_status' ) );
		$this->assertSame( array(), $this->log->recent( 5 ) );
	}

	public function test_post_rescheduled_meanwhile_is_skipped(): void {
		// Edited meanwhile to a time that is no longer missed.
		$id = $this->future_post( 100 );

		$results = $this->missed->publish( array( $id ) );

		$this->assertSame( 'not_missed', $results[0]['reason'] );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_non_public_and_unknown_posts_are_skipped_with_a_reason(): void {
		$hidden = $this->future_post( 900, 'perfcron_hidden' );
		$late   = $this->future_post( 900 );

		$results = $this->missed->publish( array( $hidden, 999999, $late, $late ) );

		$this->assertSame(
			array(
				array(
					'id'     => $hidden,
					'result' => 'skipped',
					'reason' => 'not_public',
				),
				array(
					'id'     => 999999,
					'result' => 'skipped',
					'reason' => 'not_found',
				),
				array(
					'id'     => $late,
					'result' => 'published',
					'reason' => '',
				),
			),
			$results
		);
		$this->assertSame( 'future', get_post_status( $hidden ) );
		$this->assertCount( 1, $this->log->recent( 5 ) );
	}

	public function test_multisite_finds_only_the_current_sites_posts(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		$here    = $this->future_post( 900 );
		$site_id = self::factory()->blog->create();
		switch_to_blog( $site_id );
		$there = $this->future_post( 900 );
		restore_current_blog();

		$ids = array_column( $this->missed->find(), 'id' );

		$this->assertSame( array( $here ), $ids );
		switch_to_blog( $site_id );
		$this->assertSame( array( $there ), array_column( $this->missed->find(), 'id' ) );
		restore_current_blog();
	}
}
