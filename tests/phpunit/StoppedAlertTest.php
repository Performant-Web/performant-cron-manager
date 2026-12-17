<?php
/**
 * F8 free cron-stopped email (SPEC §8 F8, §10, §12 F8; #128).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Plugin;
use Performant\CronManager\StoppedAlert;
use Performant\CronManager\TickRecorder;
use WP_UnitTestCase;

/**
 * Covers StoppedAlert: detection, one email per outage, recovery, the setting, the write budget.
 */
class StoppedAlertTest extends WP_UnitTestCase {

	/**
	 * Emails caught by pre_wp_mail.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $mails = array();

	/**
	 * What pre_wp_mail returns: null lets the capture count as sent, false fails the send.
	 *
	 * @var bool|null
	 */
	private ?bool $mail_result = true;

	/**
	 * Alert under test.
	 *
	 * @var StoppedAlert
	 */
	private StoppedAlert $alert;

	/**
	 * Capture every email; start with no state and default settings.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->mails       = array();
		$this->mail_result = true;
		add_filter( 'pre_wp_mail', array( $this, 'capture' ), 10, 2 );
		delete_option( StoppedAlert::STATE_OPTION );
		delete_option( 'perfcron_settings' );
		// Off by default (#334); these tests cover the alert once the owner has switched it on.
		Plugin::settings()->update( array( 'stopped_alert' => true ) );
		$this->alert = new StoppedAlert( new RunLog( $wpdb ) );
	}

	/**
	 * Remove the capture.
	 */
	public function tear_down() {
		remove_filter( 'pre_wp_mail', array( $this, 'capture' ), 10 );
		remove_all_actions( 'shutdown' );
		parent::tear_down();
	}

	/**
	 * The pre_wp_mail filter.
	 *
	 * @param null|bool            $short_circuit Earlier value.
	 * @param array<string, mixed> $atts          The email.
	 */
	public function capture( $short_circuit, array $atts ): ?bool {
		$this->mails[] = $atts;
		if ( false === $this->mail_result ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, fired as wp_mail would.
			do_action( 'wp_mail_failed', new \WP_Error( 'wp_mail_failed', 'SMTP connect() failed.' ) );
		}
		return $this->mail_result;
	}

	/**
	 * Store the last tick this many hours ago.
	 *
	 * @param float $hours Hours ago.
	 */
	private function last_tick_hours_ago( float $hours ): void {
		update_option( TickRecorder::LAST_TICK_OPTION, time() - (int) ( $hours * HOUR_IN_SECONDS ), true );
	}

	/**
	 * Count option writes to our state during a callback.
	 *
	 * @param callable $callback What to run.
	 */
	private function state_writes( callable $callback ): int {
		$writes = 0;
		$count  = static function () use ( &$writes ): void {
			++$writes;
		};
		add_action( 'update_option_' . StoppedAlert::STATE_OPTION, $count );
		add_action( 'add_option_' . StoppedAlert::STATE_OPTION, $count );
		$callback();
		remove_action( 'update_option_' . StoppedAlert::STATE_OPTION, $count );
		remove_action( 'add_option_' . StoppedAlert::STATE_OPTION, $count );
		return $writes;
	}

	/**
	 * Run send_after_response(), which ends every output buffer as on a real shutdown, then open
	 * PHPUnit's buffers again so the test runner finds the level it left.
	 *
	 * @param int $own Buffers the test opened itself (ended, not reopened).
	 * @return int The buffer level when send_after_response() returned.
	 */
	private function send_after_the_page( int $own = 0 ): int {
		$runner = ob_get_level() - $own;
		$this->alert->send_after_response();
		$after = ob_get_level();
		for ( $i = 0; $i < $runner; $i++ ) {
			ob_start();
		}
		return $after;
	}

	public function test_healthy_cron_sends_nothing_and_writes_nothing(): void {
		$this->alert->state(); // The state exists after the first load.
		$this->last_tick_hours_ago( 0.5 );

		$writes = $this->state_writes( array( $this->alert, 'check_on_admin_load' ) );

		$this->assertSame( 0, $writes );
		$this->assertSame( array(), $this->mails );
	}

	public function test_healthy_admin_load_costs_no_query(): void {
		global $wpdb;
		$this->alert->state();
		$this->last_tick_hours_ago( 1.5 ); // Past the 1 h minimum, inside the 2 h default: settings must not be read.
		wp_cache_delete( 'perfcron_settings', 'options' );
		$before = $wpdb->num_queries;

		$this->alert->check_on_admin_load();

		$this->assertSame( 0, $wpdb->num_queries - $before );
	}

