<?php
/**
 * SPEC §8 F7 and §9: find and publish missed scheduled posts, and the REST routes.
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
 * Covers MissedSchedule and GET /missed, POST /missed/publish.
 */
class MissedScheduleTest extends WP_UnitTestCase {

	private const NOW = 1900000000;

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
		global $wpdb, $wp_rest_server;
		// A real table, created before the test transaction starts: DDL would commit it and keep the posts.
		$this->log = new RunLog( $wpdb );
		$this->log->drop_table();
		$this->log->create_table();
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->missed = new MissedSchedule( $this->log );

		register_post_type( 'perfcron_hidden', array( 'public' => false ) );
		register_post_type( 'perfcron_book', array( 'public' => true ) );
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		unregister_post_type( 'perfcron_hidden' );
		unregister_post_type( 'perfcron_book' );
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * Create a scheduled post that is $late seconds late at NOW.
	 *
	 * @param int                  $late Seconds past its time.
	 * @param array<string, mixed> $args Overrides.
	 */
	private function scheduled( int $late, array $args = array() ): int {
		global $wpdb;
		$gmt = gmdate( 'Y-m-d H:i:s', self::NOW - $late );
		$id  = self::factory()->post->create( array_merge( array( 'post_status' => 'draft' ), $args ) );
		// wp_insert_post() would publish a "future" post whose time has passed, so set the row directly.
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->posts,
			array(
				'post_status'   => 'future',
				'post_date_gmt' => $gmt,
				'post_date'     => get_date_from_gmt( $gmt ),
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}

	public function test_300_seconds_late_is_not_missed_and_301_is(): void {
		$on_time = $this->scheduled( 300 );
		$late    = $this->scheduled( 301 );

		$this->assertSame( array( $late ), array_column( $this->missed->find( self::NOW ), 'id' ) );
		$this->assertNotContains( $on_time, array_column( $this->missed->find( self::NOW ), 'id' ) );
	}

	public function test_items_have_the_documented_shape_and_oldest_comes_first(): void {
		$newer = $this->scheduled( 1000, array( 'post_title' => 'Newer' ) );
		$older = $this->scheduled( 5000, array( 'post_title' => 'Older' ) );

		$items = $this->missed->find( self::NOW );

		$this->assertSame( array( $older, $newer ), array_column( $items, 'id' ) );
		$this->assertSame( array( 'id', 'title', 'post_type', 'scheduled_gmt', 'seconds_late', 'edit_link' ), array_keys( $items[0] ) );
		$this->assertSame( 'Older', $items[0]['title'] );
		$this->assertSame( 'post', $items[0]['post_type'] );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', self::NOW - 5000 ), $items[0]['scheduled_gmt'] );
		$this->assertSame( 5000, $items[0]['seconds_late'] );
	}

	public function test_every_public_post_type_is_found_and_non_public_ones_are_not(): void {
		$post   = $this->scheduled( 1000 );
		$page   = $this->scheduled( 1000, array( 'post_type' => 'page' ) );
		$custom = $this->scheduled( 1000, array( 'post_type' => 'perfcron_book' ) );
		$hidden = $this->scheduled( 1000, array( 'post_type' => 'perfcron_hidden' ) );

		$ids = array_column( $this->missed->find( self::NOW ), 'id' );

		$this->assertEqualsCanonicalizing( array( $post, $page, $custom ), $ids );
		$this->assertNotContains( $hidden, $ids );
	}

	public function test_find_returns_at_most_100_oldest_first(): void {
		foreach ( range( 1, 102 ) as $i ) {
			$this->scheduled( 1000 + $i );
		}

		$items = $this->missed->find( self::NOW );

		$this->assertCount( 100, $items );
		$this->assertSame( 1102, $items[0]['seconds_late'] );
		$this->assertSame( 1003, $items[99]['seconds_late'] );
	}

	public function test_publish_uses_wp_publish_post_so_hooks_fire(): void {
		$id          = $this->scheduled( 1000 );
		$transitions = array();
		add_action(
			'transition_post_status',
			static function ( $to, $old, $post ) use ( &$transitions ) {
				$transitions[] = array( $old, $to, $post->ID );
			},
			10,
			3
		);

		$results = $this->missed->publish( array( $id ), self::NOW );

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
		$this->assertContains( array( 'future', 'publish', $id ), $transitions );
	}

	public function test_publish_writes_a_log_row(): void {
		$id = $this->scheduled( 1000 );

		$this->missed->publish( array( $id ), self::NOW );

		$rows = $this->log->recent( 5 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'publish_future_post', $rows[0]['hook'] );
		$this->assertSame( 'core', $rows[0]['owner'] );
		$this->assertSame( 'ok', $rows[0]['status'] );
		$this->assertSame( 'missed_schedule', $rows[0]['context'] );
	}

	public function test_publish_skips_posts_that_changed_meanwhile_and_logs_nothing_for_them(): void {
		$published = $this->scheduled( 1000 );
		wp_publish_post( $published );
		$not_late = $this->scheduled( 100 );
		$hidden   = $this->scheduled( 1000, array( 'post_type' => 'perfcron_hidden' ) );
		$draft    = self::factory()->post->create( array( 'post_status' => 'draft' ) );

		$results = $this->missed->publish( array( $published, $not_late, $hidden, $draft, 999999 ), self::NOW );

		$this->assertSame( array_fill( 0, 5, 'skipped' ), array_column( $results, 'status' ) );
		$this->assertSame( array( 'not_future', 'not_missed', 'not_public_type', 'not_future', 'not_found' ), array_column( $results, 'reason' ) );
		$this->assertSame( 'future', get_post_status( $not_late ) );
		$this->assertSame( 'future', get_post_status( $hidden ) );
		$this->assertSame( array(), $this->log->recent( 5 ) );
	}

	public function test_publish_handles_a_repeated_id_once(): void {
		$id = $this->scheduled( 1000 );

		$results = $this->missed->publish( array( $id, $id ), self::NOW );

		$this->assertCount( 1, $results );
		$this->assertCount( 1, $this->log->recent( 5 ) );
	}

	/**
	 * Send a request as an administrator unless told otherwise.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Route path.
	 * @param array<string, mixed> $body   JSON body.
	 * @param bool                 $nonce  Send a valid nonce.
	 */
	private function request( string $method, string $path, array $body = array(), bool $nonce = true ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, '/performant-cron/v1' . $path );
		if ( $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		return rest_do_request( $request );
	}

	public function test_routes_reject_a_user_without_the_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->request( 'GET', '/missed' )->get_status() );
		$this->assertSame( 403, $this->request( 'POST', '/missed/publish', array( 'ids' => array( 1 ) ) )->get_status() );
	}

	public function test_routes_reject_a_missing_nonce_and_anonymous_users(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = $this->request( 'GET', '/missed', array(), false );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'perfcron_bad_nonce', $response->get_data()['code'] );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->request( 'GET', '/missed' )->get_status() );
	}

	public function test_get_missed_returns_find(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->scheduled( self::NOW - time() + 1000 );

		$response = $this->request( 'GET', '/missed' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $id ), array_column( $response->get_data(), 'id' ) );
	}

	/**
	 * A bad `ids` value is a 400.
	 *
	 * @dataProvider bad_ids
	 * @param mixed $ids Invalid value for `ids`.
	 */
	public function test_publish_route_rejects_bad_ids( $ids ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$response = $this->request( 'POST', '/missed/publish', array( 'ids' => $ids ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_param', $response->get_data()['code'] );
	}

	/**
	 * Invalid `ids` values.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function bad_ids(): array {
		return array(
			'empty'      => array( array() ),
			'not a list' => array( 'abc' ),
			'zero'       => array( array( 0 ) ),
			'negative'   => array( array( -3 ) ),
			'string'     => array( array( 'abc' ) ),
			'float'      => array( array( 1.5 ) ),
			'101 items'  => array( range( 1, 101 ) ),
		);
	}

	public function test_publish_route_requires_ids(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( 400, $this->request( 'POST', '/missed/publish', array( 'x' => 1 ) )->get_status() );
	}

	public function test_publish_route_accepts_100_ids_and_returns_a_result_each(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$ids = range( 900001, 900100 );

		$response = $this->request( 'POST', '/missed/publish', array( 'ids' => $ids ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $ids, array_column( $response->get_data(), 'id' ) );
	}

	public function test_publish_route_publishes_a_missed_post(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->scheduled( self::NOW - time() + 1000 );

		$response = $this->request( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );

		$this->assertSame( 'published', $response->get_data()[0]['status'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	/**
	 * On multisite, posts of other sites are not found.
	 */
	public function test_find_sees_only_the_current_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$here  = $this->scheduled( 1000 );
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		$this->scheduled( 1000 );
		restore_current_blog();

		$ids = array_column( $this->missed->find( self::NOW ), 'id' );

		$this->assertSame( array( $here ), $ids );
	}
}
