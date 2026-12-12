<?php
/**
 * SPEC §8 F7, §9 (MissedSchedule): find and publish missed future posts.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\MissedSchedule;
use WP_UnitTestCase;

/**
 * Covers find(), publish() and the run log rows they write.
 */
class MissedScheduleTest extends WP_UnitTestCase {

	/** A fixed "now" (2027-01-15 08:00 UTC) so the boundary is exact, not clock-dependent. */
	private const NOW = 1800000000;

	/**
	 * Run log.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Finder under test.
	 *
	 * @var MissedSchedule
	 */
	private MissedSchedule $missed;

	public function set_up() {
		global $wpdb;
		parent::set_up();
		// A real table, not the test suite's temporary one (see SafeRunnerRouteTest).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log = new RunLog( $wpdb );
		$this->log->drop_table();
		$this->log->create_table();
		$this->missed = new MissedSchedule( $this->log );
		// get_edit_post_link() only returns a link for a user who can edit the post.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		register_post_type( 'perfcron_book', array( 'public' => true ) );
		register_post_type( 'perfcron_hidden', array( 'public' => false ) );
	}

	public function tear_down() {
		unregister_post_type( 'perfcron_book' );
		unregister_post_type( 'perfcron_hidden' );
		parent::tear_down();
		// After the rollback: DROP TABLE commits, which would keep the test's writes.
		$this->log->drop_table();
	}

	/**
	 * A post scheduled at a GMT timestamp. Created as a draft, then moved to `future` with its dates,
	 * because wp_insert_post() would not keep a past date on a future post.
	 *
	 * @param int    $gmt_ts Scheduled time, Unix timestamp.
	 * @param string $type   Post type.
	 */
	private function make_future( int $gmt_ts, string $type = 'post' ): int {
		global $wpdb;
		$id  = self::factory()->post->create(
			array(
				'post_type'   => $type,
				'post_status' => 'draft',
				'post_title'  => 'Scheduled ' . $gmt_ts,
			)
		);
		$gmt = gmdate( 'Y-m-d H:i:s', $gmt_ts );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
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

	/**
	 * A future post that is this many seconds late at NOW.
	 *
	 * @param int    $late Seconds past its scheduled time.
	 * @param string $type Post type.
	 */
	private function late_by( int $late, string $type = 'post' ): int {
		return $this->make_future( self::NOW - $late, $type );
	}

	/**
	 * Number of log rows written for publish_future_post by missed_schedule.
	 */
	private function missed_log_rows(): array {
		return array_values(
			array_filter(
				$this->log->recent( 100 ),
				static fn( array $row ): bool => 'missed_schedule' === $row['context']
			)
		);
	}

	public function test_a_post_exactly_300_seconds_late_is_not_missed(): void {
		$this->late_by( 300 );

		$this->assertSame( array(), $this->missed->find( self::NOW ) );
	}

	public function test_a_post_301_seconds_late_is_missed(): void {
		$id = $this->late_by( 301 );

		$found = $this->missed->find( self::NOW );

		$this->assertSame( array( $id ), array_column( $found, 'id' ) );
		$this->assertSame( 301, $found[0]['seconds_late'] );
	}

	public function test_a_post_scheduled_in_the_future_is_not_missed(): void {
		$this->make_future( self::NOW + 3600 );

		$this->assertSame( array(), $this->missed->find( self::NOW ) );
	}

	public function test_finds_public_post_types_and_skips_non_public_ones(): void {
		$post   = $this->late_by( 600, 'post' );
		$page   = $this->late_by( 600, 'page' );
		$book   = $this->late_by( 600, 'perfcron_book' );
		$hidden = $this->late_by( 600, 'perfcron_hidden' );

		$ids = array_column( $this->missed->find( self::NOW ), 'id' );

		$this->assertEqualsCanonicalizing( array( $post, $page, $book ), $ids );
		$this->assertNotContains( $hidden, $ids );
	}

	public function test_oldest_first_and_at_most_100(): void {
		$ids = array();
		for ( $i = 0; $i < 101; $i++ ) {
			// Newest first in creation order, so "oldest first" is not just insertion order.
			$ids[] = $this->late_by( 400 + $i * 10 );
		}

		$found = $this->missed->find( self::NOW );

		$this->assertCount( 100, $found );
		$this->assertSame( $ids[100], $found[0]['id'], 'the oldest post comes first' );
		$this->assertSame( $ids[1], $found[99]['id'], 'the 101st oldest is left out' );
		$this->assertNotContains( $ids[0], array_column( $found, 'id' ), 'the newest post is the one left out' );
	}

	public function test_each_item_has_the_fields_the_screen_needs(): void {
		$id = $this->late_by( 900 );

		$item = $this->missed->find( self::NOW )[0];

		$this->assertSame( $id, $item['id'] );
		$this->assertSame( 'Scheduled ' . ( self::NOW - 900 ), $item['title'] );
		$this->assertSame( 'post', $item['post_type'] );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', self::NOW - 900 ), $item['scheduled_gmt'] );
		$this->assertSame( 900, $item['seconds_late'] );
		$this->assertStringContainsString( 'post.php?post=' . $id, $item['edit_link'] );
	}

	public function test_a_post_published_meanwhile_is_skipped(): void {
		$id = $this->late_by( 600 );
		wp_publish_post( $id );

		$result = $this->missed->publish( array( $id ), self::NOW );

		$this->assertSame(
			array(
				array(
					'id'     => $id,
					'status' => 'skipped',
					'reason' => 'not_future',
				),
			),
			$result
		);
	}

	public function test_a_post_rescheduled_into_the_future_is_skipped(): void {
		$id = $this->late_by( 600 );
		// Edited through the normal API, as a user would reschedule it.
		wp_update_post(
			array(
				'ID'            => $id,
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', self::NOW + 3600 ),
				'post_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', self::NOW + 3600 ) ),
				'edit_date'     => true,
			)
		);

