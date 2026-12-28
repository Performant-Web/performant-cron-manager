<?php
/**
 * #457: a repeating event's run is skipped while paused, and WordPress moves it to its next
 * timestamp. The key the row still holds has the old timestamp, so the actions find the event by
 * hook and signature instead, and only when that is unambiguous. Every response carries the current key.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals.

namespace Performant\CronManager\Tests;

use Performant\CronManager\ActionSchedulerAdapter;
use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\EventActions;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\RestController;
use Performant\CronManager\StoppedAlert;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Real requests through rest_do_request(), as the admin screen sends them.
 */
class MovedEventKeyTest extends WP_UnitTestCase {

	private const HOOK = 'perfcron_test_moved_key';
	private const NS   = '/perfcron-test/v1';

	/**
	 * Run log.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	public function set_up() {
		global $wpdb, $wp_rest_server;
		parent::set_up();
		$this->log = new RunLog( $wpdb );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();

		$wp_rest_server = new WP_REST_Server();
		$rest           = new Rest( 'perfcron-test/v1' );
		$owners         = new OwnerResolver();
		( new RestController( new CronReader(), $owners, $this->log, new ActionSchedulerAdapter(), new StoppedAlert( $this->log ) ) )->add_to( $rest );
		( new EventActions( $this->log, $owners ) )->add_to( $rest );
		$rest->hook();
		do_action( 'rest_api_init' );
		// A closure, so the hook has a plugin owner and is not orphaned or core.
		add_action( self::HOOK, static function (): void {} );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		wp_schedule_event( time() + 600, 'hourly', self::HOOK, array( 'a' ) );
	}

	public function tear_down() {
		global $wp_rest_server;
		wp_clear_scheduled_hook( self::HOOK, array( 'a' ) );
		wp_clear_scheduled_hook( self::HOOK, array( 'c' ) );
		delete_option( EventActions::PAUSED_OPTION );
		$wp_rest_server = null;
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * Send a POST to one of the event routes.
	 *
	 * @param string               $route Route, e.g. /events/pause.
	 * @param array<string, mixed> $body  JSON body.
	 * @return \WP_REST_Response
	 */
	private function post( string $route, array $body ) {
		$request = new WP_REST_Request( 'POST', self::NS . $route );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	/**
	 * Send POST /events/pause.
	 *
	 * @param bool   $paused Pause or resume.
	 * @param string $key    Event key.
	 * @return \WP_REST_Response
	 */
	private function pause( bool $paused, string $key ) {
		return $this->post(
			'/events/pause',
			array(
				'paused' => $paused,
				'key'    => $key,
			)
		);
	}

	/**
	 * The key GET /events gives the event with these args now.
	 *
	 * @param array<mixed> $args Args.
	 */
	private function current_key( array $args ): string {
		return $this->listed_by_args( $args )['key'];
	}

	/**
	 * The key an event had before WordPress moved it: the same hook and args at another time.
	 *
	 * @param int          $timestamp Old run time.
	 * @param array<mixed> $args      Args.
	 */
	private function stale_key( int $timestamp, array $args ): string {
		return $timestamp . ':' . self::HOOK . ':' . md5( serialize( $args ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- WordPress's own event signature.
	}

	/**
	 * Move the event as WordPress does after a skipped run: the same hook and args, a later time.
	 *
	 * @param array<mixed> $args      Args.
	 * @param int          $timestamp Next run.
	 */
	private function move( array $args, int $timestamp ): void {
		wp_clear_scheduled_hook( self::HOOK, $args );
		wp_schedule_event( $timestamp, 'hourly', self::HOOK, $args );
	}

	public function test_resume_with_the_old_key_after_the_run_moved_the_event(): void {
		$old = $this->current_key( array( 'a' ) );
		$this->pause( true, $old );
		$this->move( array( 'a' ), time() + 7200 );
		$new = $this->current_key( array( 'a' ) );
		$this->assertNotSame( $old, $new );

		$response = $this->pause( false, $old );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'resumed', $response->get_data()['status'] );
		$this->assertSame( $new, $response->get_data()['key'] );
		$this->assertSame( 'scheduled', $this->listed_by_args( array( 'a' ) )['status'] );
	}

	public function test_run_now_edit_and_delete_with_the_old_key_after_a_move(): void {
		$old = $this->current_key( array( 'a' ) );
		$this->move( array( 'a' ), time() + 7200 );
		$new = $this->current_key( array( 'a' ) );

		$edit = $this->post(
			'/events/edit',
			array(
				'key'       => $old,
				'schedule'  => 'daily',
				'timestamp' => time() + 9000,
			)
		);
		$this->assertSame( 200, $edit->get_status() );
		$this->assertNotSame( $new, $edit->get_data()['key'] );

		$delete = $this->post( '/events/delete', array( 'key' => $edit->get_data()['key'] ) );
		$this->assertSame( 200, $delete->get_status() );
		$this->assertFalse( wp_next_scheduled( self::HOOK, array( 'a' ) ) );
	}

	public function test_an_old_key_is_404_when_two_events_share_the_hook_and_args(): void {
		wp_schedule_event( time() + 30000, 'daily', self::HOOK, array( 'c' ) );
		wp_schedule_event( time() + 600, 'hourly', self::HOOK, array( 'c' ) );
		$stale = $this->stale_key( time() + 5000, array( 'c' ) );

		$response = $this->pause( true, $stale );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'perfcron_event_not_found', $response->as_error()->get_error_code() );
	}

	/**
	 * The row GET /events gives the event with these args.
	 *
	 * @param array<mixed> $args Args.
	 * @return array<string, mixed>
	 */
	private function listed_by_args( array $args ): array {
		$request = new WP_REST_Request( 'GET', self::NS . '/events' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_param( 'search', self::HOOK );
		foreach ( rest_do_request( $request )->get_data()['events'] as $event ) {
			if ( $event['args'] === $args ) {
				return $event;
			}
		}
		$this->fail( 'Event not listed.' );
	}
}