	public function test_admin_load_with_stale_tick_only_flags_and_sends_after_the_response(): void {
		$this->last_tick_hours_ago( 3 );

		$this->alert->check_on_admin_load();

		$this->assertSame( array(), $this->mails, 'Nothing is sent before the page is delivered.' );
		$this->assertSame( 'pending', $this->alert->state()['status'] );

		$this->send_after_the_page();

		$this->assertCount( 1, $this->mails );
		$this->assertSame( get_option( 'admin_email' ), $this->mails[0]['to'] );
		$this->assertStringContainsString( 'Scheduled tasks have stopped running', $this->mails[0]['subject'] );
		$this->assertStringContainsString( 'Cron Manager', $this->mails[0]['message'] );
		$this->assertSame( 'sent', $this->alert->state()['status'] );
	}

	public function test_one_email_per_outage(): void {
		$this->last_tick_hours_ago( 3 );

		for ( $i = 0; $i < 5; $i++ ) {
			$this->alert->check_on_admin_load();
			$this->alert->send_pending();
		}
		$this->alert->check_in_cron();

		$this->assertCount( 1, $this->mails );
	}

	public function test_pending_email_is_sent_on_our_screen(): void {
		$this->last_tick_hours_ago( 3 );
		$this->alert->check_on_admin_load();

		$this->assertSame( array(), $this->mails );

		$this->alert->send_pending(); // What load-tools_page_performant-cron-manager runs.

		$this->assertCount( 1, $this->mails );
	}

	public function test_nothing_when_the_setting_is_off(): void {
		Plugin::settings()->update( array( 'stopped_alert' => false ) );
		$this->alert->sync_settings();
		$this->last_tick_hours_ago( 30 );

		$this->alert->check_on_admin_load();
		$this->alert->send_pending();
		$this->alert->check_in_cron();

		$this->assertSame( array(), $this->mails );
	}

	public function test_off_by_default_a_stale_tick_sends_nothing_and_writes_nothing(): void {
		delete_option( 'perfcron_settings' );
		delete_option( StoppedAlert::STATE_OPTION ); // set_up's save synced it through the booted plugin.
		$this->last_tick_hours_ago( 30 );

		$writes = $this->state_writes(
			function (): void {
				$this->alert->check_on_admin_load();
				$this->alert->check_on_front_load();
				$this->alert->send_pending();
				$this->alert->check_in_cron();
			}
		);

		$this->assertSame( 0, $writes, 'No pending flag is written while the alert is off.' );
		$this->assertFalse( get_option( StoppedAlert::STATE_OPTION ) );
		$this->assertSame( array(), $this->mails );
	}

	public function test_off_with_an_existing_state_writes_no_pending_flag(): void {
		delete_option( 'perfcron_settings' );
		$this->alert->sync_settings();
		$this->last_tick_hours_ago( 30 );

		$writes = $this->state_writes( array( $this->alert, 'check_on_admin_load' ) );

		$this->assertSame( 0, $writes );
		$this->assertSame( '', $this->alert->state()['status'] );
	}

	public function test_a_saved_true_still_sends(): void {
		$this->assertTrue( get_option( 'perfcron_settings' )['stopped_alert'] );
		$this->last_tick_hours_ago( 3 );

		$this->alert->check_in_cron();

		$this->assertCount( 1, $this->mails );
	}

	public function test_threshold_follows_the_setting(): void {
		Plugin::settings()->update( array( 'stopped_after_hours' => 5 ) );
		$this->alert->sync_settings();
		$this->last_tick_hours_ago( 3 );

		$this->assertFalse( $this->alert->flag_if_stale( time() ) );

		$this->last_tick_hours_ago( 6 );
		$this->assertTrue( $this->alert->flag_if_stale( time() ) );
	}

	public function test_recovery_sends_running_again_and_a_new_outage_alerts_again(): void {
		$this->last_tick_hours_ago( 3 );
		$this->alert->check_in_cron();
		$this->assertCount( 1, $this->mails );

		$this->alert->recovered( time() );
		$this->assertCount( 2, $this->mails );
		$this->assertStringContainsString( 'running again', $this->mails[1]['subject'] );
		$this->assertSame( '', $this->alert->state()['status'] );

		$this->last_tick_hours_ago( 3 );
		$this->alert->check_in_cron();
		$this->assertCount( 3, $this->mails );
		$this->assertStringContainsString( 'stopped running', $this->mails[2]['subject'] );
	}

	public function test_a_recorded_tick_ends_the_outage(): void {
		global $wpdb;
		$this->alert->hook();
		$this->last_tick_hours_ago( 3 );
		$this->alert->check_in_cron();

		( new TickRecorder( new RunLog( $wpdb ), new \Performant\CronManager\OwnerResolver() ) )->record_tick();

		$this->assertSame( '', $this->alert->state()['status'] );
		$this->assertCount( 2, $this->mails );
	}