		$result = $this->missed->publish( array( $id ), self::NOW );

		$this->assertSame( 'skipped', $result[0]['status'] );
		$this->assertSame( 'not_missed', $result[0]['reason'] );
	}

	public function test_a_non_public_post_type_is_skipped(): void {
		$hidden = $this->late_by( 600, 'perfcron_hidden' );

		$result = $this->missed->publish( array( $hidden ), self::NOW );

		$this->assertSame( 'not_public_type', $result[0]['reason'] );
		$this->assertSame( 'future', get_post_status( $hidden ) );
	}

	public function test_an_unknown_id_is_skipped(): void {
		$result = $this->missed->publish( array( 987654 ), self::NOW );

		$this->assertSame(
			array(
				array(
					'id'     => 987654,
					'status' => 'skipped',
					'reason' => 'not_found',
				),
			),
			$result
		);
	}

	public function test_publish_goes_through_wp_publish_post_and_fires_the_transition(): void {
		$id          = $this->late_by( 600 );
		$transitions = array();
		add_action(
			'transition_post_status',
			static function ( string $to, string $from, \WP_Post $post ) use ( &$transitions, $id ): void {
				if ( $post->ID === $id ) {
					$transitions[] = array( $from, $to );
				}
			},
			10,
			3
		);

		$result = $this->missed->publish( array( $id ), self::NOW );

		$this->assertSame(
			array(
				'id'     => $id,
				'status' => 'published',
			),
			$result[0]
		);
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertContains( array( 'future', 'publish' ), $transitions );
	}

	public function test_publish_writes_one_log_row_per_published_post(): void {
		$first  = $this->late_by( 600 );
		$second = $this->late_by( 700 );
		$third  = $this->late_by( 60 ); // Not missed: skipped, so no row.

		$this->missed->publish( array( $first, $second, $third ), self::NOW );

		$rows = $this->missed_log_rows();
		$this->assertCount( 2, $rows );
		foreach ( $rows as $row ) {
			$this->assertSame( 'publish_future_post', $row['hook'] );
			$this->assertSame( 'core', $row['owner'] );
			$this->assertSame( 'ok', $row['status'] );
			$this->assertSame( 16, strlen( $row['run_id'] ) );
		}
	}

	public function test_publish_results_are_in_the_order_of_the_ids(): void {
		$a = $this->late_by( 600 );
		$b = $this->late_by( 60 );

		$result = $this->missed->publish( array( $b, $a ), self::NOW );

		$this->assertSame( array( $b, $a ), array_column( $result, 'id' ) );
		$this->assertSame( 'skipped', $result[0]['status'] );
		$this->assertSame( 'published', $result[1]['status'] );
	}

	public function test_find_sees_only_the_current_sites_posts(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		$here       = $this->late_by( 600 );
		$other_blog = self::factory()->blog->create();

		switch_to_blog( $other_blog );
		$there = $this->late_by( 600 );
		restore_current_blog();

		$ids = array_column( $this->missed->find( self::NOW ), 'id' );

		$this->assertContains( $here, $ids );
		$this->assertNotContains( $there, $ids );
	}
}
