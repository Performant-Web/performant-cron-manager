<?php
/**
 * #336: GET /schedules, POST /schedules and POST /schedules/delete through real REST requests.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\CustomSchedules;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * The routes on their own REST base, as the plugin registers them.
 */
class SchedulesRouteTest extends WP_UnitTestCase {

	private const HOOK = 'perfcron_test_schedules_route';
	private const NS   = '/perfcron-test/v1';

	public function set_up() {
		global $wp_rest_server;
		parent::set_up();
		delete_option( CustomSchedules::OPTION );
		$wp_rest_server = new WP_REST_Server();
		$rest           = new Rest( 'perfcron-test/v1' );
		( new CustomSchedules() )->add_to( $rest );
		$rest->hook();
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		global $wp_rest_server;
		wp_clear_scheduled_hook( self::HOOK );
		delete_option( CustomSchedules::OPTION );
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Send a request.
	 *
	 * @param string                    $method Method.
	 * @param string                    $path   Path.
	 * @param array<string, mixed>|null $body   JSON body.
	 * @param bool                      $nonce  Whether to send a valid nonce.
	 * @return \WP_REST_Response
	 */
	private function send( string $method, string $path, ?array $body = null, bool $nonce = true ) {
		$request = new WP_REST_Request( $method, self::NS . $path );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		if ( null !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	/**
	 * Add the five-minute schedule.
	 *
	 * @return \WP_REST_Response
	 */
	private function add_five() {
		return $this->send(
			'POST',
			'/schedules',
			array(
				'name'     => 'every_five',
				'label'    => 'Every five minutes',
				'interval' => 300,
			)
		);
	}

	public function test_add_list_and_delete(): void {
		$added = $this->add_five();
		$this->assertSame( 201, $added->get_status() );
		$this->assertSame( 300, $added->get_data()['interval'] );

		$listed = $this->send( 'GET', '/schedules' );
		$this->assertSame( 200, $listed->get_status() );
		$names = array_column( $listed->get_data()['schedules'], 'source', 'name' );
		$this->assertSame( 'ours', $names['every_five'] );
		$this->assertSame( 'core', $names['hourly'] );

		$deleted = $this->send( 'POST', '/schedules/delete', array( 'name' => 'every_five' ) );
		$this->assertSame( 200, $deleted->get_status() );
		$this->assertSame( array( 'deleted' => 'every_five' ), $deleted->get_data() );
	}

	public function test_error_statuses(): void {
		$invalid = $this->send(
			'POST',
			'/schedules',
			array(
				'name'     => 'fast',
				'label'    => 'Fast',
				'interval' => 59,
			)
		);
		$this->assertSame( 400, $invalid->get_status() );
		$this->assertSame( 'perfcron_schedule_invalid', $invalid->get_data()['code'] );

		$exists = $this->send(
			'POST',
			'/schedules',
			array(
				'name'     => 'daily',
				'label'    => 'Daily',
				'interval' => 86400,
			)
		);
		$this->assertSame( 409, $exists->get_status() );
		$this->assertSame( 'perfcron_schedule_exists', $exists->get_data()['code'] );

		$missing = $this->send( 'POST', '/schedules/delete', array( 'name' => 'daily' ) );
		$this->assertSame( 404, $missing->get_status() );
		$this->assertSame( 'perfcron_schedule_not_found', $missing->get_data()['code'] );
	}

	public function test_delete_in_use_is_409_with_the_events(): void {
		$schedules = new CustomSchedules();
		$schedules->hook();
		$this->add_five();
		wp_schedule_event( time() + 300, 'every_five', self::HOOK );

		$response = $this->send( 'POST', '/schedules/delete', array( 'name' => 'every_five' ) );

		remove_filter( 'cron_schedules', array( $schedules, 'register' ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfcron_schedule_in_use', $response->get_data()['code'] );
		$this->assertSame( 1, $response->get_data()['data']['total'] );
		$this->assertSame( self::HOOK, $response->get_data()['data']['events'][0]['hook'] );
	}

	/**
	 * SPEC §8 F10: the 409 lists at most 20 events, and `total` counts them all.
	 */
	public function test_delete_in_use_lists_at_most_20_events_and_the_total(): void {
		$schedules = new CustomSchedules();
		$schedules->hook();
		$this->add_five();
		for ( $i = 0; $i < 21; $i++ ) {
			wp_schedule_event( time() + 300 + $i, 'every_five', self::HOOK . '_' . $i );
		}

		$response = $this->send( 'POST', '/schedules/delete', array( 'name' => 'every_five' ) );

		$still_registered = array_key_exists( 'every_five', wp_get_schedules() );
		for ( $i = 0; $i < 21; $i++ ) {
			wp_clear_scheduled_hook( self::HOOK . '_' . $i );
		}
		remove_filter( 'cron_schedules', array( $schedules, 'register' ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertCount( 20, $response->get_data()['data']['events'] );
		$this->assertSame( 21, $response->get_data()['data']['total'] );
		$this->assertTrue( $still_registered );
	}

	public function test_subscriber_is_403_and_logged_out_is_401(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->send( 'GET', '/schedules' )->get_status() );
		$this->assertSame( 403, $this->add_five()->get_status() );
		$this->assertSame( 403, $this->send( 'POST', '/schedules/delete', array( 'name' => 'x' ) )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->send( 'GET', '/schedules' )->get_status() );
	}

	public function test_without_a_nonce_is_403(): void {
		$response = $this->send( 'GET', '/schedules', null, false );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'perfcron_bad_nonce', $response->get_data()['code'] );
		$this->assertSame( array(), get_option( CustomSchedules::OPTION, array() ) );
	}
}
