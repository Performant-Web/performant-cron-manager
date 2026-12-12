<?php
/**
 * F7 missed schedule (SPEC §8 F7, §9 #9, §12 P6).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\MissedSchedule;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Covers MissedSchedule and its two routes.
 */
class MissedScheduleTest extends WP_UnitTestCase {

	/**
	 * Run log the component writes to.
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

	/**
	 * A real log table (see TickRecorderTest) and a fresh REST server.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb, $wp_rest_server;
		$this->log = new RunLog( $wpdb );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->missed   = new MissedSchedule( $this->log );
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	/**
	 * Drop the table after the rollback: DROP TABLE commits.
	 */
	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * Insert a scheduled post.
	 *
	 * @param int                  $seconds_ago How long ago it was due.
	 * @param array<string, mixed> $args        Overrides.
	 */
	private function scheduled( int $seconds_ago, array $args = array() ): int {
		$gmt = gmdate( 'Y-m-d H:i:s', time() - $seconds_ago );
		$id  = self::factory()->post->create(
			array_merge(
				array(
					'post_status'   => 'future',
					'post_date'     => get_date_from_gmt( $gmt ),
					'post_date_gmt' => $gmt,
				),
				$args
			)
		);
		// wp_insert_post() turns a past `future` post into `publish`; a missed post is one cron never got to.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'future' ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * Send a request as the given role.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path after the namespace.
	 * @param array<string, mixed> $params Body params.
	 * @param string               $role   User role, or '' for nobody.
	 * @param bool                 $nonce  Whether to send a valid nonce.
	 * @return \WP_REST_Response
	 */
	private function request( string $method, string $path, array $params = array(), string $role = 'administrator', bool $nonce = true ) {
		wp_set_current_user( '' === $role ? 0 : self::factory()->user->create( array( 'role' => $role ) ) );
		$request = new WP_REST_Request( $method, '/performant-cron/v1' . $path );
		$request->set_body_params( $params );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		return rest_do_request( $request );
	}

	public function test_301_seconds_late_is_missed_and_300_is_not(): void {
		$late  = $this->scheduled( 301 );
		$exact = $this->scheduled( 300 );
		// Fixed clock so the boundary does not depend on how long the test takes.
		$now   = (int) strtotime( get_post( $exact )->post_date_gmt . ' UTC' ) + 300;
		$found = ( new MissedSchedule( $this->log, fn() => $now ) )->find();

		$this->assertSame( array( $late ), array_column( $found, 'id' ) );
		$this->assertGreaterThanOrEqual( 301, $found[0]['seconds_late'] );
	}

	public function test_item_shape(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) ); // The edit link needs edit_post.
		$id   = $this->scheduled( 1000, array( 'post_title' => 'Late one' ) );
		$item = $this->missed->find()[0];

