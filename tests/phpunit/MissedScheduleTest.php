<?php
/**
 * SPEC §8 F7, §9 (MissedSchedule), §12 P6: find missed future posts of public types and publish them.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\MissedSchedule;
use WP_UnitTestCase;

/**
 * Covers MissedSchedule::find() and ::publish().
 */
class MissedScheduleTest extends WP_UnitTestCase {

	/**
	 * A fixed "now", so the 300-second boundary can't move while a test runs.
	 */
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
		// A real table, not the test suite's temporary one (see RunLogTest).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->missed = new MissedSchedule( $this->log, static fn(): int => self::NOW );
		register_post_type( 'perfcron_public', array( 'public' => true ) );
		register_post_type( 'perfcron_hidden', array( 'public' => false ) );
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
	 * A future post whose scheduled time is $late seconds before NOW. wp_insert_post() turns a
	 * past-dated future post into a published one, so the date is set directly afterwards.
	 *
	 * @param int    $late      Seconds before NOW.
	 * @param string $post_type Post type.
	 */
	public static function missed_post( int $late, string $post_type = 'post' ): int {
		global $wpdb;
		$id   = self::factory()->post->create(
			array(
				'post_type'   => $post_type,
				'post_status' => 'future',
				'post_title'  => "Late by {$late}",
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$date = gmdate( 'Y-m-d H:i:s', self::NOW - $late );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->posts,
			array(
				'post_date'     => $date,
				'post_date_gmt' => $date,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * The ids find() returns, in order.
	 *
	 * @return int[]
	 */
	private function found_ids(): array {
		return array_column( $this->missed->find(), 'id' );
	}

	public function test_more_than_300_seconds_late_is_missed_and_300_exactly_is_not(): void {
		$on_time = self::missed_post( 300 );
		$late    = self::missed_post( 301 );

		$this->assertSame( array( $late ), $this->found_ids() );
		$this->assertNotContains( $on_time, $this->found_ids() );
	}

	public function test_find_describes_each_post(): void {
		$id = self::missed_post( 3600 );

		$item = $this->missed->find()[0];

		$this->assertSame( $id, $item['id'] );
		$this->assertSame( 'Late by 3600', $item['title'] );
		$this->assertSame( 'post', $item['post_type'] );
		$this->assertSame( '2029-12-31T23:00:00+00:00', $item['scheduled_gmt'] );
		$this->assertSame( 3600, $item['seconds_late'] );
		$this->assertStringContainsString( "post.php?post={$id}&action=edit", $item['edit_link'] );
	}

	public function test_public_types_are_found_and_non_public_types_are_not(): void {
		$post   = self::missed_post( 600 );
		$page   = self::missed_post( 600, 'page' );
		$custom = self::missed_post( 600, 'perfcron_public' );
		$hidden = self::missed_post( 600, 'perfcron_hidden' );

		$found = $this->found_ids();

		$this->assertEqualsCanonicalizing( array( $post, $page, $custom ), $found );
		$this->assertNotContains( $hidden, $found );
	}

	public function test_only_future_posts_are_found(): void {
		$draft = self::missed_post( 600 );
		wp_update_post(
			array(
				'ID'          => $draft,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( array(), $this->found_ids() );
	}

	public function test_oldest_first_and_at_most_100(): void {
		$ids = array();
		for ( $i = 1; $i <= 101; $i++ ) {
			$ids[ $i ] = self::missed_post( 400 + $i );
		}

		$found = $this->found_ids();

		$this->assertCount( 100, $found );
		$this->assertSame( $ids[101], $found[0], 'Oldest first.' );
		$this->assertNotContains( $ids[1], $found, 'The newest is the one left out.' );
	}

	public function test_publish_fires_the_normal_hooks_and_publishes(): void {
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
		$published_hook = did_action( 'publish_post' );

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
		$this->assertSame( $published_hook + 1, did_action( 'publish_post' ) );
	}

	public function test_publish_writes_a_log_row(): void {
		$id = self::missed_post( 600 );

		$this->missed->publish( array( $id ) );

		$rows = $this->log->recent( 5 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'publish_future_post', $rows[0]['hook'] );
		$this->assertSame( 'core', $rows[0]['owner'] );
		$this->assertSame( 'ok', $rows[0]['status'] );
		$this->assertSame( 'missed_schedule', $rows[0]['context'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW ), $rows[0]['started_at'] );
	}

	public function test_a_post_published_meanwhile_is_skipped_with_a_reason(): void {
		$id = self::missed_post( 600 );
		wp_publish_post( $id );
		$transitions = did_action( 'transition_post_status' );

		$results = $this->missed->publish( array( $id ) );

		$this->assertSame( 'skipped', $results[0]['result'] );
		$this->assertSame( 'not_future', $results[0]['reason'] );
		$this->assertSame( $transitions, did_action( 'transition_post_status' ) );
		$this->assertSame( array(), $this->log->recent( 5 ) );
	}

	public function test_posts_that_are_not_missed_are_skipped_with_their_reasons(): void {
		$rescheduled = self::missed_post( 120 );
		$hidden      = self::missed_post( 600, 'perfcron_hidden' );
		$late        = self::missed_post( 600 );

		$results = $this->missed->publish( array( $rescheduled, $hidden, 999999, $late ) );

		$this->assertSame(
			array( 'not_due', 'not_public', 'not_found', '' ),
			array_column( $results, 'reason' )
		);
		$this->assertSame( array( 'skipped', 'skipped', 'skipped', 'published' ), array_column( $results, 'result' ) );
		$this->assertSame( 'future', get_post_status( $rescheduled ) );
		$this->assertSame( 'future', get_post_status( $hidden ) );
		$this->assertCount( 1, $this->log->recent( 5 ) );
	}

	public function test_find_sees_only_the_current_sites_posts(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		self::missed_post( 600 );
		$site_id = self::factory()->blog->create();
		switch_to_blog( $site_id );
		self::missed_post( 900 );
		restore_current_blog();

		// Post ids can repeat across sites, so tell them apart by title.
		$this->assertSame( array( 'Late by 600' ), array_column( $this->missed->find(), 'title' ) );
	}
}