	public function test_no_recovery_email_when_none_was_sent(): void {
		$this->last_tick_hours_ago( 3 );
		$this->alert->check_on_admin_load(); // Pending, never sent.

		$this->alert->recovered( time() );

		$this->assertSame( array(), $this->mails );
		$this->assertSame( '', $this->alert->state()['status'] );
	}

	public function test_flag_is_written_at_most_once_per_hour(): void {
		$this->alert->state();
		$this->last_tick_hours_ago( 3 );
		$now = time();

		$writes = $this->state_writes(
			function () use ( $now ): void {
				for ( $minute = 0; $minute < 60; $minute += 5 ) {
					$this->alert->flag_if_stale( $now + $minute * MINUTE_IN_SECONDS );
				}
			}
		);

		$this->assertSame( 1, $writes );
	}

	/**
	 * #295: the flag and the send's result are two writes. The result and the new status share one save.
	 */
	public function test_an_outage_send_stores_its_result_in_one_write(): void {
		$this->alert->state();
		$this->last_tick_hours_ago( 3 );

		$writes = $this->state_writes(
			function (): void {
				$this->alert->flag_if_stale( time() ); // The flag: one write.
				$this->alert->send_pending(); // The result: one write.
			}
		);

		$this->assertSame( 2, $writes );
		$state = get_option( StoppedAlert::STATE_OPTION );
		$this->assertSame( 'sent', $state['status'] );
		$this->assertTrue( $state['last']['alert']['sent'] );
	}

	/**
	 * #295: a refused send still stores its result in the same single write as the status.
	 */
	public function test_a_refused_outage_send_is_stored_in_one_write(): void {
		$this->alert->state();
		$this->last_tick_hours_ago( 3 );
		$this->mail_result = false;

		$writes = $this->state_writes(
			function (): void {
				$this->alert->flag_if_stale( time() );
				$this->alert->send_pending();
			}
		);

		$this->assertSame( 2, $writes );
		$state = get_option( StoppedAlert::STATE_OPTION );
		$this->assertSame( 'failed', $state['status'] );
		$this->assertFalse( $state['last']['alert']['sent'] );
		$this->assertSame( 'SMTP connect() failed.', $state['last']['alert']['error'] );
	}

	/**
	 * #295: the recovery email and the idle state are one write.
	 */
	public function test_recovery_after_a_sent_outage_writes_the_state_once(): void {
		$this->alert->state();
		$this->last_tick_hours_ago( 3 );
		$this->alert->flag_if_stale( time() );
		$this->alert->send_pending();

		$writes = $this->state_writes( fn () => $this->alert->recovered( time() ) );

		$this->assertSame( 1, $writes );
		$this->assertCount( 2, $this->mails, 'The stopped email, then the recovery email.' );
		$this->assertSame( '', get_option( StoppedAlert::STATE_OPTION )['status'] );
	}

	public function test_never_alerts_without_a_recorded_tick(): void {
		delete_option( TickRecorder::LAST_TICK_OPTION );

		$this->alert->check_in_cron();

		$this->assertSame( array(), $this->mails );
	}

	public function test_recipient_setting_overrides_admin_email(): void {
		Plugin::settings()->update( array( 'alert_email' => 'ops@example.org' ) );
		$this->last_tick_hours_ago( 3 );

		$this->alert->check_in_cron();

		$this->assertSame( 'ops@example.org', $this->mails[0]['to'] );
	}

	public function test_a_failed_send_is_logged_and_not_retried(): void {
		global $wpdb;
		$log = new RunLog( $wpdb );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$log->drop_table();
		$log->create_table();
		$this->mail_result = false;
		$this->last_tick_hours_ago( 3 );

		$this->alert->check_in_cron();
		$this->alert->check_in_cron();

		$rows = $log->recent( 5 );
		$log->drop_table();
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'failed', $this->alert->state()['status'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'alert', $rows[0]['context'] );
		$this->assertStringContainsString( 'SMTP connect() failed.', (string) $rows[0]['error'] );
	}

	public function test_stale_admin_load_queues_the_send_at_shutdown_on_any_server(): void {
		if ( function_exists( 'fastcgi_finish_request' ) || function_exists( 'litespeed_finish_request' ) ) {
			$this->markTestSkipped( 'This SAPI can finish the response; the case is the server that cannot (mod_php, CLI).' );
		}
		$this->last_tick_hours_ago( 3 );

		$this->alert->check_on_admin_load();

		$this->assertSame( PHP_INT_MAX, has_action( 'shutdown', array( $this->alert, 'send_after_response' ) ) );
		$this->assertSame( array(), $this->mails );
	}

