<?php
/**
 * SPEC §8 F7: find and publish missed scheduled posts, and the /missed routes.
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

	/**
	 * Fixed "current" time for find() and publish().
	 *
	 * @var int
	 */
	private int $now;

	/**
	 * Component under test.
	 *
	 * @var MissedSchedule
	 */
	private MissedSchedule $missed;

	public function set_up() {
		parent::set_up();
		global $wpdb, $wp_rest_server;
		( new RunLog( $wpdb ) )->create_table();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}perfcron_log" ); // phpcs:ignore WordPress.DB
		$this->now      = 1800000000;
		$this->missed   = new MissedSchedule( new RunLog( $wpdb ) );
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Insert a future post that is $late seconds late at $this->now.
	 *
	 * @param int    $late Seconds late.
	 * @param string $type Post type.
	 */
	private function future_post( int $late, string $type = 'post' ): int {
		$gmt = gmdate( 'Y-m-d H:i:s', $this->now - $late );
		return self::factory()->post->create(
			array(
				'post_type'     => $type,
				'post_status'   => 'future',
				'post_date'     => $gmt,
				'post_date_gmt' => $gmt,
			)
		);
	}

	/**
	 * Insert a future post that is $late seconds late right now (wp_insert_post would publish it, so the date is moved after).
	 *
	 * @param int $late Seconds late.
	 */
	private function late_now( int $late ): int {
		global $wpdb;
		$id  = self::factory()->post->create(
			array(
				'post_status'   => 'future',
				'post_date'     => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$gmt = gmdate( 'Y-m-d H:i:s', time() - $late );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->posts,
			array(
				'post_date'     => $gmt,
				'post_date_gmt' => $gmt,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * Ids of the missed posts at the fixed time.
	 *
	 * @return int[]
	 */
	private function ids(): array {
		return array_column( $this->missed->find( $this->now ), 'id' );
	}

	public function test_boundary_300_is_not_missed_301_is(): void {
		$on_time = $this->future_post( 300 );
		$late    = $this->future_post( 301 );
		$this->assertSame( array( $late ), $this->ids() );
		$this->assertNotContains( $on_time, $this->ids() );
	}

	public function test_item_shape_and_oldest_first(): void {
		$newer = $this->future_post( 1000 );
		$older = $this->future_post( 5000 );
		$items = $this->missed->find( $this->now );
		$this->assertSame( array( $older, $newer ), array_column( $items, 'id' ) );
		$this->assertSame( array( 'id', 'title', 'post_type', 'scheduled_gmt', 'seconds_late', 'edit_link' ), array_keys( $items[0] ) );
		$this->assertSame( 5000, $items[0]['seconds_late'] );
		$this->assertSame( gmdate( 'c', $this->now - 5000 ), $items[0]['scheduled_gmt'] );
		$this->assertSame( 'post', $items[0]['post_type'] );
	}

	public function test_only_public_post_types(): void {
		register_post_type( 'perfcron_pub', array( 'public' => true ) );
		register_post_type( 'perfcron_priv', array( 'public' => false ) );
		$page = $this->future_post( 600, 'page' );
		$pub  = $this->future_post( 600, 'perfcron_pub' );
		$priv = $this->future_post( 600, 'perfcron_priv' );
		$ids  = $this->ids();
		$this->assertContains( $page, $ids );
		$this->assertContains( $pub, $ids );
		$this->assertNotContains( $priv, $ids );
		$this->assertSame( array( 'not_public_type' ), array_column( $this->missed->publish( array( $priv ), $this->now ), 'reason' ) );
		unregister_post_type( 'perfcron_pub' );
		unregister_post_type( 'perfcron_priv' );
	}

	public function test_find_returns_at_most_100(): void {
		for ( $i = 0; $i < 102; $i++ ) {
			$this->future_post( 400 + $i );
		}
		$this->assertCount( 100, $this->missed->find( $this->now ) );
	}

	public function test_publish_fires_normal_hooks_and_logs(): void {
		$id   = $this->future_post( 900 );
		$seen = array();
		add_action(
			'transition_post_status',
			static function ( $to, $old, $post ) use ( &$seen ) {
				$seen[] = array( $old, $to, $post->ID );
			},
			10,
			3
		);

		$result = $this->missed->publish( array( $id ), $this->now );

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
		$this->assertContains( array( 'future', 'publish', $id ), $seen );

		global $wpdb;
		$rows = ( new RunLog( $wpdb ) )->recent( 5 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'publish_future_post', $rows[0]['hook'] );
		$this->assertSame( 'core', $rows[0]['owner'] );
		$this->assertSame( 'ok', $rows[0]['status'] );
		$this->assertSame( 'missed_schedule', $rows[0]['context'] );
	}

	public function test_post_published_or_edited_meanwhile_is_skipped(): void {
		$published = $this->future_post( 900 );
		$edited    = $this->future_post( 900 );
		$gone      = $this->future_post( 900 );
		wp_publish_post( $published );
		$future = gmdate( 'Y-m-d H:i:s', $this->now + 3600 );
		wp_update_post(
			array(
				'ID'            => $edited,
				'post_status'   => 'future',
				'post_date'     => $future,
				'post_date_gmt' => $future,
			)
		);
		wp_delete_post( $gone, true );

		$results = $this->missed->publish( array( $published, $edited, $gone ), $this->now );

		$this->assertSame( array( 'skipped', 'skipped', 'skipped' ), array_column( $results, 'status' ) );
		$this->assertSame( array( 'not_scheduled', 'not_late', 'not_found' ), array_column( $results, 'reason' ) );
		$this->assertSame( 'future', get_post_status( $edited ) );
	}

	public function test_multisite_find_sees_only_the_current_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		$here  = $this->future_post( 900 );
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		$there = $this->future_post( 900 );
		$this->assertSame( array( $there ), $this->ids() );
		restore_current_blog();
		$this->assertNotContains( $there, array_diff( $this->ids(), array( $here ) ) );
		$this->assertContains( $here, $this->ids() );
	}

	/**
	 * Send a request to a /missed route.
	 *
	 * @param string $method  HTTP method.
	 * @param string $path    Path after the namespace.
	 * @param array  $body    JSON body.
	 * @param bool   $nonce   Whether to send a nonce.
	 * @return \WP_REST_Response
	 */
	private function request( string $method, string $path, array $body = array(), bool $nonce = true ) {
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

	public function test_routes_reject_users_without_the_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->request( 'GET', '/missed' )->get_status() );
		$this->assertSame( 403, $this->request( 'POST', '/missed/publish', array( 'ids' => array( 1 ) ) )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->request( 'GET', '/missed' )->get_status() );
	}

	public function test_routes_reject_a_missing_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 'perfcron_bad_nonce', $this->request( 'GET', '/missed', array(), false )->get_data()['code'] );
	}

	public function test_get_missed_lists_late_posts(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id       = $this->late_now( 3600 );
		$response = $this->request( 'GET', '/missed' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $id ), array_column( $response->get_data(), 'id' ) );
	}

	/**
	 * Bad ids are a 400.
	 *
	 * @dataProvider bad_ids
	 * @param mixed $ids Bad ids value.
	 */
	public function test_publish_route_rejects_bad_ids( $ids ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = $this->request( 'POST', '/missed/publish', array( 'ids' => $ids ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_param', $response->get_data()['code'] );
	}

	/**
	 * Invalid ids values.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function bad_ids(): array {
		return array(
			'empty'     => array( array() ),
			'101 items' => array( range( 1, 101 ) ),
			'zero'      => array( array( 0 ) ),
			'negative'  => array( array( -3 ) ),
			'string'    => array( array( 'abc' ) ),
		);
	}

	public function test_publish_route_publishes_and_reports(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id       = $this->late_now( 3600 );
		$response = $this->request( 'POST', '/missed/publish', array( 'ids' => array( $id, 999999 ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'published', 'skipped' ), array_column( $response->get_data(), 'status' ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}
}
