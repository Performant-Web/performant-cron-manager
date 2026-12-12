<?php
/**
 * SPEC §8 F7, §9 (MissedSchedule): find future posts whose time passed, and publish them through wp_publish_post.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\MissedSchedule;
use WP_UnitTestCase;

/**
 * Covers MissedSchedule::find() and publish(). The clock is fixed so the 300-second boundary is exact.
 */
class MissedScheduleTest extends WP_UnitTestCase {

	private const PRIVATE_TYPE = 'perfcron_private';

	/**
	 * Fixed "now" for the component and the posts.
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
		// A real table, not the test suite's temporary one (see RunLogTest).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->missed = new MissedSchedule( $this->log, $this->now );
		register_post_type( self::PRIVATE_TYPE, array( 'public' => false ) );
		// Edit links need a user who may edit.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		unregister_post_type( self::PRIVATE_TYPE );
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * A future post whose publish time was $seconds_late seconds before the fixed "now".
	 *
	 * WordPress publishes a future post whose date has already passed when it is inserted, so the
	 * date is moved back afterwards. That is the state a missed cron leaves behind.
	 *
	 * @param int    $seconds_late Seconds past the publish time.
	 * @param string $type         Post type.
	 */
	private function missed_post( int $seconds_late, string $type = 'post' ): int {
		$future = gmdate( 'Y-m-d H:i:s', $this->now + HOUR_IN_SECONDS );
		$id     = self::factory()->post->create(
			array(
				'post_type'     => $type,
				'post_status'   => 'future',
				'post_date'     => get_date_from_gmt( $future ),
				'post_date_gmt' => $future,
			)
		);

		$late = gmdate( 'Y-m-d H:i:s', $this->now - $seconds_late );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_date'     => get_date_from_gmt( $late ),
				'post_date_gmt' => $late,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * IDs from find().
	 *
	 * @return int[]
	 */
	private function found_ids(): array {
		return array_map( 'intval', wp_list_pluck( $this->missed->find(), 'id' ) );
	}

	public function test_a_post_is_missed_only_when_more_than_300_seconds_late(): void {
		$this->missed_post( 299 );
		$this->missed_post( 300 );
		$missed = $this->missed_post( 301 );

		$this->assertSame( array( $missed ), $this->found_ids() );
	}

	public function test_only_public_post_types_are_found(): void {
		$public = $this->missed_post( 600 );
		$this->missed_post( 600, self::PRIVATE_TYPE );

		$this->assertSame( array( $public ), $this->found_ids() );
	}

	public function test_lists_oldest_first_and_at_most_100(): void {
		for ( $i = 0; $i < 101; $i++ ) {
			$this->missed_post( 400 + $i );
		}

		$found = $this->missed->find();
		$this->assertCount( 100, $found );
		$this->assertSame( 500, $found[0]['seconds_late'], 'The oldest post comes first.' );
		$this->assertSame( 401, end( $found )['seconds_late'], 'The newest one is cut off by the limit, not the oldest.' );
	}

	public function test_each_item_has_id_title_type_time_lateness_and_edit_link(): void {
		$id   = $this->missed_post( 900 );
		$item = $this->missed->find()[0];

		$this->assertSame( $id, $item['id'] );
		$this->assertSame( get_the_title( $id ), $item['title'] );
		$this->assertSame( 'post', $item['post_type'] );
		$this->assertSame( gmdate( DATE_ATOM, $this->now - 900 ), $item['scheduled_gmt'] );
		$this->assertSame( 900, $item['seconds_late'] );
		$this->assertStringContainsString( 'post=' . $id, $item['edit_link'] );
	}

	public function test_publish_publishes_through_wp_publish_post_and_logs_it(): void {
		$id = $this->missed_post( 900 );

		$transitions = array();
		add_action(
			'transition_post_status',
			static function ( $new_status, $old_status, $post ) use ( &$transitions, $id ): void {
				if ( $post->ID === $id ) {
					$transitions[] = "$old_status>$new_status";
				}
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
					'reason' => null,
				),
			),
			$results
		);
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( array( 'future>publish' ), $transitions, 'The normal status hooks fire.' );

		$rows = $this->log->recent();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'publish_future_post', $rows[0]['hook'] );
		$this->assertSame( 'core', $rows[0]['owner'] );
		$this->assertSame( 'ok', $rows[0]['status'] );
		$this->assertSame( 'missed_schedule', $rows[0]['context'] );
	}

	public function test_skips_each_id_that_is_no_longer_a_missed_post(): void {
		$published_meanwhile = $this->missed_post( 900 );
		wp_publish_post( $published_meanwhile );
		$not_late = $this->missed_post( 120 );
		$private  = $this->missed_post( 900, self::PRIVATE_TYPE );
		$gone     = $this->missed_post( 900 );
		wp_delete_post( $gone, true );

		$results = $this->missed->publish( array( $published_meanwhile, $not_late, $private, $gone ) );

		$this->assertSame( array( $published_meanwhile, $not_late, $private, $gone ), array_column( $results, 'id' ) );
		$this->assertSame( array( 'skipped', 'skipped', 'skipped', 'skipped' ), array_column( $results, 'status' ) );
		foreach ( $results as $result ) {
			$this->assertNotEmpty( $result['reason'] );
		}
		$this->assertSame( 'future', get_post_status( $not_late ) );
		$this->assertSame( 'future', get_post_status( $private ) );
		$this->assertSame( array(), $this->log->recent(), 'Skipped posts are not logged as published.' );
	}

	public function test_multisite_finds_only_the_current_sites_posts(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; bin/check --full runs the multisite suite.' );
		}
		$here  = $this->missed_post( 900 );
		$other = self::factory()->blog->create();

		switch_to_blog( $other );
		$there = $this->missed_post( 900 );
		$this->assertSame( array( $there ), $this->found_ids() );
		restore_current_blog();

		$this->assertSame( array( $here ), $this->found_ids() );
	}
}
