<?php
/**
 * SPEC §9 component 3 and §12 P12: delete, edit and pause/resume through POST /events/*, each logged.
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
class EventActionsTest extends WP_UnitTestCase {

	private const HOOK = 'perfcron_test_actions_hook';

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
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * Send POST /events/<action>.
	 *
	 * @param string               $action delete, pause or edit.
	 * @param array<string, mixed> $body   JSON body.
	 * @param bool                 $nonce  Whether to send a valid nonce.
	 * @return \WP_REST_Response
	 */
	private function post( string $action, array $body, bool $nonce = true ) {
		$request = new WP_REST_Request( 'POST', '/perfcron-test/v1/events/' . $action );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	/**
	 * Body for POST /events/edit, next run in a minute.
	 *
	 * @param string $key      Event key.
	 * @param string $schedule Schedule.
	 * @return array<string, mixed>
	 */
	private function edit_body( string $key, string $schedule ): array {
		$timestamp = time() + 60;
		return compact( 'key', 'schedule', 'timestamp' );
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
	 * P12: every args shape a plugin can schedule with.
	 *
	 * @return array<string, array{0: array<mixed>}>
	 */
	public static function args_shapes(): array {
		$object      = new \stdClass();
		$object->id  = 7;
		$object->tag = array( 'x' );
		return array(
			'none'         => array( array() ),
			'scalar'       => array( array( 42 ) ),
			'nested array' => array( array( array( 'a' => array( 1, 2, array( 'deep' => true ) ) ), 'b' ) ),
			'object-like'  => array( array( $object ) ),
			'string keys'  => array( array( 'post_id' => 5 ) ),
		);
	}

	/**
	 * P12: each shape is deleted exactly, and nothing else is.
	 *
	 * @dataProvider args_shapes
	 *
	 * @param array<mixed> $args Args.
	 */
	public function test_delete_removes_exactly_that_event( array $args ): void {
		wp_schedule_event( time() + 300, 'hourly', self::HOOK, $args );
		wp_schedule_event( time() + 300, 'hourly', self::HOOK, array( 'sibling' ) );

		$response = $this->post( 'delete', array( 'key' => $this->key( self::HOOK, $args ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( wp_next_scheduled( self::HOOK, $args ) );
		$this->assertNotFalse( wp_next_scheduled( self::HOOK, array( 'sibling' ) ) );
		$row = $this->log->recent( 1 )[0];
		$this->assertSame( array( self::HOOK, 'deleted', 'admin', '0' ), array( $row['hook'], $row['status'], $row['context'], (string) $row['duration_ms'] ) );
		wp_clear_scheduled_hook( self::HOOK, array( 'sibling' ) );
	}

	public function test_unknown_key_is_404_and_logs_nothing(): void {
		$response = $this->post( 'delete', array( 'key' => '123:' . self::HOOK . ':abc' ) );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'perfcron_event_not_found', $response->as_error()->get_error_code() );
		$this->assertSame( array(), $this->log->recent( 5 ) );
	}

	public function test_without_nonce_is_refused_and_nothing_changes(): void {
		wp_schedule_single_event( time() + 300, self::HOOK );

		$response = $this->post( 'delete', array( 'key' => $this->key( self::HOOK, array() ) ), false );

		$this->assertSame( 403, $response->get_status() );
		$this->assertNotFalse( wp_next_scheduled( self::HOOK ) );
		wp_clear_scheduled_hook( self::HOOK );
	}

	public function test_core_event_needs_confirmation(): void {
		wp_schedule_event( time() + 300, 'daily', 'wp_scheduled_delete' );
		$key = $this->key( 'wp_scheduled_delete', array() );

		$refused = $this->post( 'delete', array( 'key' => $key ) );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'perfcron_confirm_required', $refused->as_error()->get_error_code() );
		$this->assertNotFalse( wp_next_scheduled( 'wp_scheduled_delete' ) );

		$this->assertSame( 200, $this->post( 'delete', array( 'confirmed' => true ) + compact( 'key' ) )->get_status() );
		$this->assertFalse( wp_next_scheduled( 'wp_scheduled_delete' ) );
	}

	public function test_pause_and_resume_keep_the_schedule_and_log_once_each(): void {
		wp_schedule_event( time() + 300, 'hourly', self::HOOK, array( 1 ) );
		$key  = $this->key( self::HOOK, array( 1 ) );
		$cron = _get_cron_array();

		$this->assertSame( 200, $this->post( 'pause', array( 'paused' => true ) + compact( 'key' ) )->get_status() );
		$this->assertSame( 200, $this->post( 'pause', array( 'paused' => true ) + compact( 'key' ) )->get_status() );
		$this->assertSame( array( self::HOOK . ':' . md5( serialize( array( 1 ) ) ) ), get_option( 'perfcron_paused_hooks' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$this->assertSame( 200, $this->post( 'pause', array( 'paused' => false ) + compact( 'key' ) )->get_status() );

		$this->assertSame( $cron, _get_cron_array() );
		$this->assertSame( array(), get_option( 'perfcron_paused_hooks' ) );
		$this->assertSame( array( 'resumed', 'paused' ), array_column( $this->log->recent( 5 ), 'status' ) );
		wp_clear_scheduled_hook( self::HOOK, array( 1 ) );
	}

	public function test_pausing_a_single_event_is_400(): void {
		wp_schedule_single_event( time() + 300, self::HOOK );

		$response = $this->post( 'pause', array( 'paused' => true ) + array( 'key' => $this->key( self::HOOK, array() ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_pause_single', $response->as_error()->get_error_code() );
		$this->assertSame( array(), (array) get_option( 'perfcron_paused_hooks', array() ) );
		wp_clear_scheduled_hook( self::HOOK );
	}

	public function test_edit_changes_recurrence_and_next_run_and_keeps_args(): void {
		$args = array( 'keep', array( 'me' ) );
		wp_schedule_event( time() + 300, 'hourly', self::HOOK, $args );
		$next = time() + 7200;

		$response = $this->post(
			'edit',
			array(
				'key'       => $this->key( self::HOOK, $args ),
				'schedule'  => 'daily',
				'timestamp' => $next,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $next, wp_next_scheduled( self::HOOK, $args ) );
		$this->assertSame( 'daily', wp_get_schedule( self::HOOK, $args ) );
		$this->assertSame( $this->key( self::HOOK, $args ), $response->get_data()['key'] );
		$row = $this->log->recent( 1 )[0];
		$this->assertSame( 'edited', $row['status'] );
		$this->assertStringContainsString( '→', (string) $row['error'] );
		wp_clear_scheduled_hook( self::HOOK, $args );
	}

	public function test_edit_to_non_repeating_and_unknown_schedule(): void {
		wp_schedule_event( time() + 300, 'hourly', self::HOOK );
		$key = $this->key( self::HOOK, array() );

		$bad = $this->post( 'edit', $this->edit_body( $key, 'fortnightly-ish' ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'hourly', wp_get_schedule( self::HOOK ) );

		$this->assertSame( 200, $this->post( 'edit', $this->edit_body( $key, '' ) )->get_status() );
		$this->assertFalse( wp_get_schedule( self::HOOK ) );
		$this->assertNotFalse( wp_next_scheduled( self::HOOK ) );
		wp_clear_scheduled_hook( self::HOOK );
	}

	public function test_deleting_a_paused_event_forgets_its_pause(): void {
		wp_schedule_event( time() + 300, 'hourly', self::HOOK );
		$key = $this->key( self::HOOK, array() );
		$this->post( 'pause', array( 'paused' => true ) + compact( 'key' ) );

		$this->post( 'delete', array( 'key' => $key ) );

		$this->assertSame( array(), get_option( 'perfcron_paused_hooks' ) );
	}
}