	public function test_send_after_response_ends_every_output_buffer_before_mailing(): void {
		if ( function_exists( 'fastcgi_finish_request' ) || function_exists( 'litespeed_finish_request' ) ) {
			$this->markTestSkipped( 'This SAPI can finish the response; the case is the server that cannot (mod_php, CLI).' );
		}
		$this->last_tick_hours_ago( 3 );
		$this->alert->check_on_admin_load();
		$levels = array();
		$watch  = static function ( $short_circuit ) use ( &$levels ) {
			$levels[] = ob_get_level();
			return $short_circuit;
		};
		add_filter( 'pre_wp_mail', $watch, 5 );
		ob_start(); // A theme's or plugin's buffer still open at shutdown.

		$after = $this->send_after_the_page( 1 );

		remove_filter( 'pre_wp_mail', $watch, 5 );
		$this->assertSame( array( 0 ), $levels, 'The email goes out once, after every buffer has ended.' );
		$this->assertSame( 0, $after );
		$this->assertCount( 1, $this->mails );
	}

	public function test_stale_front_end_visit_flags_and_queues_the_send_at_shutdown(): void {
		$this->last_tick_hours_ago( 3 );

		$this->alert->check_on_front_load();

		$this->assertSame( array(), $this->mails, 'Nothing is sent before the page is delivered.' );
		$this->assertSame( 'pending', $this->alert->state()['status'] );
		$this->assertSame( PHP_INT_MAX, has_action( 'shutdown', array( $this->alert, 'send_after_response' ) ) );
	}

	public function test_the_front_end_check_runs_on_template_redirect_only(): void {
		$this->alert->hook();

		$this->assertSame( 10, has_action( 'template_redirect', array( $this->alert, 'check_on_front_load' ) ) );
	}

	public function test_one_email_per_outage_across_front_end_and_admin_loads(): void {
		$this->last_tick_hours_ago( 3 );

		for ( $i = 0; $i < 5; $i++ ) {
			$this->alert->check_on_front_load();
			$this->alert->check_on_admin_load();
			$this->alert->send_pending(); // What send_after_response does once the page is delivered.
		}

		$this->assertCount( 1, $this->mails );
	}

	/**
	 * Requests that are not a visit to a page: REST, admin-ajax, cron.
	 *
	 * @return array<string, array{string}>
	 */
	public function not_a_page_visit(): array {
		return array(
			'REST'       => array( 'wp_is_rest_endpoint' ),
			'admin-ajax' => array( 'wp_doing_ajax' ),
			'DOING_CRON' => array( 'wp_doing_cron' ),
		);
	}

	/**
	 * The front-end check does nothing on requests that are not a page visit.
	 *
	 * @dataProvider not_a_page_visit
	 *
	 * @param string $filter The core filter that says what the request is.
	 */
	public function test_front_end_check_skips_requests_that_are_not_a_page_visit( string $filter ): void {
		$this->alert->state();
		$this->last_tick_hours_ago( 3 );
		add_filter( $filter, '__return_true' );

		$writes = $this->state_writes( array( $this->alert, 'check_on_front_load' ) );

		$this->assertSame( 0, $writes );
		$this->assertFalse( has_action( 'shutdown', array( $this->alert, 'send_after_response' ) ) );
	}

	public function test_front_end_check_skips_feeds(): void {
		$this->alert->state();
		$this->last_tick_hours_ago( 3 );
		$this->go_to( get_feed_link() );

		$writes = $this->state_writes( array( $this->alert, 'check_on_front_load' ) );

		$this->assertSame( 0, $writes );
	}

	/**
	 * SPEC §10: front-end and other admin loads cost +0 queries and no write while cron is healthy;
	 * during an outage, repeated loads write the flag once.
	 */
	public function test_budget_front_end_and_admin_loads(): void {
		global $wpdb;
		$this->alert->state();
		$this->last_tick_hours_ago( 1.5 );
		wp_cache_delete( 'perfcron_settings', 'options' );
		$queries = $wpdb->num_queries;

		$writes = $this->state_writes(
			function (): void {
				$this->alert->check_on_front_load();
				$this->alert->check_on_admin_load();
			}
		);

		$this->assertSame( 0, $wpdb->num_queries - $queries, 'Healthy cron: no query.' );
		$this->assertSame( 0, $writes, 'Healthy cron: no write.' );

		$this->last_tick_hours_ago( 3 );
		$writes = $this->state_writes(
			function (): void {
				for ( $i = 0; $i < 10; $i++ ) {
					$this->alert->check_on_front_load();
					$this->alert->check_on_admin_load();
				}
			}
		);

		$this->assertSame( 1, $writes, 'Outage: one flag write, however many loads.' );
	}

	public function test_activation_schedules_the_hourly_check(): void {
		wp_clear_scheduled_hook( StoppedAlert::CHECK_HOOK );

		$this->alert->schedule();

		$this->assertNotFalse( wp_next_scheduled( StoppedAlert::CHECK_HOOK ) );
		$this->assertSame( 'hourly', wp_get_schedule( StoppedAlert::CHECK_HOOK ) );
	}
}
