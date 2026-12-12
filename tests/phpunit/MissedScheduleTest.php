<?php
/**
 * SPEC §8 F7, §9 component 9: find and publish missed future posts.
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

	/**
	 * Run log the publisher writes to.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Fixed "now", so the 300-second boundary is exact.
	 *
	 * @var int
	 */
	private int $now;

	/**
	 * Start each test with a fresh table, an administrator, and the public and private types registered.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->now = time();
		$this->log = new RunLog( $wpdb );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// A real table, not the test suite's temporary one (see RunLogTest).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		register_post_type( 'perfcron_public', array( 'public' => true ) );
		register_post_type( 'perfcron_private', array( 'public' => false ) );
	}

	/**
	 * Remove the table and the test post types.
	 */
	public function tear_down() {
		unregister_post_type( 'perfcron_public' );
		unregister_post_type( 'perfcron_private' );
		parent::tear_down();
		// After the rollback: DROP TABLE commits.
		$this->log->drop_table();
	}

	/**
	 * A missed-schedule finder whose clock is the test's fixed now.
	 */
	private function finder(): MissedSchedule {
		return new MissedSchedule( $this->log, fn(): int => $this->now );
	}

	/**
	 * Create a future post whose publish date is the given number of seconds before now.
	 *
	 * @param int    $seconds_late Seconds before now (negative: still in the future).
	 * @param string $type         Post type.
	 */
	private function scheduled( int $seconds_late, string $type = 'post' ): int {
		$gmt = gmdate( 'Y-m-d H:i:s', $this->now - $seconds_late );
		$id  = self::factory()->post->create(
			array(
				'post_type'     => $type,
				'post_status'   => 'draft',
				'post_date'     => get_date_from_gmt( $gmt ),
				'post_date_gmt' => $gmt,
			)
		);
		// WordPress turns a past-dated "future" post into "publish" on insert. A missed one only exists
		// because cron didn't run, so set the status the way it looks in the database.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'future' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * The ids in a find() result.
	 *
	 * @param array<int, array<string, mixed>> $items Items.
	 * @return int[]
	 */
	private function ids( array $items ): array {
		return array_column( $items, 'id' );
	}

	public function test_a_post_300_seconds_late_is_not_missed(): void {
		$id = $this->scheduled( 300 );
		$this->assertSame( array(), $this->finder()->find() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_a_post_301_seconds_late_is_missed(): void {
		$id = $this->scheduled( 301 );
		$this->assertSame( array( $id ), $this->ids( $this->finder()->find() ) );
	}

	public function test_a_future_post_is_not_missed(): void {
		$this->scheduled( -3600 );
		$this->assertSame( array(), $this->finder()->find() );
	}

	public function test_each_item_has_the_fields_the_screen_needs(): void {
		$id    = $this->scheduled( 900 );
		$items = $this->finder()->find();

		$this->assertSame( array( 'id', 'title', 'post_type', 'scheduled_gmt', 'seconds_late', 'edit_link' ), array_keys( $items[0] ) );
		$this->assertSame( $id, $items[0]['id'] );
		$this->assertSame( 'post', $items[0]['post_type'] );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', $this->now - 900 ), $items[0]['scheduled_gmt'] );
		$this->assertSame( 900, $items[0]['seconds_late'] );
		$this->assertStringContainsString( 'post.php', $items[0]['edit_link'] );
	}

	public function test_public_post_types_are_found_and_private_ones_are_not(): void {
		$public  = $this->scheduled( 600, 'perfcron_public' );
		$private = $this->scheduled( 600, 'perfcron_private' );

		$found = $this->ids( $this->finder()->find() );

		$this->assertContains( $public, $found );
		$this->assertNotContains( $private, $found );
	}

	public function test_oldest_first_and_at_most_100(): void {
		for ( $i = 0; $i < 101; $i++ ) {
			$this->scheduled( 400 + $i );
		}

		$items = $this->finder()->find();

		$this->assertCount( 100, $items );
		// Oldest first: the 100 most late of the 101 posts, 500 seconds down to 401.
		$this->assertSame( range( 500, 401 ), array_column( $items, 'seconds_late' ) );
	}

	public function test_publish_moves_a_missed_post_to_publish_and_fires_the_hooks(): void {
		$id    = $this->scheduled( 600 );
		$seen  = array();
		$track = static function ( string $to, string $from, \WP_Post $post ) use ( &$seen ): void {
			$seen[] = array( $from, $to, $post->ID );
		};
		add_action( 'transition_post_status', $track, 10, 3 );

		$results = $this->finder()->publish( array( $id ) );

		remove_action( 'transition_post_status', $track, 10 );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertContains( array( 'future', 'publish', $id ), $seen );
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
	}

	public function test_a_post_published_meanwhile_is_skipped(): void {
		$id = $this->scheduled( 600 );
		wp_publish_post( $id );

		$results = $this->finder()->publish( array( $id ) );

		$this->assertSame( 'not_scheduled', $results[0]['reason'] );
		$this->assertSame( 'skipped', $results[0]['status'] );
		$this->assertSame( 0, $this->count_log_rows() );
	}

	public function test_a_post_rescheduled_into_the_future_is_skipped(): void {
		$id = $this->scheduled( 600 );
		wp_update_post(
			array(
				'ID'            => $id,
				'post_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $this->now + 3600 ) ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $this->now + 3600 ),
			)
		);

		$results = $this->finder()->publish( array( $id ) );

		$this->assertSame( 'future', get_post_status( $id ) );
		$this->assertSame( 'not_missed', $results[0]['reason'] );
	}

	public function test_a_post_of_a_private_type_is_skipped(): void {
		$id      = $this->scheduled( 600, 'perfcron_private' );
		$results = $this->finder()->publish( array( $id ) );

		$this->assertSame( 'future', get_post_status( $id ) );
		$this->assertSame( 'not_public', $results[0]['reason'] );
	}

	public function test_an_unknown_id_is_skipped(): void {
		$results = $this->finder()->publish( array( 987654 ) );
		$this->assertSame( 'not_found', $results[0]['reason'] );
	}

	public function test_a_post_the_user_cannot_publish_is_skipped(): void {
		$id = $this->scheduled( 600 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$results = $this->finder()->publish( array( $id ) );

		$this->assertSame( 'future', get_post_status( $id ) );
		$this->assertSame( 'not_allowed', $results[0]['reason'] );
	}

	public function test_each_publish_is_logged_with_the_run_log_fields(): void {
		$id = $this->scheduled( 600 );
		$this->finder()->publish( array( $id ) );

		$rows = $this->log->recent( 10 );

		$this->assertCount( 1, $rows );
		$this->assertSame( 'publish_future_post', $rows[0]['hook'] );
		$this->assertSame( 'core', $rows[0]['owner'] );
		$this->assertSame( 'ok', $rows[0]['status'] );
		$this->assertSame( 'missed_schedule', $rows[0]['context'] );
		$this->assertSame( 16, strlen( $rows[0]['run_id'] ) );
		$this->assertNull( $rows[0]['error'] );
	}

	public function test_a_batch_keeps_one_result_per_id_in_order(): void {
		$first  = $this->scheduled( 600 );
		$second = $this->scheduled( 700, 'perfcron_private' );
		$third  = $this->scheduled( 800 );

		$results = $this->finder()->publish( array( $third, $second, $first ) );

		$this->assertSame( array( $third, $second, $first ), array_column( $results, 'id' ) );
		$this->assertSame( array( 'published', 'skipped', 'published' ), array_column( $results, 'status' ) );
		$this->assertSame( 2, $this->count_log_rows() );
	}

	public function test_find_sees_only_the_current_site_on_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		$here  = $this->scheduled( 600 );
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		$there = $this->scheduled( 600 );
		restore_current_blog();

		$found = $this->ids( $this->finder()->find() );
		$this->assertSame( array( $here ), $found );
		$this->assertNotContains( $there, $found );
	}

	/**
	 * Rows in the run log.
	 */
	private function count_log_rows(): int {
		return count( $this->log->recent( 1000 ) );
	}
}
