<?php
/**
 * SPEC §8 F4, §9 #7 (Diagnosis): each check returns a status, a plain cause and the fix.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Diagnosis\AlternateWpCronCheck;
use Performant\CronManager\Diagnosis\Check;
use Performant\CronManager\Diagnosis\Diagnosis;
use Performant\CronManager\Diagnosis\DisableWpCronCheck;
use Performant\CronManager\Diagnosis\LastTickCheck;
use Performant\CronManager\Diagnosis\Result;
use Performant\CronManager\Diagnosis\ServerCron;
use Performant\CronManager\Diagnosis\SpawnCheck;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers the Diagnosis runner and its first checks.
 */
class DiagnosisTest extends WP_UnitTestCase {

	private const NOW         = 1_800_000_000;
	private const STALE_AFTER = 2 * HOUR_IN_SECONDS;

	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'perfcron_diagnosis_checks' );
		parent::tear_down();
	}

	/**
	 * Answer the next HTTP request with $response and keep what was asked.
	 *
	 * @param array<string, mixed>|WP_Error $response Fake response.
	 * @param array<string, mixed>          $seen     Filled with the URL and args.
	 */
	private function fake_http( array|WP_Error $response, array &$seen = array() ): void {
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( $response, &$seen ) {
				$seen = array(
					'url'  => $url,
					'args' => $args,
				);
				return $response;
			},
			10,
			3
		);
	}

	/**
	 * A fake HTTP response.
	 *
	 * @param int                   $code    Status code.
	 * @param array<string, string> $headers Headers.
	 * @return array<string, mixed>
	 */
	private function response( int $code, array $headers = array() ): array {
		return array(
			'headers'  => $headers,
			'body'     => '',
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	public function test_disable_wp_cron_with_no_tick_for_two_hours_fails_with_the_server_cron_fix(): void {
		$result = ( new DisableWpCronCheck( true, self::NOW - 3 * HOUR_IN_SECONDS, self::NOW, self::STALE_AFTER ) )->run()->to_array();

		$this->assertSame( 'disable_wp_cron', $result['id'] );
		$this->assertSame( 'fail', $result['status'] );
		$this->assertStringContainsString( 'DISABLE_WP_CRON', $result['cause'] );
		$this->assertStringContainsString( 'wp-cron.php', $result['fix'] );
		$this->assert_server_cron_command( $result );
	}

	public function test_disable_wp_cron_with_a_recent_tick_passes(): void {
		$result = ( new DisableWpCronCheck( true, self::NOW - 300, self::NOW, self::STALE_AFTER ) )->run();
		$this->assertSame( 'pass', $result->status );
	}

	public function test_disable_wp_cron_never_ticked_fails(): void {
		$result = ( new DisableWpCronCheck( true, 0, self::NOW, self::STALE_AFTER ) )->run();
		$this->assertSame( 'fail', $result->status );
	}

	public function test_wp_cron_enabled_passes(): void {
		$result = ( new DisableWpCronCheck( false, 0, self::NOW, self::STALE_AFTER ) )->run();
		$this->assertSame( 'pass', $result->status );
	}

	public function test_alternate_wp_cron_warns_and_points_at_the_loopback(): void {
		$on  = ( new AlternateWpCronCheck( true ) )->run()->to_array();
		$off = ( new AlternateWpCronCheck( false ) )->run();

		$this->assertSame( 'warn', $on['status'] );
		$this->assertStringContainsString( 'ALTERNATE_WP_CRON', $on['cause'] );
		$this->assertNotSame( '', $on['fix'] );
		$this->assert_server_cron_command( $on );
		$this->assertSame( 'pass', $off->status );
		$this->assertNull( $off->to_array()['command'] );
	}

	public function test_last_tick_recent_passes_and_says_when(): void {
		$result = ( new LastTickCheck( self::NOW - 180, self::NOW, self::STALE_AFTER ) )->run();
		$this->assertSame( 'pass', $result->status );
		// SPEC F1: "Cron ran 3 minutes ago" (older WordPress versions say "3 mins").
		$this->assertMatchesRegularExpression( '/^Cron ran 3 min(ute)?s ago$/', $result->label );
	}

	public function test_last_tick_stale_fails(): void {
		$result = ( new LastTickCheck( self::NOW - 3 * HOUR_IN_SECONDS, self::NOW, self::STALE_AFTER ) )->run();
		$this->assertSame( 'fail', $result->status );
		$this->assertStringContainsString( '3 hours', $result->cause );
		$this->assertNotSame( '', $result->fix );
	}

	public function test_last_tick_never_recorded_warns(): void {
		$result = ( new LastTickCheck( 0, self::NOW, self::STALE_AFTER ) )->run();
		$this->assertSame( 'warn', $result->status );
	}

	public function test_spawn_posts_to_wp_cron_without_running_events(): void {
		$seen = array();
		$this->fake_http( $this->response( 200 ), $seen );

		$result = ( new SpawnCheck() )->run()->to_array();

		$this->assertSame( 'pass', $result['status'] );
		$this->assertSame( 'POST', $seen['args']['method'] );
		$this->assertStringStartsWith( site_url( 'wp-cron.php' ), $seen['url'] );
		// A doing_wp_cron value that isn't the lock makes wp-cron.php return before it runs anything.
		$this->assertStringContainsString( 'doing_wp_cron=perfcron-diagnosis', $seen['url'] );
		$this->assertLessThanOrEqual( 8, $seen['args']['timeout'] );
		$this->assertSame( 200, $result['details']['status'] );
		$this->assertArrayHasKey( 'time_ms', $result['details'] );
	}

	public function test_spawn_blocked_loopback_fails_with_the_cause_and_fix(): void {
		$this->fake_http( new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' ) );

		$result = ( new SpawnCheck() )->run()->to_array();

		$this->assertSame( 'fail', $result['status'] );
		$this->assertSame( 'loopback_blocked', $result['details']['reason'] );
		$this->assertStringContainsString( 'cURL error 7', $result['details']['error'] );
		$this->assert_server_cron_command( $result );
		$this->assertSame( 'https://performantweb.com/guides/wp-cron-not-running', $result['learn_more'] );
	}

	public function test_spawn_names_http_basic_auth(): void {
		$this->fake_http( $this->response( 401, array( 'www-authenticate' => 'Basic realm="Staging"' ) ) );

		$result = ( new SpawnCheck() )->run();

		$this->assertSame( 'fail', $result->status );
		$this->assertSame( 'http_auth', $result->details['reason'] );
		$this->assertStringContainsString( 'HTTP authentication', $result->cause );
		$this->assert_server_cron_command( $result->to_array() );
	}

	public function test_spawn_names_cloudflare_when_it_blocks(): void {
		$this->fake_http(
			$this->response(
				403,
				array(
					'server' => 'cloudflare',
					'cf-ray' => 'abc',
				)
			)
		);

		$result = ( new SpawnCheck() )->run();

		$this->assertSame( 'fail', $result->status );
		$this->assertSame( 'firewall', $result->details['reason'] );
		$this->assertStringContainsString( 'Cloudflare', $result->cause );
		$this->assert_server_cron_command( $result->to_array() );
	}

	public function test_spawn_other_error_status_fails_as_firewall(): void {
		$this->fake_http( $this->response( 503 ) );

		$result = ( new SpawnCheck() )->run();

		$this->assertSame( 'fail', $result->status );
		$this->assertSame( 'firewall', $result->details['reason'] );
		$this->assertSame( 503, $result->details['status'] );
		$this->assert_server_cron_command( $result->to_array() );
	}

	public function test_a_check_with_no_line_to_copy_has_a_null_command(): void {
		$result = ( new LastTickCheck( self::NOW - 3 * HOUR_IN_SECONDS, self::NOW, self::STALE_AFTER ) )->run()->to_array();
		$this->assertArrayHasKey( 'command', $result );
		$this->assertNull( $result['command'] );
	}

	/**
	 * A check that recommends a server cron gives the line as `command`, and its fix points to it
	 * with a colon instead of holding the line, so nothing sticks to the line when it is copied (#235).
	 *
	 * @param array<string, mixed> $result Result::to_array().
	 */
	private function assert_server_cron_command( array $result ): void {
		$this->assertSame( ServerCron::line(), $result['command'] );
		$this->assertStringNotContainsString( 'wget', $result['fix'] );
		$this->assertStringEndsWith( 'this line:', $result['fix'] );
	}

	public function test_runs_every_check_and_reports_the_worst_status(): void {
		$diagnosis = new Diagnosis( new AlternateWpCronCheck( true ), new LastTickCheck( self::NOW - 60, self::NOW, self::STALE_AFTER ) );

		$report = $diagnosis->run();

		$this->assertSame( 'warn', $report['status'] );
		$this->assertSame( array( 'alternate_wp_cron', 'last_tick' ), array_column( $report['checks'], 'id' ) );
	}

	public function test_checks_can_be_added_by_filter_and_junk_is_ignored(): void {
		$extra = new class() implements Check {
			public function run(): Result {
				return Result::fail( 'custom', 'Custom', 'Something broke.', 'Fix it.' );
			}
		};
		add_filter(
			'perfcron_diagnosis_checks',
			static function ( array $checks ) use ( $extra ): array {
				$checks[] = $extra;
				$checks[] = 'not a check';
				return $checks;
			}
		);

		$report = ( new Diagnosis( new AlternateWpCronCheck( false ) ) )->run();

		$this->assertSame( array( 'alternate_wp_cron', 'custom' ), array_column( $report['checks'], 'id' ) );
		$this->assertSame( 'fail', $report['status'] );
	}

	public function test_a_check_that_throws_is_reported_not_fatal(): void {
		$broken = new class() implements Check {
			public function run(): Result {
				throw new \RuntimeException( 'boom' );
			}
		};

		$report = ( new Diagnosis( $broken, new AlternateWpCronCheck( false ) ) )->run();

		$this->assertCount( 2, $report['checks'] );
		$this->assertSame( 'error', $report['checks'][0]['status'] );
		$this->assertStringContainsString( 'boom', $report['checks'][0]['cause'] );
		$this->assertSame( 'pass', $report['checks'][1]['status'] );
	}

	public function test_for_site_reads_the_last_tick_option_and_settings(): void {
		update_option( 'perfcron_last_tick', time() - 5 * HOUR_IN_SECONDS );
		$this->fake_http( $this->response( 200 ) );

		$report = Diagnosis::for_site()->run();
		$by_id  = array_column( $report['checks'], null, 'id' );

		$this->assertSame( array( 'disable_wp_cron', 'alternate_wp_cron', 'lock_timeout', 'event_count', 'stuck_lock', 'last_tick', 'traffic', 'spawn' ), array_keys( $by_id ) );
		$this->assertSame( 'fail', $by_id['last_tick']['status'] );
	}

	public function test_for_site_without_the_spawn_test_makes_no_http_request(): void {
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$requests ) {
				++$requests;
				return new WP_Error( 'blocked', 'No HTTP in this test.' );
			}
		);

		$report = Diagnosis::for_site( false )->run();

		$this->assertSame( array( 'disable_wp_cron', 'alternate_wp_cron', 'lock_timeout', 'event_count', 'stuck_lock', 'last_tick', 'traffic' ), array_column( $report['checks'], 'id' ) );
		$this->assertSame( 0, $requests );
	}

	public function test_for_site_lock_checks_read_the_cron_array_and_the_doing_cron_lock(): void {
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$requests ) {
				++$requests;
				return new WP_Error( 'blocked', 'No HTTP in this test.' );
			}
		);
		wp_schedule_event( time() + 60, 'hourly', 'perfcron_test_hourly' );
		update_option( 'perfcron_last_tick', time() - 2 * HOUR_IN_SECONDS );
		$lock = sprintf( '%.22F', time() - HOUR_IN_SECONDS );
		set_transient( 'doing_cron', $lock );

		$by_id = array_column( Diagnosis::for_site( false )->run()['checks'], null, 'id' );

		$this->assertSame( WP_CRON_LOCK_TIMEOUT, $by_id['lock_timeout']['details']['timeout'] );
		$this->assertSame( 'warn', $by_id['stuck_lock']['status'] );
		$this->assertSame( $lock, get_transient( 'doing_cron' ) );
		$this->assertSame( 0, $requests );

		delete_transient( 'doing_cron' );
		wp_clear_scheduled_hook( 'perfcron_test_hourly' );
	}

	public function test_for_site_event_count_counts_single_events_in_the_cron_array(): void {
		$cron = (array) _get_cron_array();
		for ( $i = 0; $i < 1000; $i++ ) {
			$cron[ time() + 60 + $i ]['perfcron_test_flood'][ md5( (string) $i ) ] = array(
				'schedule' => false,
				'args'     => array( $i ),
			);
		}
		_set_cron_array( $cron );

		$by_id = array_column( Diagnosis::for_site( false )->run()['checks'], null, 'id' );

		$this->assertSame( 'warn', $by_id['event_count']['status'] );
		$this->assertSame( 'perfcron_test_flood', $by_id['event_count']['details']['hooks'][0]['hook'] );
		$this->assertSame( 1000, $by_id['event_count']['details']['hooks'][0]['count'] );

		wp_unschedule_hook( 'perfcron_test_flood' );
	}
}
