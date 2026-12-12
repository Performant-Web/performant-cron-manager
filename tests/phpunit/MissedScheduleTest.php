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
 * Covers MissedSchedule and its two REST routes.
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
	 * Class under test.
	 *
	 * @var MissedSchedule
	 */
	private MissedSchedule $missed;

	public function set_up() {
		parent::set_up();
		global $wpdb, $wp_rest_server;
		$this->log = new RunLog( $wpdb );
		// A real table: see TickRecorderTest::set_up().
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->missed   = new MissedSchedule( $this->log );
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * Insert a future post scheduled the given seconds before NOW.
	 *
	 * @param int                  $late Seconds late.
	 * @param array<string, mixed> $args Extra post args.
	 */
	private function scheduled( int $late, array $args = array() ): int {
		return $this->future_post( self::NOW - $late, $args );
	}

	/**
	 * Insert a `future` post at a Unix time. wp_insert_post() turns a past `future` post into `publish`,
	 * so the status is forced in the database, as a stalled cron would leave it.
	 *
	 * @param int                  $time Unix time.
	 * @param array<string, mixed> $args Extra post args.
	 */
	private function future_post( int $time, array $args = array() ): int {
		global $wpdb;
		$gmt = gmdate( 'Y-m-d H:i:s', $time );
		$id  = self::factory()->post->create(
			array_merge(
				array(
					'post_date'     => get_date_from_gmt( $gmt ),
					'post_date_gmt' => $gmt,
				),
				$args
			)
		);
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'future' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * The ids found.
	 *
	 * @return int[]
	 */
	private function found_ids(): array {
		return array_column( $this->missed->find( self::NOW ), 'id' );
	}

	public function test_300_seconds_late_is_not_missed_and_301_is(): void {
		$on_time = $this->scheduled( 300 );
		$late    = $this->scheduled( 301 );
		$this->assertSame( array( $late ), $this->found_ids() );
		$this->assertNotContains( $on_time, $this->found_ids() );
	}

	public function test_item_shape_and_oldest_first(): void {
		$newer = $this->scheduled( 400, array( 'post_title' => 'Newer' ) );
		$older = $this->scheduled( 4000, array( 'post_title' => 'Older' ) );
		$this->as_admin();
		$items = $this->missed->find( self::NOW );
		$this->assertSame( array( $older, $newer ), array_column( $items, 'id' ) );
		$this->assertSame(
			array(
				'id'           => $older,
				'title'        => 'Older',
				'post_type'    => 'post',
				'scheduled_at' => gmdate( 'c', self::NOW - 4000 ),
				'seconds_late' => 4000,
				'edit_link'    => get_edit_post_link( $older, 'raw' ),
			),
			$items[0]
		);
	}

	public function test_only_public_post_types_and_future_status(): void {
		register_post_type( 'perfcron_priv', array( 'public' => false ) );
		register_post_type( 'perfcron_pub', array( 'public' => true ) );
		$page    = $this->scheduled( 1000, array( 'post_type' => 'page' ) );
		$custom  = $this->scheduled( 1000, array( 'post_type' => 'perfcron_pub' ) );
		$private = $this->scheduled( 1000, array( 'post_type' => 'perfcron_priv' ) );
		self::factory()->post->create(
			array(
				'post_status'   => 'draft',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', self::NOW - 1000 ),
			)
		);
		$ids = $this->found_ids();
		sort( $ids );
		$this->assertSame( array( $page, $custom ), $ids );
		$this->assertNotContains( $private, $ids );
		unregister_post_type( 'perfcron_priv' );
		unregister_post_type( 'perfcron_pub' );
	}

	public function test_find_returns_at_most_100_oldest_first(): void {
		for ( $i = 0; $i < 102; $i++ ) {
			$this->scheduled( 1000 + $i );
		}
		$items = $this->missed->find( self::NOW );
		$this->assertCount( 100, $items );
		$this->assertSame( 1101, $items[0]['seconds_late'] );
		$this->assertSame( 1002, $items[99]['seconds_late'] );
	}

	public function test_publish_fires_hooks_and_logs(): void {
		$id    = $this->scheduled( 1000 );
		$fired = array();
		add_action(
			'transition_post_status',
			static function ( $to, $from ) use ( &$fired ) {
				$fired[] = $from . '>' . $to;
			},
			10,
			2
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
		$this->assertContains( 'future>publish', $fired );
		$rows = $this->log->recent( 5 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'publish_future_post', $rows[0]['hook'] );
		$this->assertSame( 'core', $rows[0]['owner'] );
		$this->assertSame( 'ok', $rows[0]['status'] );
		$this->assertSame( 'missed_schedule', $rows[0]['context'] );
	}

	public function test_post_published_meanwhile_is_skipped_and_not_logged(): void {
		global $wpdb;
		$id = $this->scheduled( 1000 );
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
		$results = $this->missed->publish( array( $id ), self::NOW );
		$this->assertSame( 'skipped', $results[0]['status'] );
		$this->assertNotSame( '', $results[0]['reason'] );
		$this->assertSame( array(), $this->log->recent( 5 ) );
	}

	public function test_rescheduled_missing_and_private_type_posts_are_skipped(): void {
		register_post_type( 'perfcron_priv', array( 'public' => false ) );
		$not_late = $this->scheduled( 100 );
		$private  = $this->scheduled( 1000, array( 'post_type' => 'perfcron_priv' ) );
		$results  = $this->missed->publish( array( $not_late, $private, 999999 ), self::NOW );
		$this->assertSame( array( 'skipped', 'skipped', 'skipped' ), array_column( $results, 'status' ) );
		$this->assertSame( 'future', get_post_status( $not_late ) );
		$this->assertSame( 'future', get_post_status( $private ) );
		unregister_post_type( 'perfcron_priv' );
	}

	public function test_find_sees_only_the_current_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		$mine  = $this->scheduled( 1000 );
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		$theirs = $this->future_post( self::NOW - 1000 );
		restore_current_blog();
		$ids = $this->found_ids();
		$this->assertContains( $mine, $ids );
		$this->assertNotContains( $theirs, $ids );
		$this->assertCount( 1, $ids );
	}

	/**
	 * Send a request to the routes.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path.
	 * @param array<string, mixed> $body   JSON body.
	 */
	private function request( string $method, string $path, array $body = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, '/performant-cron/v1' . $path );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		if ( $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	private function as_admin(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
	}

	public function test_routes_reject_a_user_without_the_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->request( 'GET', '/missed' )->get_status() );
		$this->assertSame( 403, $this->request( 'POST', '/missed/publish', array( 'ids' => array( 1 ) ) )->get_status() );
	}

	public function test_get_missed_returns_find(): void {
		$this->as_admin();
		$id       = $this->future_post( time() - 1000 );
		$response = $this->request( 'GET', '/missed' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $id ), array_column( $response->get_data(), 'id' ) );
	}

	public function test_post_publish_publishes_and_returns_results(): void {
		$this->as_admin();
		$id       = $this->future_post( time() - 1000 );
		$response = $this->request( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'published', $response->get_data()[0]['status'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	/**
	 * Bad `ids` are a 400.
	 *
	 * @dataProvider bad_ids
	 * @param mixed $ids Bad value.
	 */
	public function test_publish_route_rejects_bad_ids( $ids ): void {
		$this->as_admin();
		$response = $this->request( 'POST', '/missed/publish', array( 'ids' => $ids ) );
		$this->assertSame( 400, $response->get_status() );
	}

	/**
	 * Values the schema must reject.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public static function bad_ids(): array {
		return array(
			'empty'      => array( array() ),
			'101 items'  => array( range( 1, 101 ) ),
			'zero'       => array( array( 0 ) ),
			'negative'   => array( array( -3 ) ),
			'string'     => array( array( 'abc' ) ),
			'not a list' => array( 'nope' ),
		);
	}

	public function test_publish_route_requires_ids_and_accepts_100(): void {
		$this->as_admin();
		$this->assertSame( 400, $this->request( 'POST', '/missed/publish' )->get_status() );
		$this->assertSame( 200, $this->request( 'POST', '/missed/publish', array( 'ids' => range( 1, 100 ) ) )->get_status() );
	}
}
