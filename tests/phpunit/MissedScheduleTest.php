<?php
/**
 * SPEC §8 F7, §12 P6: missed scheduled posts are found and published through wp_publish_post.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\MissedSchedule;
use WP_UnitTestCase;

/**
 * Covers MissedSchedule::find() and publish().
 */
class MissedScheduleTest extends WP_UnitTestCase {

	private const NOW = 1893456000; // 2030-01-01 00:00:00 UTC: fixed, so the boundary never drifts by a second.

	/**
	 * Run log the component writes to.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Component under test, on the fixed clock.
	 *
	 * @var MissedSchedule
	 */
	private MissedSchedule $missed;

	public function set_up() {
		global $wpdb;
		parent::set_up();
		$this->log = new RunLog( $wpdb );
		// A real table, as in SafeRunnerTest: SHOW TABLES misses temporary tables on MySQL and older MariaDB.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->missed = new MissedSchedule( $this->log, static fn() => self::NOW );
		register_post_type( 'perfcron_public', array( 'public' => true ) );
		register_post_type( 'perfcron_hidden', array( 'public' => false ) );
	}

	public function tear_down() {
		unregister_post_type( 'perfcron_public' );
		unregister_post_type( 'perfcron_hidden' );
		parent::tear_down();
		// After the rollback: DROP TABLE commits, which would keep the test's writes.
		$this->log->drop_table();
	}

	/**
	 * A `future` post whose scheduled time was this many seconds before NOW.
	 *
	 * The date is set afterwards because wp_insert_post() publishes a past-dated `future` post
	 * at once; this leaves it as it is on a site where cron didn't run.
	 *
	 * @param int    $seconds_late Seconds before NOW.
	 * @param string $post_type    Post type.
	 */
	public static function missed_post( int $seconds_late, string $post_type = 'post' ): int {
		global $wpdb;
		$id   = self::factory()->post->create(
			array(
				'post_type'     => $post_type,
				'post_status'   => 'future',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', self::NOW + DAY_IN_SECONDS ),
			)
		);
		$when = self::NOW - $seconds_late;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- backdate without wp_update_post(), which would publish it.
			$wpdb->posts,
			array(
				'post_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $when ) ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $when ),
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}

	public function test_300_seconds_late_is_not_missed_and_301_is(): void {
		$on_time = self::missed_post( 300 );
		$late    = self::missed_post( 301 );

		$ids = array_column( $this->missed->find(), 'id' );

		$this->assertSame( array( $late ), $ids );
		$this->assertSame( 'not_due', $this->missed->publish( array( $on_time ) )[0]['reason'] );
		$this->assertSame( 'future', get_post_status( $on_time ) );
	}

	public function test_finds_public_post_types_only_oldest_first_with_every_field(): void {
		$page   = self::missed_post( 400, 'page' );
		$custom = self::missed_post( 7200, 'perfcron_public' );
		$hidden = self::missed_post( 9000, 'perfcron_hidden' );
		$post   = self::missed_post( 3600 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$items = $this->missed->find();

		$this->assertSame( array( $custom, $post, $page ), array_column( $items, 'id' ) );
		$this->assertSame( array( 'id', 'title', 'post_type', 'scheduled_gmt', 'seconds_late', 'edit_link' ), array_keys( $items[0] ) );
		$this->assertSame( 'perfcron_public', $items[0]['post_type'] );
		$this->assertSame( 7200, $items[0]['seconds_late'] );
		$this->assertSame( gmdate( 'c', self::NOW - 7200 ), $items[0]['scheduled_gmt'] );
		$this->assertSame( get_post( $custom )->post_title, $items[0]['title'] );
		$this->assertStringContainsString( 'post=' . $custom, $items[0]['edit_link'] );

		$this->assertSame( 'not_public', $this->missed->publish( array( $hidden ) )[0]['reason'] );
		$this->assertSame( 'future', get_post_status( $hidden ) );
	}

	public function test_find_returns_at_most_100(): void {
		for ( $i = 0; $i < 101; $i++ ) {
			self::missed_post( 1000 + $i );
		}
		$this->assertCount( 100, $this->missed->find() );
	}

	public function test_publish_fires_the_normal_hooks_and_logs_the_run(): void {
		$id          = self::missed_post( 600 );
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
	}

	public function test_post_published_meanwhile_or_missing_is_skipped_and_not_logged(): void {
		$id = self::missed_post( 600 );
		wp_publish_post( $id );

		$results = $this->missed->publish( array( $id, 999999 ) );

		$this->assertSame( array( 'skipped', 'skipped' ), array_column( $results, 'result' ) );
		$this->assertSame( array( 'not_scheduled', 'not_found' ), array_column( $results, 'reason' ) );
		$this->assertSame( array(), $this->log->recent( 5 ) );
	}

	/**
	 * Each site sees only its own missed posts.
	 *
	 * @group ms-required
	 */
	public function test_find_sees_only_the_current_sites_posts(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		// Titles, not IDs: each site numbers its posts from 1, so the IDs may be equal.
		$here    = get_post( self::missed_post( 600 ) )->post_title;
		$site_id = self::factory()->blog->create();
		switch_to_blog( $site_id );
		$there = get_post( self::missed_post( 600 ) )->post_title;
		restore_current_blog();

		$this->assertSame( array( $here ), array_column( $this->missed->find(), 'title' ) );

		switch_to_blog( $site_id );
		$this->assertSame( array( $there ), array_column( $this->missed->find(), 'title' ) );
		restore_current_blog();
	}
}
