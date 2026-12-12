<?php
/**
 * F7 missed schedule (SPEC §8 F7, §12 P6).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\MissedSchedule;
use WP_UnitTestCase;

/**
 * Covers MissedSchedule: what counts as missed, and publishing through wp_publish_post.
 */
class MissedScheduleTest extends WP_UnitTestCase {

	private const NOW         = 1700000000;
	private const HIDDEN_TYPE = 'perfcron_hidden';

	/**
	 * Run log.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Component under test, with the clock fixed at NOW.
	 *
	 * @var MissedSchedule
	 */
	private MissedSchedule $missed;

	public function set_up() {
		global $wpdb;
		parent::set_up();
		$this->log = new RunLog( $wpdb );
		// A real table, not the test suite's temporary one (see SafeRunnerTest).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->missed = new MissedSchedule( $this->log, static fn() => self::NOW );
		register_post_type( self::HIDDEN_TYPE, array( 'public' => false ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		unregister_post_type( self::HIDDEN_TYPE );
		parent::tear_down();
		// After the rollback: DROP TABLE commits, which would keep the test's writes.
		$this->log->drop_table();
	}

	/**
	 * A post stuck in `future`, scheduled the given number of seconds before NOW. wp_insert_post()
	 * would publish a past-dated future post at once, so the status is set in the database.
	 *
	 * @param int    $seconds_ago Seconds before NOW.
	 * @param string $type        Post type.
	 */
	private static function stuck_post( int $seconds_ago, string $type = 'post' ): int {
		global $wpdb;
		$gmt = gmdate( 'Y-m-d H:i:s', self::NOW - $seconds_ago );
		$id  = self::factory()->post->create(
			array(
				'post_type'     => $type,
				'post_title'    => "Stuck {$seconds_ago}",
				'post_date'     => get_date_from_gmt( $gmt ),
				'post_date_gmt' => $gmt,
			)
		);
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'future' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * IDs that find() returns.
	 *
	 * @return int[]
	 */
	private function found_ids(): array {
		return array_column( $this->missed->find(), 'id' );
	}

	public function test_300_seconds_late_is_not_missed_and_301_is(): void {
		$on_time = self::stuck_post( 300 );
		$late    = self::stuck_post( 301 );

		$this->assertSame( array( $late ), $this->found_ids() );
		$this->assertNotContains( $on_time, $this->found_ids() );
	}

	public function test_item_has_the_fields_the_screen_needs(): void {
		$id = self::stuck_post( 3600, 'page' );

		$item = $this->missed->find()[0];

		$this->assertSame( $id, $item['id'] );
		$this->assertSame( 'Stuck 3600', $item['title'] );
		$this->assertSame( 'page', $item['post_type'] );
		$this->assertSame( gmdate( 'c', self::NOW - 3600 ), $item['scheduled_gmt'] );
		$this->assertSame( 3600, $item['seconds_late'] );
		$this->assertSame( get_edit_post_link( $id, 'raw' ), $item['edit_link'] );
	}

	public function test_public_types_are_found_and_non_public_types_are_not(): void {
		register_post_type( 'perfcron_shown', array( 'public' => true ) );
		$post   = self::stuck_post( 1000 );
		$page   = self::stuck_post( 900, 'page' );
		$shown  = self::stuck_post( 800, 'perfcron_shown' );
		$hidden = self::stuck_post( 700, self::HIDDEN_TYPE );

		$found = $this->found_ids();
		unregister_post_type( 'perfcron_shown' );

		$this->assertSame( array( $post, $page, $shown ), $found );
		$this->assertNotContains( $hidden, $found );
	}

	public function test_oldest_first_and_at_most_100(): void {
		$ids = array();
		for ( $i = 0; $i < 101; $i++ ) {
			$ids[] = self::stuck_post( 400 + $i );
		}

		$found = $this->found_ids();

		$this->assertCount( 100, $found );
		$this->assertSame( $ids[100], $found[0] );
		$this->assertSame( $ids[1], $found[99] );
		$this->assertNotContains( $ids[0], $found );
	}

	public function test_published_and_draft_posts_are_not_missed(): void {
		self::factory()->post->create( array( 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', self::NOW - 3600 ) ) );
		self::factory()->post->create( array( 'post_status' => 'draft' ) );

		$this->assertSame( array(), $this->missed->find() );
	}

	public function test_publish_fires_the_normal_hooks_and_logs_the_run(): void {
		$id          = self::stuck_post( 600 );
		$transitions = array();
		add_action(
			'transition_post_status',
			function ( $new_status, $old_status, $post ) use ( &$transitions ) {
				$transitions[] = array( $new_status, $old_status, $post->ID );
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
		$this->assertContains( array( 'publish', 'future', $id ), $transitions );
		$row = $this->log->recent( 5 );
		$this->assertCount( 1, $row );
		$this->assertSame( 'publish_future_post', $row[0]['hook'] );
		$this->assertSame( 'core', $row[0]['owner'] );
		$this->assertSame( 'ok', $row[0]['status'] );
		$this->assertSame( 'missed_schedule', $row[0]['context'] );
	}

	public function test_publish_checks_each_post_again_and_skips_with_a_reason(): void {
		$published = self::stuck_post( 600 );
		wp_publish_post( $published );
		$hidden  = self::stuck_post( 600, self::HIDDEN_TYPE );
		$not_due = self::stuck_post( 300 );
		$missed  = self::stuck_post( 600 );

		$results = $this->missed->publish( array( $published, $hidden, $not_due, 999999, $missed ) );

		$this->assertSame(
			array(
				$published => 'not_scheduled',
				$hidden    => 'not_public',
				$not_due   => 'not_due',
				999999     => 'not_found',
				$missed    => '',
			),
			array_column( $results, 'reason', 'id' )
		);
		$this->assertSame( array( 'skipped', 'skipped', 'skipped', 'skipped', 'published' ), array_column( $results, 'result' ) );
		$this->assertSame( 'future', get_post_status( $hidden ) );
		$this->assertSame( 'future', get_post_status( $not_due ) );
		$this->assertCount( 1, $this->log->recent( 5 ) );
	}

	public function test_a_publish_undone_by_a_hook_is_skipped_and_not_logged(): void {
		global $wpdb;
		$id = self::stuck_post( 600 );
		add_action(
			'publish_post',
			static function ( $post_id ) use ( $wpdb ) {
				$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		);

		$results = $this->missed->publish( array( $id ) );

		$this->assertSame( 'skipped', $results[0]['result'] );
		$this->assertSame( 'not_published', $results[0]['reason'] );
		$this->assertSame( array(), $this->log->recent( 5 ) );
	}

	public function test_a_repeated_id_is_published_once(): void {
		$id = self::stuck_post( 600 );

		$results = $this->missed->publish( array( $id, $id ) );

		$this->assertSame( array( 'published', 'skipped' ), array_column( $results, 'result' ) );
		$this->assertSame( 'not_scheduled', $results[1]['reason'] );
		$this->assertCount( 1, $this->log->recent( 5 ) );
	}

	/**
	 * On multisite, find() sees only the current site's posts.
	 *
	 * @group ms-required
	 */
	public function test_find_sees_only_the_current_sites_posts(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		$here    = self::stuck_post( 600 );
		$site_id = self::factory()->blog->create();
		switch_to_blog( $site_id );
		$there       = self::stuck_post( 700 );
		$found_there = $this->found_ids();
		restore_current_blog();

		$this->assertSame( array( $here ), $this->found_ids() );
		$this->assertSame( array( $there ), $found_there );
	}
}
