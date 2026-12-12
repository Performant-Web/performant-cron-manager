<?php
/**
 * SPEC §8 F7: find and publish missed scheduled posts, and the two REST routes.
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
 * Covers MissedSchedule and its routes.
 */
class MissedScheduleTest extends WP_UnitTestCase {

	/**
	 * Run log.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * The "now" the subject uses, fixed so the 300-second boundary can't flake.
	 *
	 * @var int
	 */
	private int $now = 0;

	public function set_up() {
		global $wpdb, $wp_rest_server;
		parent::set_up();
		$this->now = time();
		$this->log = new RunLog( $wpdb );
		// A real table: see SafeRunnerRouteTest for why the temporary one isn't used.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		register_post_type( 'perfcron_private', array( 'public' => false ) );
		register_post_type( 'perfcron_public', array( 'public' => true ) );
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		unregister_post_type( 'perfcron_private' );
		unregister_post_type( 'perfcron_public' );
		parent::tear_down();
		// After the rollback: DROP TABLE commits, which would keep the test's writes.
		$this->log->drop_table();
	}

	private function subject(): MissedSchedule {
		return new MissedSchedule( $this->log, $this->now );
	}

	/**
	 * Insert a future post scheduled the given number of seconds before NOW.
	 *
	 * @param int                  $late Seconds late.
	 * @param array<string, mixed> $args Extra post args.
	 */
	private function future_post( int $late, array $args = array() ): int {
		global $wpdb;
		// wp_insert_post() turns a `future` post with a past date into `publish`, so set the status afterwards.
		$id   = self::factory()->post->create( array_merge( array( 'post_status' => 'draft' ), $args ) );
		$date = gmdate( 'Y-m-d H:i:s', $this->now - $late );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->posts,
			array(
				'post_status'   => $args['post_status'] ?? 'future',
				'post_date'     => $date,
				'post_date_gmt' => $date,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}

	public function test_300_seconds_late_is_not_missed_and_301_is(): void {
		$on_time = $this->future_post( 300 );
		$late    = $this->future_post( 301 );

		$found = $this->subject()->find();

		$this->assertSame( array( $late ), array_column( $found, 'id' ) );
		$this->assertNotContains( $on_time, array_column( $found, 'id' ) );
		$this->assertSame( 301, $found[0]['seconds_late'] );
	}

	public function test_item_shape_and_oldest_first(): void {
		$this->as_admin();
		$newer = $this->future_post( 400, array( 'post_title' => 'Newer' ) );
		$older = $this->future_post( 900, array( 'post_title' => 'Older' ) );

		$found = $this->subject()->find();

		$this->assertSame( array( $older, $newer ), array_column( $found, 'id' ) );
		$this->assertSame( array( 'id', 'title', 'post_type', 'scheduled_gmt', 'seconds_late', 'edit_link' ), array_keys( $found[0] ) );
		$this->assertSame( 'Older', $found[0]['title'] );
		$this->assertSame( 'post', $found[0]['post_type'] );
		$this->assertSame( gmdate( 'c', $this->now - 900 ), $found[0]['scheduled_gmt'] );
		$this->assertStringContainsString( 'post=' . $older, $found[0]['edit_link'] );
	}

	public function test_only_public_post_types_and_only_future_status(): void {
		$page    = $this->future_post( 600, array( 'post_type' => 'page' ) );
		$custom  = $this->future_post( 600, array( 'post_type' => 'perfcron_public' ) );
		$private = $this->future_post( 600, array( 'post_type' => 'perfcron_private' ) );
		$draft   = $this->future_post( 600, array( 'post_status' => 'draft' ) );

		$ids = array_column( $this->subject()->find(), 'id' );

		$this->assertEqualsCanonicalizing( array( $page, $custom ), $ids );
		$this->assertNotContains( $private, $ids );
		$this->assertNotContains( $draft, $ids );
	}

	public function test_find_returns_at_most_100_oldest_first(): void {
		for ( $i = 0; $i < 102; $i++ ) {
			$this->future_post( 1000 + $i );
		}

		$found = $this->subject()->find();

		$this->assertCount( 100, $found );
		$this->assertSame( 1101, $found[0]['seconds_late'] );
		$this->assertSame( 1002, $found[99]['seconds_late'] );
	}

	public function test_publish_publishes_fires_hooks_and_logs(): void {
		$id     = $this->future_post( 600 );
		$fired  = array();
		$record = static function ( $to, $from, $post ) use ( &$fired ) {
			$fired[] = array( $from, $to, $post->ID );
		};
		add_action( 'transition_post_status', $record, 10, 3 );

		$results = $this->subject()->publish( array( $id ) );

		remove_action( 'transition_post_status', $record, 10 );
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
		$this->assertContains( array( 'future', 'publish', $id ), $fired );

		$rows = $this->log->recent( 5 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'publish_future_post', $rows[0]['hook'] );
		$this->assertSame( 'core', $rows[0]['owner'] );
		$this->assertSame( 'ok', $rows[0]['status'] );
		$this->assertSame( 'missed_schedule', $rows[0]['context'] );
	}

	public function test_publish_skips_posts_that_changed_meanwhile(): void {
		$published = $this->future_post( 600 );
		wp_publish_post( $published );
		// Rescheduled so it is no longer late.
		$edited  = $this->future_post( 100 );
		$private = $this->future_post( 600, array( 'post_type' => 'perfcron_private' ) );

		$results = $this->subject()->publish( array( $published, $edited, $private, 999999 ) );

		$this->assertSame( array( 'skipped', 'skipped', 'skipped', 'skipped' ), array_column( $results, 'status' ) );
		$this->assertSame( array( 'not_future', 'not_missed', 'not_public_type', 'not_found' ), array_column( $results, 'reason' ) );
		$this->assertSame( 'future', get_post_status( $private ) );
		$this->assertSame( array(), $this->log->recent( 5 ) );
	}

	public function test_find_sees_only_the_current_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$here  = $this->future_post( 600 );
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		$this->future_post( 600 );
		restore_current_blog();

		$ids = array_column( $this->subject()->find(), 'id' );

		$this->assertSame( array( $here ), $ids );
	}

