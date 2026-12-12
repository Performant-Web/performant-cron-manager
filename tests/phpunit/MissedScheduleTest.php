<?php
/**
 * SPEC §8 F7, §12 P6: find missed `future` posts of public post types and publish them through wp_publish_post.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\MissedSchedule;
use WP_UnitTestCase;

/**
 * Uses a fixed clock, so the 300-second boundary can't drift while a test runs.
 */
class MissedScheduleTest extends WP_UnitTestCase {

	private const NOW          = 1800000000;
	private const PRIVATE_TYPE = 'perfcron_private';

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
		register_post_type( self::PRIVATE_TYPE, array( 'public' => false ) );
	}

	public function tear_down() {
		unregister_post_type( self::PRIVATE_TYPE );
		parent::tear_down();
		// After the rollback: DROP TABLE commits, which would keep the test's writes.
		$this->log->drop_table();
	}

	/**
	 * A post stuck in `future`, scheduled the given number of seconds before NOW. wp_insert_post()
	 * publishes a past-dated `future` post at once, so the status and date are written directly.
	 *
	 * @param int    $seconds_late Seconds before NOW.
	 * @param string $post_type    Post type.
	 */
	private function missed_post( int $seconds_late, string $post_type = 'post' ): int {
		global $wpdb;
		$id   = self::factory()->post->create(
			array(
				'post_type'   => $post_type,
				'post_status' => 'draft',
				'post_title'  => 'Missed ' . $seconds_late,
			)
		);
		$date = gmdate( 'Y-m-d H:i:s', self::NOW - $seconds_late );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the only way to leave a past-dated post in `future`.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_status'   => 'future',
				'post_date'     => get_date_from_gmt( $date ),
				'post_date_gmt' => $date,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}

	public function test_300_seconds_late_is_not_missed_and_301_is(): void {
		$on_time = $this->missed_post( 300 );
		$late    = $this->missed_post( 301 );

		$ids = array_column( $this->missed->find(), 'id' );

		$this->assertSame( array( $late ), $ids );
		$this->assertNotContains( $on_time, $ids );
	}

	public function test_an_item_has_the_fields_the_screen_needs(): void {
		$id = $this->missed_post( 3600, 'page' );

		$item = $this->missed->find()[0];

		$this->assertSame( $id, $item['id'] );
		$this->assertSame( 'Missed 3600', $item['title'] );
		$this->assertSame( 'page', $item['post_type'] );
		$this->assertSame( gmdate( 'c', self::NOW - 3600 ), $item['scheduled_gmt'] );
		$this->assertSame( 3600, $item['seconds_late'] );
		$this->assertSame( (string) get_edit_post_link( $id, 'raw' ), $item['edit_link'] );
	}

	public function test_only_public_post_types_are_found(): void {
		$post   = $this->missed_post( 600 );
		$page   = $this->missed_post( 600, 'page' );
		$hidden = $this->missed_post( 600, self::PRIVATE_TYPE );

		$ids = array_column( $this->missed->find(), 'id' );

		$this->assertEqualsCanonicalizing( array( $post, $page ), $ids );
		$this->assertNotContains( $hidden, $ids );
	}

	public function test_other_statuses_are_not_found(): void {
		self::factory()->post->create( array( 'post_date_gmt' => '2020-01-01 00:00:00' ) );
		self::factory()->post->create( array( 'post_status' => 'draft' ) );

		$this->assertSame( array(), $this->missed->find() );
	}

	public function test_oldest_first_and_at_most_100(): void {
		for ( $i = 1; $i <= 101; $i++ ) {
			$this->missed_post( 600 + $i );
		}

		$found = $this->missed->find();

		$this->assertCount( 100, $found );
		$this->assertSame( 701, $found[0]['seconds_late'] );
		$this->assertSame( 602, $found[99]['seconds_late'] );
	}

	public function test_publish_fires_the_normal_hooks_and_logs_the_post(): void {
		$id          = $this->missed_post( 600 );
		$transitions = array();
		$spy         = static function ( $new_status, $old_status, $post ) use ( &$transitions ): void {
			$transitions[] = array( $old_status, $new_status, $post->ID );
		};
		add_action( 'transition_post_status', $spy, 10, 3 );

		$results = $this->missed->publish( array( $id ) );

		remove_action( 'transition_post_status', $spy, 10 );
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
		$this->assertContains( array( 'future', 'publish', $id ), $transitions );

		$rows = $this->log->recent( 5 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'publish_future_post', $rows[0]['hook'] );
		$this->assertSame( 'core', $rows[0]['owner'] );
		$this->assertSame( 'ok', $rows[0]['status'] );
		$this->assertSame( 'missed_schedule', $rows[0]['context'] );
	}

	public function test_a_post_published_meanwhile_is_skipped_and_not_logged(): void {
		$id = $this->missed_post( 600 );
		wp_publish_post( $id );
		$before = did_action( 'transition_post_status' );

		$results = $this->missed->publish( array( $id ) );

		$this->assertSame( 'skipped', $results[0]['result'] );
		$this->assertSame( 'not_future', $results[0]['reason'] );
		$this->assertSame( $before, did_action( 'transition_post_status' ) );
		$this->assertSame( array(), $this->log->recent( 5 ) );
	}

	public function test_posts_that_are_not_missed_are_skipped_with_a_reason(): void {
		$rescheduled = $this->missed_post( 300 );
		$hidden      = $this->missed_post( 600, self::PRIVATE_TYPE );
		$missing     = $this->missed_post( 600 );
		wp_delete_post( $missing, true );

		$results = $this->missed->publish( array( $rescheduled, $hidden, $missing ) );

		$this->assertSame(
			array( 'not_due', 'not_public', 'not_found' ),
			array_column( $results, 'reason' )
		);
		$this->assertSame( array( 'skipped', 'skipped', 'skipped' ), array_column( $results, 'result' ) );
		$this->assertSame( 'future', get_post_status( $rescheduled ) );
		$this->assertSame( 'future', get_post_status( $hidden ) );
	}

	public function test_a_repeated_id_is_published_once(): void {
		$id = $this->missed_post( 600 );

		$results = $this->missed->publish( array( $id, $id ) );

		$this->assertSame( array( 'published', 'skipped' ), array_column( $results, 'result' ) );
		$this->assertCount( 1, $this->log->recent( 5 ) );
	}

	public function test_multisite_find_sees_only_the_current_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		// Post IDs can repeat across sites, so each site's post has its own lateness.
		$this->missed_post( 600 );
		$site_id = self::factory()->blog->create();
		switch_to_blog( $site_id );
		$this->missed_post( 601 );
		$on_other_site = array_column( $this->missed->find(), 'seconds_late' );
		restore_current_blog();

		$this->assertSame( array( 600 ), array_column( $this->missed->find(), 'seconds_late' ) );
		$this->assertSame( array( 601 ), $on_other_site );
	}
}
