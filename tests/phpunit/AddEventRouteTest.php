<?php
/**
 * SPEC §8 F10 "Add event": POST /events/add writes through EventActions and logs one row.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals.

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
class AddEventRouteTest extends WP_UnitTestCase {

	private const HOOK = 'perfcron_test_add_hook';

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
		add_action( self::HOOK, '__return_null' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		remove_action( self::HOOK, '__return_null' );
		_set_cron_array( array() );
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * Send POST /events/add.
	 *
	 * @param array<string, mixed> $body  JSON body.
	 * @param bool                 $nonce Whether to send a valid nonce.
	 * @return \WP_REST_Response
	 */
	private function add( array $body, bool $nonce = true ) {
		$request = new WP_REST_Request( 'POST', '/perfcron-test/v1/events/add' );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	public function test_add_once_is_scheduled_with_its_args_and_logged(): void {
		$response = $this->add(
			array(
				'hook' => self::HOOK,
				'args' => '["a", 2]',
			)
		);
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'added', $response->get_data()['status'] );
		$timestamp = wp_next_scheduled( self::HOOK, array( 'a', 2 ) );
		$this->assertIsInt( $timestamp );
		$this->assertFalse( wp_get_schedule( self::HOOK, array( 'a', 2 ) ) );
		$this->assertSame( $timestamp . ':' . self::HOOK . ':' . md5( serialize( array( 'a', 2 ) ) ), $response->get_data()['key'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- WordPress's event signature.

		$rows = $this->log->recent( 5 );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( self::HOOK, 'added', 'admin', '0' ), array( $rows[0]['hook'], $rows[0]['status'], $rows[0]['context'], (string) $rows[0]['duration_ms'] ) );
		$this->assertStringStartsWith( 'once at ', (string) $rows[0]['error'] );
	}

	public function test_add_recurring(): void {
		$response = $this->add(
			array(
				'hook'      => self::HOOK,
				'first_run' => wp_date( 'Y-m-d H:i', time() + DAY_IN_SECONDS ),
				'schedule'  => 'daily',
			)
		);
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'daily', wp_get_schedule( self::HOOK ) );
		$this->assertStringStartsWith( 'daily from ', (string) $this->log->recent( 1 )[0]['error'] );
	}

	public function test_nothing_else_in_the_cron_array_changes(): void {
		wp_schedule_event( time() + 60, 'hourly', 'perfcron_test_other', array( 1 ) );
		wp_schedule_single_event( time() + 120, self::HOOK, array( 'existing' ) );
		$before = _get_cron_array();

		$key = $this->add(
			array(
				'hook'     => self::HOOK,
				'schedule' => 'hourly',
			)
		)->get_data()['key'];

		$after                   = _get_cron_array();
		list( $ts, $hook, $sig ) = explode( ':', $key );
		$this->assertArrayHasKey( $sig, $after[ (int) $ts ][ $hook ] );
		unset( $after[ (int) $ts ][ $hook ][ $sig ] );
		$after = array_filter( array_map( 'array_filter', $after ) );
		$this->assertEquals( $before, $after );
	}

	public function test_orphaned_hook_needs_confirmation(): void {
		$body     = array( 'hook' => 'perfcron_test_nobody_handles_this' );
		$response = $this->add( $body );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfcron_confirm_required', $response->get_data()['code'] );
		$this->assertFalse( wp_next_scheduled( 'perfcron_test_nobody_handles_this' ) );
		$this->assertSame( array(), $this->log->recent( 5 ) );

		$this->assertSame( 201, $this->add( $body + array( 'confirmed' => true ) )->get_status() );
		$this->assertIsInt( wp_next_scheduled( 'perfcron_test_nobody_handles_this' ) );
	}

	public function test_duplicate_within_ten_minutes_is_refused_and_not_logged(): void {
		$this->assertSame( 201, $this->add( array( 'hook' => self::HOOK ) )->get_status() );
		$response = $this->add( array( 'hook' => self::HOOK ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_schedule_refused', $response->get_data()['code'] );
		$this->assertCount( 1, $this->log->recent( 5 ) );
	}

	public function test_invalid_input_is_400_with_the_field_and_writes_nothing(): void {
		$response = $this->add(
			array(
				'hook' => 'crontrol_cron_job',
				'args' => '["<?php echo 1;"]',
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfcron_invalid_hook', $response->get_data()['code'] );
		$this->assertSame( 'hook', $response->get_data()['data']['field'] );
		$this->assertFalse( wp_next_scheduled( 'crontrol_cron_job', array( '<?php echo 1;' ) ) );
		$this->assertSame( array(), $this->log->recent( 5 ) );
	}

	public function test_subscriber_and_missing_nonce_are_refused(): void {
		$this->assertSame( 403, $this->add( array( 'hook' => self::HOOK ), false )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->add( array( 'hook' => self::HOOK ) )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->add( array( 'hook' => self::HOOK ) )->get_status() );
		$this->assertFalse( wp_next_scheduled( self::HOOK ) );
	}
}
