<?php
/**
 * F10 bulk delete (#340): POST /events/delete-many deletes exactly the ticked events, each one as
 * one Delete does (SPEC §9 component 3).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\EventActions;
use Performant\CronManager\OwnerResolver;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Sends real requests through rest_do_request().
 */
class DeleteManyRouteTest extends WP_UnitTestCase {

	private const HOOK  = 'perfcron_test_bulk_hook';
	private const OTHER = 'perfcron_test_bulk_other';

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
		( new EventActions( $this->log, new OwnerResolver() ) )->add_to( $rest );
		$rest->hook();
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		wp_clear_scheduled_hook( self::HOOK, array( 'a' ) );
		wp_clear_scheduled_hook( self::HOOK, array( 'b' ) );
		wp_clear_scheduled_hook( self::HOOK, array( 'c' ) );
		wp_clear_scheduled_hook( self::OTHER );
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * Send POST /events/delete-many.
	 *
	 * @param array<string, mixed> $body  JSON body.
	 * @param bool                 $nonce Whether to send a valid nonce.
	 * @return \WP_REST_Response
	 */
	private function post( array $body, bool $nonce = true ) {
		$request = new WP_REST_Request( 'POST', '/perfcron-test/v1/events/delete-many' );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	/**
	 * The key GET /events gives an event.
	 *
	 * @param string       $hook Hook.
	 * @param array<mixed> $args Args.
	 */
	private function key( string $hook, array $args ): string {
		return wp_next_scheduled( $hook, $args ) . ':' . $hook . ':' . md5( serialize( $args ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	}

	/**
	 * Rows the log holds with this status.
	 *
	 * @param string $status Log status.
	 */
	private function logged( string $status ): int {
		return count( array_filter( $this->log->recent( 50 ), fn( $row ) => $status === $row['status'] ) );
	}

	public function test_deletes_exactly_the_ticked_events_and_logs_each(): void {
		$nested = array( array( 'x' => array( 1, array( 'deep' => true ) ) ) );
		wp_schedule_event( time() + 300, 'hourly', self::HOOK, array( 'a' ) );
		wp_schedule_event( time() + 300, 'hourly', self::HOOK, array( 'b' ) );
		wp_schedule_event( time() + 300, 'hourly', self::HOOK, array( 'c' ) );
		wp_schedule_single_event( time() + 300, self::OTHER, $nested );
		$keys = array( $this->key( self::HOOK, array( 'a' ) ), $this->key( self::HOOK, array( 'b' ) ), $this->key( self::OTHER, $nested ) );

		$response = $this->post( compact( 'keys' ) );

		$this->assertSame( 200, $response->get_status() );
		$expected = array(
			'deleted' => $keys,
			'failed'  => array(),
		);
		$this->assertSame( $expected, $response->get_data() );
		$this->assertFalse( wp_next_scheduled( self::HOOK, array( 'a' ) ) );
		$this->assertFalse( wp_next_scheduled( self::HOOK, array( 'b' ) ) );
		$this->assertFalse( wp_next_scheduled( self::OTHER, $nested ) );
		$this->assertNotFalse( wp_next_scheduled( self::HOOK, array( 'c' ) ) );
		$this->assertSame( 3, $this->logged( 'deleted' ) );
	}

	public function test_core_event_needs_confirmation_and_nothing_goes_without_it(): void {
		wp_schedule_event( time() + 300, 'daily', 'wp_scheduled_delete' );
		wp_schedule_single_event( time() + 300, self::OTHER );
		$keys = array( $this->key( self::OTHER, array() ), $this->key( 'wp_scheduled_delete', array() ) );

		$refused = $this->post( compact( 'keys' ) );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'perfcron_confirm_required', $refused->as_error()->get_error_code() );
		$this->assertSame( array( 'wp_scheduled_delete' ), $refused->as_error()->get_error_data()['core'] );
		$this->assertNotFalse( wp_next_scheduled( self::OTHER ) );
		$this->assertNotFalse( wp_next_scheduled( 'wp_scheduled_delete' ) );
		$this->assertSame( 0, $this->logged( 'deleted' ) );

		$this->assertSame( 200, $this->post( compact( 'keys' ) + array( 'confirmed' => true ) )->get_status() );
		$this->assertFalse( wp_next_scheduled( 'wp_scheduled_delete' ) );
		$this->assertFalse( wp_next_scheduled( self::OTHER ) );
	}

	public function test_a_stale_key_fails_and_the_rest_still_go(): void {
		wp_schedule_single_event( time() + 300, self::OTHER );
		$stale = '123:' . self::HOOK . ':abc';
		$keys  = array( $stale, $this->key( self::OTHER, array() ) );

		$data = $this->post( compact( 'keys' ) )->get_data();

		$this->assertSame( array( $keys[1] ), $data['deleted'] );
		$this->assertSame( $stale, $data['failed'][0]['key'] );
		$this->assertSame( 'perfcron_event_not_found', $data['failed'][0]['code'] );
		$this->assertNotSame( '', $data['failed'][0]['message'] );
		$this->assertFalse( wp_next_scheduled( self::OTHER ) );
		$this->assertSame( 1, $this->logged( 'deleted' ) );
	}

	public function test_empty_too_many_and_repeated_keys_are_400(): void {
		$many = array_map( fn( $i ) => $i . ':' . self::HOOK . ':abc', range( 1, 101 ) );
		$this->assertSame( 400, $this->post( array( 'keys' => array() ) )->get_status() );
		$this->assertSame( 400, $this->post( array( 'keys' => $many ) )->get_status() );
		$this->assertSame( 400, $this->post( array( 'keys' => array( 'a:b:c', 'a:b:c' ) ) )->get_status() );
		$this->assertSame( 400, $this->post( array() )->get_status() );
	}

	public function test_subscriber_and_missing_nonce_are_refused(): void {
		wp_schedule_single_event( time() + 300, self::OTHER );
		$keys = array( $this->key( self::OTHER, array() ) );

		$this->assertSame( 403, $this->post( compact( 'keys' ), false )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->post( compact( 'keys' ) )->get_status() );
		$this->assertNotFalse( wp_next_scheduled( self::OTHER ) );
	}

	public function test_pause_is_forgotten_only_with_the_last_event_of_the_hook_and_args(): void {
		wp_schedule_event( time() + 300, 'hourly', self::HOOK, array( 'a' ) );
		$later = time() + 9000;
		wp_schedule_single_event( $later, self::HOOK, array( 'a' ) );
		$first     = $this->key( self::HOOK, array( 'a' ) );
		$second    = $later . ':' . self::HOOK . ':' . md5( serialize( array( 'a' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$pause_key = \Performant\CronManager\CronReader::pause_key( self::HOOK, array( 'a' ) );
		update_option( EventActions::PAUSED_OPTION, array( $pause_key ), false );

		$this->post( array( 'keys' => array( $first ) ) );
		$this->assertSame( array( $pause_key ), get_option( EventActions::PAUSED_OPTION ) );

		$this->post( array( 'keys' => array( $second ) ) );
		$this->assertSame( array(), get_option( EventActions::PAUSED_OPTION ) );
	}
}
