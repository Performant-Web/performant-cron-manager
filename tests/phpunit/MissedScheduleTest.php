<?php
/**
 * SPEC §8 F7, §12 P6: missed `future` posts across public post types are found, and Publish now
 * publishes them through core's own path, logged.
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
		register_post_type( 'perfcron_book', array( 'public' => true ) );
		register_post_type( 'perfcron_secret', array( 'public' => false ) );
		$this->log = new RunLog( $wpdb );
		// A real table: SHOW TABLES misses the suite's temporary tables before MariaDB 11.2.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->missed = new MissedSchedule( $this->log );
	}

	public function tear_down() {
		unregister_post_type( 'perfcron_book' );
		unregister_post_type( 'perfcron_secret' );
		parent::tear_down();
		$this->log->drop_table();
		$this->log->create_table();
	}

	/**
	 * A post stuck in `future` with a publish date this many seconds ago. wp_insert_post() would
	 * publish a past-dated future post at once, so the status and dates are written directly,
	 * as they are on a site whose cron never ran.
	 *
	 * @param string $type    Post type.
	 * @param int    $ago     Seconds since the scheduled time.
	 * @param string $title   Title.
	 */
	public static function stuck_post( string $type, int $ago, string $title = 'Stuck' ): int {
		global $wpdb;
		$id   = self::factory()->post->create(
			array(
				'post_type'   => $type,
				'post_title'  => $title,
				'post_status' => 'draft',
			)
		);
		$when = time() - $ago;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_status'   => 'future',
				'post_date'     => wp_date( 'Y-m-d H:i:s', $when ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $when ),
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * The ids find() returns.
	 *
	 * @return int[]
	 */
	private function found_ids(): array {
		$ids = wp_list_pluck( $this->missed->find()['posts'], 'id' );
		sort( $ids );
		return $ids;
	}

	public function test_finds_missed_posts_across_public_post_types(): void {
		$post = self::stuck_post( 'post', HOUR_IN_SECONDS );
		$page = self::stuck_post( 'page', DAY_IN_SECONDS );
		$book = self::stuck_post( 'perfcron_book', 11 * MINUTE_IN_SECONDS );

		$this->assertSame( array( $post, $page, $book ), $this->found_ids() );
		$this->assertSame( 3, $this->missed->find()['total'] );
	}

	public function test_skips_private_types_posts_within_the_grace_and_posts_still_to_come(): void {
		self::stuck_post( 'perfcron_secret', HOUR_IN_SECONDS );
		self::stuck_post( 'post', 4 * MINUTE_IN_SECONDS );
		self::factory()->post->create(
			array(
				'post_status'   => 'future',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
				'post_date'     => wp_date( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
			)
		);
		self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$this->assertSame( array(), $this->found_ids() );
		$this->assertSame( 0, $this->missed->find()['total'] );
	}

	public function test_the_grace_is_the_overdue_grace_filter(): void {
		$late = self::stuck_post( 'post', 4 * MINUTE_IN_SECONDS );
		add_filter( 'perfcron_overdue_grace', static fn() => MINUTE_IN_SECONDS );

		$this->assertSame( array( $late ), $this->found_ids() );
	}

	public function test_shapes_each_post_for_the_screen(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id   = self::stuck_post( 'perfcron_book', HOUR_IN_SECONDS, 'Spring sale' );
		$post = $this->missed->find()['posts'][0];

		$this->assertSame( $id, $post['id'] );
		$this->assertSame( 'Spring sale', $post['title'] );
		$this->assertSame( 'perfcron_book', $post['post_type'] );
		$this->assertSame( strtotime( get_post( $id )->post_date_gmt . ' UTC' ), $post['scheduled'] );
		$this->assertSame( wp_date( 'Y-m-d H:i:s T', $post['scheduled'] ), $post['scheduled_local'] );
		$this->assertSame( '1 hour ago', $post['scheduled_relative'] );
		$this->assertStringContainsString( 'post=' . $id, $post['edit_link'] );
	}

	public function test_pages_by_fifty_oldest_first(): void {
		$oldest = self::stuck_post( 'post', 2 * DAY_IN_SECONDS );
		for ( $i = 0; $i < 50; $i++ ) {
			self::stuck_post( 'post', HOUR_IN_SECONDS + $i );
		}
		$first = $this->missed->find();

		$this->assertSame( 51, $first['total'] );
		$this->assertCount( 50, $first['posts'] );
		$this->assertSame( $oldest, $first['posts'][0]['id'] );
		$this->assertCount( 1, $this->missed->find( 2 )['posts'] );
	}

	public function test_publish_now_fires_the_transition_and_leaves_the_post_published(): void {
		$id          = self::stuck_post( 'perfcron_book', HOUR_IN_SECONDS, 'Book' );
		$transitions = array();
		add_action(
			'transition_post_status',
			static function ( $new_status, $old_status, $post ) use ( &$transitions ) {
				$transitions[] = array( $post->ID, $old_status, $new_status );
			},
			10,
			3
		);

		$result = $this->missed->publish( array( $id ) );

		$this->assertSame( array( array( $id, 'future', 'publish' ) ), $transitions );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame(
			array(
				array(
					'id'    => $id,
					'title' => 'Book',
				),
			),
			$result['published']
		);
		$this->assertSame( array(), $result['skipped'] );
		$this->assertSame( array(), $this->found_ids() );
	}

	public function test_publish_now_logs_one_row_per_post(): void {
		$first  = self::stuck_post( 'post', HOUR_IN_SECONDS );
		$second = self::stuck_post( 'page', HOUR_IN_SECONDS );
		$this->missed->publish( array( $first, $second ) );

		$rows = $this->log->recent();
		$this->assertCount( 2, $rows );
		foreach ( $rows as $row ) {
			$this->assertSame( 'publish_future_post', $row['hook'] );
			$this->assertSame( 'missed_publish', $row['context'] );
			$this->assertSame( 'ok', $row['status'] );
			$this->assertSame( 'core', $row['owner'] );
		}
	}

	public function test_skips_posts_that_are_not_missed(): void {
		$published = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$secret    = self::stuck_post( 'perfcron_secret', HOUR_IN_SECONDS );
		$early     = self::stuck_post( 'post', MINUTE_IN_SECONDS );
		$missing   = $published + 1000;

		$result = $this->missed->publish( array( $published, $secret, $early, $missing ) );

		$this->assertSame( array(), $result['published'] );
		$this->assertSame( array( $published, $secret, $early, $missing ), wp_list_pluck( $result['skipped'], 'id' ) );
		foreach ( $result['skipped'] as $skipped ) {
			$this->assertNotSame( '', $skipped['reason'] );
		}
		$this->assertSame( 'future', get_post_status( $secret ) );
		$this->assertSame( 'future', get_post_status( $early ) );
		$this->assertSame( array(), $this->log->recent() );
	}

	public function test_an_id_sent_twice_is_published_once(): void {
		$id     = self::stuck_post( 'post', HOUR_IN_SECONDS );
		$result = $this->missed->publish( array( $id, $id ) );

		$this->assertCount( 1, $result['published'] );
		$this->assertCount( 1, $this->log->recent() );
	}

	public function test_a_publish_that_does_not_take_is_logged_as_failed_and_reported(): void {
		global $wpdb;
		$id = self::stuck_post( 'post', HOUR_IN_SECONDS );
		// Another plugin puts the post back to `future` as it is published.
		$revert = static function ( $new_status, $old_status, $post ) use ( $wpdb ) {
			if ( 'publish' === $new_status ) {
				$wpdb->update( $wpdb->posts, array( 'post_status' => 'future' ), array( 'ID' => $post->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the test fakes a plugin that reverts the publish.
				clean_post_cache( $post->ID );
			}
		};
		add_action( 'transition_post_status', $revert, 10, 3 );
		$result = $this->missed->publish( array( $id ) );
		remove_action( 'transition_post_status', $revert, 10 );

		$this->assertSame( array(), $result['published'] );
		$this->assertSame( array( $id ), wp_list_pluck( $result['skipped'], 'id' ) );
		$this->assertSame( 'WordPress did not publish this post.', $result['skipped'][0]['reason'] );
		$rows = $this->log->recent();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'failed', $rows[0]['status'] );
		$this->assertSame( 'WordPress did not publish this post.', $rows[0]['error'] );
		$this->assertSame( 'missed_publish', $rows[0]['context'] );
	}

	public function test_a_hook_that_throws_is_logged_as_failed_with_its_message(): void {
		$id    = self::stuck_post( 'post', HOUR_IN_SECONDS );
		$throw = static function (): void {
			throw new \RuntimeException( 'Broken publish hook' );
		};
		add_action( 'transition_post_status', $throw );
		$result = $this->missed->publish( array( $id ) );
		remove_action( 'transition_post_status', $throw );

		$this->assertSame( array(), $result['published'] );
		$this->assertSame( array( $id ), wp_list_pluck( $result['skipped'], 'id' ) );
		$this->assertStringStartsWith( 'Broken publish hook (MissedScheduleTest.php:', $result['skipped'][0]['reason'] );
		$rows = $this->log->recent();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'failed', $rows[0]['status'] );
		$this->assertSame( $result['skipped'][0]['reason'], $rows[0]['error'] );
	}
}
