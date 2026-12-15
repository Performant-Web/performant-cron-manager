<?php
/**
 * #169: POST /events/pause by GET /events' key. Pause never moves the schedule, each change is
 * logged once, and GET /events reads the new status per event (hook + args).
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
 * Real requests through rest_do_request(), with both controllers on one REST base as the plugin has them.
 */
class PauseRouteTest extends WP_UnitTestCase {

	private const HOOK = 'perfcron_test_pause_route';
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
		// A closure, not __return_null: that would make core the owner, and core events need confirming.
		add_action( self::HOOK, static function (): void {} );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		wp_schedule_event( time() + 600, 'hourly', self::HOOK, array( 'a' ) );
		wp_schedule_event( time() + 900, 'daily', self::HOOK, array( 'b' ) );
	}

	public function tear_down() {
		global $wp_rest_server;
		wp_clear_scheduled_hook( self::HOOK, array( 'a' ) );
		wp_clear_scheduled_hook( self::HOOK, array( 'b' ) );
		delete_option( EventActions::PAUSED_OPTION );
		$wp_rest_server = null;
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * Send POST /events/pause.
	 *
	 * @param array<string, mixed> $body  JSON body.
	 * @param bool                 $nonce Whether to send a valid nonce.
	 * @return \WP_REST_Response
	 */
	private function pause( array $body, bool $nonce = true ) {
		$request = new WP_REST_Request( 'POST', self::NS . '/events/pause' );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	/**
	 * Our events as GET /events lists them, by first arg.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function listed(): array {
		$request = new WP_REST_Request( 'GET', self::NS . '/events' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_param( 'search', self::HOOK );
		$events = array();
		foreach ( rest_do_request( $request )->get_data()['events'] as $event ) {
			$events[ $event['args'][0] ] = $event;
		}
		return $events;
	}

	/**
	 * Our events' slots in the cron array, serialized: timestamps, schedules and args, byte for byte.
	 */
	private function cron_bytes(): string {
		$ours = array();
		foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
			if ( isset( $hooks[ self::HOOK ] ) ) {
				$ours[ $timestamp ] = $hooks[ self::HOOK ];
			}
		}
		return serialize( $ours ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	}

	public function test_pause_and_resume_by_key_keep_the_cron_array_and_are_logged(): void {
		$key    = $this->listed()['a']['key'];
		$before = $this->cron_bytes();

		$paused = $this->pause( array( 'paused' => true ) + compact( 'key' ) );

		$this->assertSame( 200, $paused->get_status() );
		$this->assertSame( 'paused', $paused->get_data()['status'] );
		$this->assertSame( 'paused', $this->listed()['a']['status'] );
		$this->assertSame( $before, $this->cron_bytes() );

		$resumed = $this->pause( array( 'paused' => false ) + compact( 'key' ) );

		$this->assertSame( 200, $resumed->get_status() );
		$this->assertSame( 'scheduled', $this->listed()['a']['status'] );
		$this->assertSame( $before, $this->cron_bytes() );
		$rows = $this->log->recent( 5 );
		$this->assertSame( array( 'resumed', 'paused' ), array_column( $rows, 'status' ) );
		$this->assertSame( array( self::HOOK, self::HOOK ), array_column( $rows, 'hook' ) );
		$this->assertSame( array( 'admin', 'admin' ), array_column( $rows, 'context' ) );
	}

	public function test_repeating_a_pause_or_resume_changes_nothing_and_logs_nothing(): void {
		$key = $this->listed()['a']['key'];

		$this->assertSame( 200, $this->pause( array( 'paused' => false ) + compact( 'key' ) )->get_status() );
		$this->assertSame( array(), $this->log->recent( 5 ) );
		$this->pause( array( 'paused' => true ) + compact( 'key' ) );
		$this->assertSame( 200, $this->pause( array( 'paused' => true ) + compact( 'key' ) )->get_status() );

		$this->assertCount( 1, $this->log->recent( 5 ) );
		$this->assertSame( 'paused', $this->listed()['a']['status'] );
	}

	public function test_pausing_one_event_leaves_its_sibling_with_other_args_running(): void {
		$this->pause(
			array(
				'paused' => true,
				'key'    => $this->listed()['a']['key'],
			)
		);

		$events = $this->listed();
		$this->assertSame( 'paused', $events['a']['status'] );
		$this->assertSame( 'scheduled', $events['b']['status'] );
	}

	public function test_unknown_key_is_404(): void {
		$response = $this->pause(
			array(
				'paused' => true,
				'key'    => '123:' . self::HOOK . ':abc',
			)
		);

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'perfcron_event_not_found', $response->as_error()->get_error_code() );
		$this->assertSame( array(), $this->log->recent( 5 ) );
	}

	public function test_without_paused_is_400(): void {
		$response = $this->pause( array( 'key' => $this->listed()['a']['key'] ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( array(), (array) get_option( EventActions::PAUSED_OPTION, array() ) );
	}

	public function test_without_login_capability_or_nonce_is_refused(): void {
		$body = array(
			'paused' => true,
			'key'    => $this->listed()['a']['key'],
		);

		$this->assertSame( 403, $this->pause( $body, false )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->pause( $body )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->pause( $body )->get_status() );

		$this->assertSame( array(), (array) get_option( EventActions::PAUSED_OPTION, array() ) );
		$this->assertSame( array(), $this->log->recent( 5 ) );
	}
	/**
	 * #226: pausing a core event a plugin also hooks still needs confirming, as for any core event.
	 */
	public function test_pausing_a_core_hook_a_plugin_also_hooks_needs_confirming(): void {
		$plugin = static function (): void {};
		add_action( 'wp_scheduled_delete', $plugin );
		wp_schedule_event( time() + 60, 'daily', 'wp_scheduled_delete' );
		$request = new WP_REST_Request( 'GET', self::NS . '/events' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_param( 'search', 'wp_scheduled_delete' );
		$key = rest_do_request( $request )->get_data()['events'][0]['key'];

		$response = $this->pause( array( 'paused' => true ) + compact( 'key' ) );
		$paused   = (array) get_option( EventActions::PAUSED_OPTION, array() );
		remove_action( 'wp_scheduled_delete', $plugin );
		wp_clear_scheduled_hook( 'wp_scheduled_delete' );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfcron_confirm_required', $response->get_data()['code'] );
		$this->assertSame( array(), $paused );
	}
}
