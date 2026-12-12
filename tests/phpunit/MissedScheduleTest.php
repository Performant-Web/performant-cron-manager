<?php
/**
 * F7 missed schedule: find and publish missed `future` posts, and the two routes (SPEC §8 F7, §12 P6).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fixtures write post dates that wp_insert_post() would correct.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\MissedSchedule;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Covers MissedSchedule with a fixed clock, so the 300-second boundary can't flake.
 */
class MissedScheduleTest extends WP_UnitTestCase {

	// In the past, so wp_insert_post() never turns a fixture into a `future` post by itself.
	private const NOW = 1_700_000_000;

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
		parent::set_up();
		$this->log = new RunLog( $wpdb );
		// A real table, not the test suite's temporary one (see TickRecorderTest).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->missed = new MissedSchedule( $this->log, static fn(): int => self::NOW );

		register_post_type( 'perfcron_private', array( 'public' => false ) );
		register_post_type( 'perfcron_public', array( 'public' => true ) );

		$wp_rest_server = new WP_REST_Server();
		$rest           = new Rest( 'perfcron-test/v1' );
		$this->missed->add_to( $rest );
		$rest->hook();
		do_action( 'rest_api_init' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		unregister_post_type( 'perfcron_private' );
		unregister_post_type( 'perfcron_public' );
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * A `future` post whose GMT date is $late seconds before NOW. Written straight to the table:
	 * wp_insert_post() publishes a `future` post whose date has passed.
	 *
	 * @param int    $late      Seconds late.
	 * @param string $post_type Post type.
	 */
	private function future_post( int $late, string $post_type = 'post' ): int {
		global $wpdb;
		$id   = self::factory()->post->create(
			array(
				'post_type'   => $post_type,
				'post_status' => 'draft',
				'post_title'  => "Late by {$late}",
			)
		);
		$date = gmdate( 'Y-m-d H:i:s', self::NOW - $late );
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_status'   => 'future',
				'post_date'     => $date,
				'post_date_gmt' => $date,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}

	/**
	 * Ids found by find().
	 *
	 * @return int[]
	 */
	private function found_ids(): array {
		return array_column( $this->missed->find(), 'id' );
	}

	public function test_300_seconds_late_is_not_missed_but_301_is(): void {
		$on_time = $this->future_post( 300 );
		$late    = $this->future_post( 301 );

		$found = $this->found_ids();

		$this->assertNotContains( $on_time, $found );
		$this->assertContains( $late, $found );
	}

	public function test_an_item_has_the_fields_the_screen_needs(): void {
		$id = $this->future_post( 3600, 'page' );

		$item = $this->missed->find()[0];

		$this->assertSame( $id, $item['id'] );
		$this->assertSame( 'Late by 3600', $item['title'] );
		$this->assertSame( 'page', $item['post_type'] );
		$this->assertSame( gmdate( 'c', self::NOW - 3600 ), $item['scheduled_gmt'] );
		$this->assertSame( 3600, $item['seconds_late'] );
		$this->assertStringContainsString( "post={$id}", $item['edit_link'] );
	}

	public function test_only_public_post_types_are_found_oldest_first(): void {
		$custom  = $this->future_post( 600, 'perfcron_public' );
		$hidden  = $this->future_post( 9000, 'perfcron_private' );
		$post    = $this->future_post( 1200 );
		$page    = $this->future_post( 900, 'page' );
		$publish = self::factory()->post->create( array( 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', self::NOW - 5000 ) ) );

		$found = $this->found_ids();

		$this->assertSame( array( $post, $page, $custom ), $found );
		$this->assertNotContains( $hidden, $found );
		$this->assertNotContains( $publish, $found );
	}

	public function test_find_returns_at_most_100(): void {
		for ( $i = 1; $i <= 101; $i++ ) {
			$this->future_post( 400 + $i );
		}

		$found = $this->missed->find();

		$this->assertCount( 100, $found );
		$this->assertSame( 501, $found[0]['seconds_late'] );
	}

	public function test_publish_fires_the_normal_hooks_and_logs_the_post(): void {
		$id          = $this->future_post( 600 );
		$transitions = array();
		add_action(
			'transition_post_status',
			function ( $new_status, $old_status, $post ) use ( &$transitions ) {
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
		$row = $this->log->recent( 1 )[0];
		$this->assertSame( 'publish_future_post', $row['hook'] );
		$this->assertSame( 'core', $row['owner'] );
		$this->assertSame( 'ok', $row['status'] );
		$this->assertSame( 'missed_schedule', $row['context'] );
	}

	public function test_publish_skips_what_is_no_longer_missed(): void {
		$published   = $this->future_post( 600 );
		$rescheduled = $this->future_post( 600 );
		$hidden      = $this->future_post( 600, 'perfcron_private' );
		wp_publish_post( $published );
		$this->future_post_date( $rescheduled, self::NOW + 3600 );

		$results = $this->missed->publish( array( $published, $rescheduled, $hidden, 999999 ) );

		$this->assertSame( array( 'skipped' ), array_unique( array_column( $results, 'status' ) ) );
		$this->assertSame( array( 'not_future', 'not_due', 'not_public', 'not_found' ), array_column( $results, 'reason' ) );
		$this->assertSame( 'future', get_post_status( $rescheduled ) );
		$this->assertSame( 'future', get_post_status( $hidden ) );
		$this->assertSame( array(), $this->log->recent( 5 ) );
	}

	/**
	 * Move a post's date, as an edit in the meantime would.
	 *
	 * @param int $id        Post id.
	 * @param int $timestamp New GMT time.
	 */
	private function future_post_date( int $id, int $timestamp ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $timestamp ) ), array( 'ID' => $id ) );
		clean_post_cache( $id );
	}

	public function test_publish_handles_each_id_once(): void {
		$id = $this->future_post( 600 );

		$results = $this->missed->publish( array( $id, $id ) );

		$this->assertCount( 1, $results );
		$this->assertCount( 1, $this->log->recent( 5 ) );
	}

	public function test_find_sees_only_the_current_sites_posts(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		// The site first: creating its tables commits, which would keep any post made before it.
		$blog = self::factory()->blog->create();
		$here = $this->future_post( 600 );
		switch_to_blog( $blog );
		$there = $this->future_post( 600 );
		restore_current_blog();

		$found = $this->found_ids();

		$this->assertContains( $here, $found );
		$this->assertNotContains( $there, $found );
		$this->assertCount( 1, $found );
	}

	/**
	 * Send a request to one of the routes.
	 *
	 * @param string                    $method HTTP method.
	 * @param string                    $path   Path under the namespace.
	 * @param array<string, mixed>|null $body   JSON body.
	 * @return \WP_REST_Response
	 */
	private function request( string $method, string $path, ?array $body = null ) {
		$request = new WP_REST_Request( $method, '/perfcron-test/v1' . $path );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		if ( null !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	public function test_get_missed_returns_find(): void {
		$id = $this->future_post( 600 );

		$response = $this->request( 'GET', '/missed' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $id ), array_column( $response->get_data(), 'id' ) );
	}

	public function test_post_publish_returns_the_results(): void {
		$id = $this->future_post( 600 );

		$response = $this->request( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'published', $response->get_data()[0]['status'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_routes_refuse_a_user_without_manage_options(): void {
		$id = $this->future_post( 600 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$list    = $this->request( 'GET', '/missed' );
		$publish = $this->request( 'POST', '/missed/publish', array( 'ids' => array( $id ) ) );

		$this->assertSame( 403, $list->get_status() );
		$this->assertSame( 403, $publish->get_status() );
		$this->assertSame( 'perfcron_forbidden', $publish->as_error()->get_error_code() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}

	/**
	 * Bad `ids` values.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function bad_ids(): array {
		return array(
			'missing'      => array( null ),
			'empty'        => array( array() ),
			'not an array' => array( 'abc' ),
			'zero'         => array( array( 0 ) ),
			'negative'     => array( array( -3 ) ),
			'not integers' => array( array( 'x' ) ),
			'101 items'    => array( range( 1, 101 ) ),
		);
	}

	/**
	 * Bad `ids` are refused with the one error shape, and nothing is published.
	 *
	 * @dataProvider bad_ids
	 *
	 * @param mixed $ids The `ids` value.
	 */
	public function test_publish_route_refuses_bad_ids( $ids ): void {
		$id   = $this->future_post( 600 );
		$body = null === $ids ? array() : array( 'ids' => $ids );

		$response = $this->request( 'POST', '/missed/publish', $body );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_param', $response->as_error()->get_error_code() );
		$this->assertSame( 'future', get_post_status( $id ) );
	}
}