	/**
	 * Send a request to the missed routes.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Route below the namespace.
	 * @param array<string, mixed> $body   JSON body.
	 * @param bool                 $nonce  Whether to send a valid nonce.
	 * @return \WP_REST_Response
	 */
	private function request( string $method, string $path, array $body = array(), bool $nonce = true ) {
		$request = new WP_REST_Request( $method, '/performant-cron/v1' . $path );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		if ( $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	private function as_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function test_routes_list_and_publish_for_an_admin(): void {
		$this->as_admin();
		$id = $this->future_post( 3600 );

		$list = $this->request( 'GET', '/missed' );
		$this->assertSame( 200, $list->get_status() );
		$this->assertSame( array( $id ), array_column( $list->get_data(), 'id' ) );

		$publish = $this->request( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );
		$this->assertSame( 200, $publish->get_status() );
		$this->assertSame( 'published', $publish->get_data()[0]['status'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_routes_reject_an_editor_and_a_missing_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->request( 'GET', '/missed' )->get_status() );
		$this->assertSame( 403, $this->request( 'POST', '/missed/publish', array( 'ids' => array( 1 ) ) )->get_status() );

		$this->as_admin();
		$response = $this->request( 'GET', '/missed', array(), false );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'perfcron_bad_nonce', $response->get_data()['code'] );
	}

	/**
	 * Bad `ids` are a 400.
	 *
	 * @dataProvider bad_ids
	 * @param mixed $ids Invalid value for `ids`.
	 */
	public function test_publish_route_rejects_bad_ids( $ids ): void {
		$this->as_admin();
		$body = null === $ids ? array() : array( 'ids' => $ids );
		$this->assertSame( 400, $this->request( 'POST', '/missed/publish', $body )->get_status() );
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
			'zero'      => array( array( 0 ) ),
			'negative'  => array( array( -3 ) ),
			'string'    => array( array( 'abc' ) ),
			'float'     => array( array( 1.5 ) ),
			'101 items' => array( range( 1, 101 ) ),
		);
	}

	public function test_publish_route_accepts_100_ids(): void {
		$this->as_admin();
		$response = $this->request( 'POST', '/missed/publish', array( 'ids' => range( 900001, 900100 ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 100, $response->get_data() );
	}
}
