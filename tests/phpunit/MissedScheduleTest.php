<?php
/**
 * SPEC §8 F7, §9 (MissedSchedule): find and publish posts whose scheduled time has passed.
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
	 * Run log the publish writes to.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Start each test with a fresh run log table. Table DDL commits implicitly, so the test cleans up itself.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->log = new RunLog( $wpdb );
		// A real table, not the test suite's temporary one (see RunLogTest).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		register_post_type( 'perfcron_book', array( 'public' => true ) );
		register_post_type( 'perfcron_secret', array( 'public' => false ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Remove the table and the test post types.
	 */
	public function tear_down() {
		parent::tear_down();
		unregister_post_type( 'perfcron_book' );
		unregister_post_type( 'perfcron_secret' );
		$this->log->drop_table();
	}

	/**
	 * The service under test.
	 */
	private function schedule(): MissedSchedule {
		return new MissedSchedule( $this->log );
	}

	/**
	 * A post waiting for the given GMT time (a Unix timestamp).
	 *
	 * @param int    $gmt_timestamp When it was scheduled to publish.
	 * @param string $type          Post type.
	 * @param string $title         Post title.
	 */
	private function scheduled_post( int $gmt_timestamp, string $type = 'post', string $title = 'Waiting' ): int {
		$gmt = gmdate( 'Y-m-d H:i:s', $gmt_timestamp );
		$id  = self::factory()->post->create(
			array(
				'post_type'     => $type,
				'post_status'   => 'draft',
				'post_title'    => $title,
				'post_date_gmt' => $gmt,
				'post_date'     => get_date_from_gmt( $gmt ),
			)
		);
		return $this->make_future( $id );
	}

	/**
	 * Mark a post as future without going through wp_insert_post, which publishes a past-dated future post at once.
	 * This is the state cron leaves behind when it doesn't run.
	 *
	 * @param int $id Post ID.
	 */
	private function make_future( int $id ): int {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'future' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the state cron leaves; wp_insert_post can't set it.
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * The IDs find() returns, for a fixed clock.
	 *
	 * @param int $now Unix time.
	 * @return int[]
	 */
	private function missed_ids( int $now ): array {
		return array_column( $this->schedule()->find( $now ), 'id' );
	}

	public function test_a_post_exactly_300_seconds_late_is_not_missed(): void {
		$now = time();
		$id  = $this->scheduled_post( $now - 300 );

		$this->assertNotContains( $id, $this->missed_ids( $now ) );
	}

	public function test_a_post_301_seconds_late_is_missed(): void {
		$now = time();
		$id  = $this->scheduled_post( $now - 301 );

		$this->assertSame( array( $id ), $this->missed_ids( $now ) );
	}

	public function test_a_post_scheduled_in_the_future_is_not_missed(): void {
		$now = time();
		$this->scheduled_post( $now + 3600 );

		$this->assertSame( array(), $this->missed_ids( $now ) );
	}

	public function test_finds_public_post_types_only(): void {
		$now    = time();
		$post   = $this->scheduled_post( $now - 600 );
		$book   = $this->scheduled_post( $now - 600, 'perfcron_book' );
		$secret = $this->scheduled_post( $now - 600, 'perfcron_secret' );

		$ids = $this->missed_ids( $now );
		$this->assertContains( $post, $ids );
		$this->assertContains( $book, $ids );
		$this->assertNotContains( $secret, $ids );
	}

	public function test_find_lists_oldest_first_and_stops_at_100(): void {
		$now = time();
		for ( $i = 0; $i < 101; $i++ ) {
			$this->scheduled_post( $now - 400 - $i, 'post', "Post {$i}" );
		}

		$found = $this->schedule()->find( $now );
		$this->assertCount( 100, $found );
		$this->assertSame( 'Post 100', $found[0]['title'], 'The oldest post comes first.' );
		$this->assertSame( 'Post 1', $found[99]['title'], 'The newest of the 101 is the one left out.' );
	}

	public function test_each_item_has_title_type_schedule_lateness_and_edit_link(): void {
		$now = time();
		$id  = $this->scheduled_post( $now - 900, 'perfcron_book', 'Late book' );

		$item = $this->schedule()->find( $now )[0];
		$this->assertSame( $id, $item['id'] );
		$this->assertSame( 'Late book', $item['title'] );
		$this->assertSame( 'perfcron_book', $item['post_type'] );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', $now - 900 ), $item['scheduled_gmt'] );
		$this->assertSame( 900, $item['seconds_late'] );
		$this->assertStringContainsString( 'post=' . $id, $item['edit_link'] );
	}

	public function test_publish_goes_through_wp_publish_post_so_transition_hooks_fire(): void {
		$id   = $this->scheduled_post( time() - 600 );
		$seen = array();
		$hook = static function ( $to, $from, $post ) use ( &$seen, $id ): void {
			if ( $post->ID === $id ) {
				$seen[] = "{$from}->{$to}";
			}
		};
		add_action( 'transition_post_status', $hook, 10, 3 );

		$results = $this->schedule()->publish( array( $id ) );

		remove_action( 'transition_post_status', $hook, 10 );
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
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( array( 'future->publish' ), $seen );
	}

	public function test_publish_skips_a_post_published_meanwhile(): void {
		$id = $this->scheduled_post( time() - 600 );
		wp_publish_post( $id );

		$results = $this->schedule()->publish( array( $id ) );

		$this->assertSame( 'skipped', $results[0]['status'] );
		$this->assertSame( 'not_scheduled', $results[0]['reason'] );
		$this->assertSame( 'publish', get_post_status( $id ), 'Nothing is published twice.' );
	}

	public function test_publish_skips_a_post_rescheduled_into_the_future(): void {
		$id     = $this->scheduled_post( time() - 600 );
		$future = gmdate( 'Y-m-d H:i:s', time() + 3600 );
		wp_update_post(
			array(
				'ID'            => $id,
				'post_date_gmt' => $future,
				'post_date'     => get_date_from_gmt( $future ),
			)
		);

		$results = $this->schedule()->publish( array( $id ) );

		$this->assertSame( 'skipped', $results[0]['status'] );
		$this->assertSame( 'not_late', $results[0]['reason'] );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_publish_skips_unknown_ids_and_non_public_types_with_a_reason(): void {
		$secret = $this->scheduled_post( time() - 600, 'perfcron_secret' );

		$results = $this->schedule()->publish( array( 999999, $secret ) );

		$this->assertSame( 'not_found', $results[0]['reason'] );
		$this->assertSame( 'not_public', $results[1]['reason'] );
		$this->assertSame( 'future', get_post_status( $secret ), 'The non-public post is left alone.' );
	}

	public function test_publish_writes_one_log_row_per_published_post(): void {
		$first  = $this->scheduled_post( time() - 600 );
		$second = $this->scheduled_post( time() - 700 );

		$this->schedule()->publish( array( $first, $second ) );

		$rows = $this->log->recent( 10 );
		$this->assertCount( 2, $rows );
		foreach ( $rows as $row ) {
			$this->assertSame( 'publish_future_post', $row['hook'] );
			$this->assertSame( 'core', $row['owner'] );
			$this->assertSame( 'ok', $row['status'] );
			$this->assertSame( 'missed_schedule', $row['context'] );
			$this->assertSame( 16, strlen( $row['run_id'] ) );
		}
	}

	public function test_skipped_posts_write_no_log_row(): void {
		$id = $this->scheduled_post( time() - 600 );
		wp_publish_post( $id );

		$this->schedule()->publish( array( $id ) );

		$this->assertCount( 0, $this->log->recent( 10 ) );
	}

	public function test_find_sees_only_the_current_sites_posts(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (bin/check --full runs it).' );
		}
		$now        = time();
		$here       = $this->scheduled_post( $now - 600, 'post', 'Here' );
		$other_blog = self::factory()->blog->create();
		switch_to_blog( $other_blog );
		$this->scheduled_post( $now - 600, 'post', 'There' );
		restore_current_blog();

		$this->assertSame( array( $here ), $this->missed_ids( $now ) );
	}
}