		$this->assertSame( array( 'id', 'title', 'post_type', 'scheduled_gmt', 'seconds_late', 'edit_link' ), array_keys( $item ) );
		$this->assertSame( $id, $item['id'] );
		$this->assertSame( 'Late one', $item['title'] );
		$this->assertSame( 'post', $item['post_type'] );
		$this->assertSame( gmdate( 'c', (int) strtotime( get_post( $id )->post_date_gmt . ' UTC' ) ), $item['scheduled_gmt'] );
		$this->assertStringContainsString( 'post=' . $id, $item['edit_link'] );
	}

	public function test_only_public_post_types_and_only_future_status(): void {
		register_post_type( 'perfcron_private', array( 'public' => false ) );
		register_post_type( 'perfcron_public', array( 'public' => true ) );
		$page    = $this->scheduled( 1000, array( 'post_type' => 'page' ) );
		$custom  = $this->scheduled( 1000, array( 'post_type' => 'perfcron_public' ) );
		$private = $this->scheduled( 1000, array( 'post_type' => 'perfcron_private' ) );
		$draft   = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$ahead   = $this->scheduled( -3600 );

		$ids = array_column( $this->missed->find(), 'id' );
		sort( $ids );

		$this->assertSame( array( $page, $custom ), $ids );
		$this->assertNotContains( $private, $ids );
		$this->assertNotContains( $draft, $ids );
		$this->assertNotContains( $ahead, $ids );
		unregister_post_type( 'perfcron_private' );
		unregister_post_type( 'perfcron_public' );
	}

	public function test_oldest_first_and_at_most_100(): void {
		$oldest = $this->scheduled( 99999 );
		for ( $i = 0; $i < 100; $i++ ) {
			$this->scheduled( 1000 + $i );
		}
		$found = $this->missed->find();

		$this->assertCount( 100, $found );
		$this->assertSame( $oldest, $found[0]['id'] );
		$this->assertGreaterThanOrEqual( $found[1]['seconds_late'], $found[0]['seconds_late'] );
	}

	public function test_publish_fires_normal_hooks_and_logs(): void {
		$id    = $this->scheduled( 1000 );
		$moves = array();
		add_action(
			'transition_post_status',
			static function ( $to, $old, $post ) use ( &$moves, $id ) {
				if ( $post->ID === $id ) {
					$moves[] = $old . '>' . $to;
				}
			},
			10,
			3
		);

		$result = $this->missed->publish( array( $id ) );

		$this->assertSame(
			array(
				array(
					'id'     => $id,
					'status' => 'published',
					'reason' => '',
				),
			),
			$result
		);
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( array( 'future>publish' ), $moves );
		$row = $this->log->recent( 1 )[0];
		$this->assertSame( 'publish_future_post', $row['hook'] );
		$this->assertSame( 'core', $row['owner'] );
		$this->assertSame( 'ok', $row['status'] );
		$this->assertSame( 'missed_schedule', $row['context'] );
	}

	public function test_publish_skips_posts_that_changed_meanwhile(): void {
		$published = $this->scheduled( 1000 );
		$edited    = $this->scheduled( 1000 );
		$private   = $this->scheduled( 1000 );
		$fresh     = $this->scheduled( 100 );
		$draft     = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		register_post_type( 'perfcron_private', array( 'public' => false ) );
		set_post_type( $private, 'perfcron_private' );
		wp_publish_post( $published );
		$future = gmdate( 'Y-m-d H:i:s', time() + 3600 );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => $future ), array( 'ID' => $edited ) );
		clean_post_cache( $edited );

		$results = $this->missed->publish( array( $published, $edited, $private, $fresh, $draft, 999999 ) );

		$this->assertSame( array( 'not_scheduled', 'not_missed', 'not_public_type', 'not_missed', 'not_scheduled', 'not_found' ), array_column( $results, 'reason' ) );
		$this->assertSame( array_fill( 0, 6, 'skipped' ), array_column( $results, 'status' ) );
		$this->assertSame( 'future', get_post_status( $edited ) );
		$this->assertSame( array(), $this->log->recent() );
		unregister_post_type( 'perfcron_private' );
	}

	public function test_route_lists_and_publishes_for_an_admin(): void {
		$id = $this->scheduled( 1000 );

		$list = $this->request( 'GET', '/missed' );
		$this->assertSame( 200, $list->get_status() );
		$this->assertSame( array( $id ), array_column( $list->get_data(), 'id' ) );

		$publish = $this->request( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );
		$this->assertSame( 200, $publish->get_status() );
		$this->assertSame( 'published', $publish->get_data()[0]['status'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_routes_reject_a_user_without_the_capability(): void {
		$id = $this->scheduled( 1000 );

		$this->assertSame( 403, $this->request( 'GET', '/missed', array(), 'editor' )->get_status() );
		$this->assertSame( 403, $this->request( 'POST', '/missed/publish', array( 'ids' => array( $id ) ), 'editor' )->get_status() );
		$this->assertSame( 401, $this->request( 'GET', '/missed', array(), '' )->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	public function test_publish_route_needs_a_nonce(): void {
		$id       = $this->scheduled( 1000 );
		$response = $this->request( 'POST', '/missed/publish', array( 'ids' => array( $id ) ), 'administrator', false );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	/**
	 * Bad `ids` get a 400.
	 *
	 * @dataProvider bad_ids
	 * @param mixed $ids Value for `ids`.
	 */
	public function test_publish_route_rejects_bad_ids( $ids ): void {
		$params = null === $ids ? array() : array( 'ids' => $ids );
		$this->assertSame( 400, $this->request( 'POST', '/missed/publish', $params )->get_status() );
	}

	/**
	 * Invalid `ids` values.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public static function bad_ids(): array {
		return array(
			'missing'   => array( null ),
			'empty'     => array( array() ),
			'not list'  => array( 'abc' ),
			'zero'      => array( array( 0 ) ),
			'negative'  => array( array( -3 ) ),
			'string'    => array( array( 'abc' ) ),
			'float'     => array( array( 1.5 ) ),
			'101 items' => array( range( 1, 101 ) ),
		);
	}

	public function test_publish_route_accepts_exactly_100_ids(): void {
		$response = $this->request( 'POST', '/missed/publish', array( 'ids' => range( 900001, 900100 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 100, $response->get_data() );
	}

	/**
	 * On multisite, find() reads only the current site's posts.
	 */
	public function test_find_sees_only_the_current_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$here  = $this->scheduled( 1000 );
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		$there = $this->scheduled( 1000 );
		restore_current_blog();

		$ids = array_column( $this->missed->find(), 'id' );
		$this->assertContains( $here, $ids );
		$this->assertNotContains( $there, $ids );

		switch_to_blog( $other );
		$this->assertSame( array( $there ), array_column( $this->missed->find(), 'id' ) );
		restore_current_blog();
	}
}
