<?php
/**
 * SPEC §8 F7, §12 P6: missed `future` posts of public types are found and published through wp_publish_post.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\MissedSchedule;
use WP_UnitTestCase;

require_once __DIR__ . '/MissedPosts.php';

/**
 * Covers MissedSchedule::find() and MissedSchedule::publish().
 */
class MissedScheduleTest extends WP_UnitTestCase {
	use MissedPosts;

	private const NOW = 1700000000;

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
		// A real table, not a temporary one (see SafeRunnerRouteTest).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->missed = new MissedSchedule( $this->log, static fn(): int => self::NOW );
		register_post_type( 'perfcron_public', array( 'public' => true ) );
		register_post_type( 'perfcron_hidden', array( 'public' => false ) );
	}

	public function tear_down() {
		unregister_post_type( 'perfcron_public' );
		unregister_post_type( 'perfcron_hidden' );
		remove_all_actions( 'transition_post_status' );
		parent::tear_down();
		// After the rollback: DROP TABLE commits, which would keep the test's writes.
		$this->log->drop_table();
	}

	public function test_300_seconds_late_is_not_missed_but_301_is(): void {
		$on_time = $this->make_missed_post( 300 );
		$late    = $this->make_missed_post( 301 );

		$ids = array_column( $this->missed->find(), 'id' );

		$this->assertSame( array( $late ), $ids );
		$this->assertNotContains( $on_time, $ids );
	}

	public function test_finds_every_public_type_and_no_other(): void {
		$post   = $this->make_missed_post( 600 );
		$page   = $this->make_missed_post( 500, 'page' );
		$custom = $this->make_missed_post( 400, 'perfcron_public' );
		$this->make_missed_post( 700, 'perfcron_hidden' );

		$this->assertSame( array( $post, $page, $custom ), array_column( $this->missed->find(), 'id' ) );
	}

	public function test_item_shape(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->make_missed_post( 3600 );

		$items = $this->missed->find();

		$this->assertSame(
			array(
				'id'           => $id,
				'title'        => 'Late by 3600',
				'post_type'    => 'post',
				'scheduled_at' => gmdate( 'Y-m-d\TH:i:s\Z', self::NOW - 3600 ),
				'seconds_late' => 3600,
				'edit_link'    => get_edit_post_link( $id, 'raw' ),
			),
			$items[0]
		);
	}

	public function test_oldest_first_and_at_most_100(): void {
		for ( $i = 1; $i <= 101; $i++ ) {
			$this->make_missed_post( 1000 + $i );
		}

		$items = $this->missed->find();

		$this->assertCount( 100, $items );
		$this->assertSame( 1101, $items[0]['seconds_late'] );
		$this->assertSame( 1002, $items[99]['seconds_late'] );
	}

	public function test_published_and_scheduled_posts_are_not_listed(): void {
		self::factory()->post->create();
		self::factory()->post->create(
			array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$this->assertSame( array(), $this->missed->find() );
	}

	public function test_publish_goes_through_wp_publish_post_and_logs_it(): void {
		$id          = $this->make_missed_post( 900 );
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
					'status' => 'published',
					'reason' => '',
				),
			),
			$results
		);
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertContains( array( $id, 'future', 'publish' ), $transitions );

		$rows = $this->log->recent();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'publish_future_post', $rows[0]['hook'] );
		$this->assertSame( 'core', $rows[0]['owner'] );
		$this->assertSame( 'ok', $rows[0]['status'] );
		$this->assertSame( 'missed_schedule', $rows[0]['context'] );
		$this->assertNull( $rows[0]['error'] );
	}

	public function test_publish_checks_each_post_again_and_skips_with_a_reason(): void {
		$published_meanwhile = $this->make_missed_post( 900 );
		wp_publish_post( $published_meanwhile );
		$not_yet_due = $this->make_missed_post( 300 );
		$hidden      = $this->make_missed_post( 900, 'perfcron_hidden' );
		$missing     = $published_meanwhile + 1000;
		$late        = $this->make_missed_post( 900 );

		$results = $this->missed->publish( array( $published_meanwhile, $not_yet_due, $hidden, $missing, $late ) );

		$this->assertSame(
			array(
				array( $published_meanwhile, 'skipped', 'not_scheduled' ),
				array( $not_yet_due, 'skipped', 'not_missed' ),
				array( $hidden, 'skipped', 'not_public' ),
				array( $missing, 'skipped', 'not_found' ),
				array( $late, 'published', '' ),
			),
			array_map( static fn( array $r ): array => array( $r['id'], $r['status'], $r['reason'] ), $results )
		);
		$this->assertSame( 'future', get_post_status( $not_yet_due ) );
		$this->assertSame( 'future', get_post_status( $hidden ) );
		$this->assertCount( 1, $this->log->recent() );
	}

	public function test_an_id_given_twice_is_published_once(): void {
		$id = $this->make_missed_post( 900 );

		$results = $this->missed->publish( array( $id, $id ) );

		$this->assertSame( array( 'published', 'skipped' ), array_column( $results, 'status' ) );
		$this->assertSame( 'not_scheduled', $results[1]['reason'] );
		$this->assertCount( 1, $this->log->recent() );
	}

	/**
	 * Multisite: only the current site's posts are found (SPEC §3 P6).
	 *
	 * @group ms-required
	 */
	public function test_find_sees_only_the_current_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		// Post IDs can repeat across sites, so the posts are told apart by how late they are.
		$this->make_missed_post( 900 );
		$site_id = self::factory()->blog->create();
		switch_to_blog( $site_id );
		$this->make_missed_post( 800 );
		$found = array_column( $this->missed->find(), 'seconds_late' );
		restore_current_blog();

		$this->assertSame( array( 800 ), $found );
		$this->assertSame( array( 900 ), array_column( $this->missed->find(), 'seconds_late' ) );
	}
}
