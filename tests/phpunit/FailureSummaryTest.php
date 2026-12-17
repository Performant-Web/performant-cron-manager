<?php
/**
 * F12 free daily summary of failed events (SPEC §8 F12; #343).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\FailureSummary;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\Plugin;
use WP_UnitTestCase;

/**
 * Covers FailureSummary and RunLog::failed_hooks_since().
 */
class FailureSummaryTest extends WP_UnitTestCase {

	/**
	 * Emails caught by pre_wp_mail.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $mails = array();

	/**
	 * What pre_wp_mail returns: false fails the send.
	 *
	 * @var bool
	 */
	private bool $mail_result = true;

	/**
	 * The run log, on a real table.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Summary under test.
	 *
	 * @var FailureSummary
	 */
	private FailureSummary $summary;

	/**
	 * A fresh table, the setting on, no state, every email captured.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->mails       = array();
		$this->mail_result = true;
		add_filter( 'pre_wp_mail', array( $this, 'capture' ), 10, 2 );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log = new RunLog( $wpdb );
		$this->log->drop_table();
		$this->log->create_table();
		delete_option( 'perfcron_settings' );
		Plugin::settings()->update( array( 'failure_summary' => true ) );
		delete_option( FailureSummary::STATE_OPTION );
		$this->summary = new FailureSummary( $this->log, new OwnerResolver() );
	}

	/**
	 * Drop the table and the capture.
	 */
	public function tear_down() {
		$this->log->drop_table();
		remove_filter( 'pre_wp_mail', array( $this, 'capture' ), 10 );
		parent::tear_down();
	}

	/**
	 * The pre_wp_mail filter.
	 *
	 * @param null|bool            $short_circuit Earlier value.
	 * @param array<string, mixed> $atts          The email.
	 */
	public function capture( $short_circuit, array $atts ): bool {
		$this->mails[] = $atts;
		if ( ! $this->mail_result ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, fired as wp_mail would.
			do_action( 'wp_mail_failed', new \WP_Error( 'wp_mail_failed', 'SMTP connect() failed.' ) );
		}
		return $this->mail_result;
	}

	/**
	 * Log a run.
	 *
	 * @param string $hook    Hook.
	 * @param int    $ago     Seconds ago.
	 * @param string $status  Status.
	 * @param string $error   Error.
	 * @param string $owner   Stored owner.
	 */
	private function row( string $hook, int $ago, string $status = 'failed', string $error = 'Boom', string $owner = 'core' ): void {
		$this->log->record(
			array(
				'run_id'     => bin2hex( random_bytes( 8 ) ),
				'hook'       => $hook,
				'owner'      => $owner,
				'started_at' => gmdate( 'Y-m-d H:i:s', time() - $ago ),
				'status'     => $status,
				'error'      => $error,
				'context'    => 'cron',
			)
		);
	}

	public function test_no_failures_no_email_and_the_window_advances(): void {
		$this->row( 'ok_hook', 60, 'ok', '' );
		$now = time();

		$this->summary->run( $now );

		$this->assertCount( 0, $this->mails );
		$this->assertSame( $now, $this->summary->state()['window_end'] );
	}

	public function test_lists_hooks_by_failures_with_owner_count_and_error_first_line(): void {
		$this->row( 'hook_b', 30, 'failed', 'B broke' );
		$this->row( 'hook_a', 300, 'failed', 'Old A' );
		$this->row( 'hook_a', 200, 'failed', 'Older A' );
		$this->row( 'hook_a', 100, 'failed', "Fatal A\nStack trace line" );

		$this->summary->run( time() );

		$this->assertCount( 1, $this->mails );
		$body = (string) $this->mails[0]['message'];
		$this->assertStringContainsString( '2 scheduled events failed', (string) $this->mails[0]['subject'] );
		$this->assertLessThan( strpos( $body, 'hook_b (' ), strpos( $body, 'hook_a (' ) );
		$this->assertStringContainsString( 'hook_a (WordPress core)', $body );
		$this->assertStringContainsString( 'Failed 3 times', $body );
		$this->assertStringContainsString( 'Failed 1 time,', $body );
		$this->assertStringContainsString( "Fatal A\n", $body );
		$this->assertStringNotContainsString( 'Stack trace line', $body );
		$this->assertStringContainsString( 'B broke', $body );
	}

	public function test_one_hook_says_one_event_in_the_subject(): void {
		$this->row( 'hook_a', 60 );

		$this->summary->run( time() );

		$this->assertStringEndsWith( '] 1 scheduled event failed', (string) $this->mails[0]['subject'] );
	}

	public function test_at_most_20_hooks_and_the_rest_counted(): void {
		for ( $i = 1; $i <= 25; $i++ ) {
			$this->row( 'hook_' . $i, 60 + $i );
		}

		$this->summary->run( time() );

		$body = (string) $this->mails[0]['message'];
		$this->assertSame( 20, substr_count( $body, 'Failed 1 time,' ) );
		$this->assertStringContainsString( 'and 5 more', $body );
	}

	public function test_setting_off_sends_nothing_and_keeps_the_state(): void {
		Plugin::settings()->update( array( 'failure_summary' => false ) );
		$this->row( 'hook_a', 60 );

		$this->summary->run( time() );

		$this->assertCount( 0, $this->mails );
		$this->assertFalse( get_option( FailureSummary::STATE_OPTION ) );
	}

	public function test_off_by_default(): void {
		delete_option( 'perfcron_settings' );
		$this->row( 'hook_a', 60 );

		$this->summary->run( time() );

		$this->assertCount( 0, $this->mails );
	}

	public function test_no_handler_rows_alone_send_nothing(): void {
		$this->row( 'hook_a', 60, 'no_handler', '' );
		$this->row( 'hook_b', 60, 'skipped', '' );

		$this->summary->run( time() );

		$this->assertCount( 0, $this->mails );
	}

	public function test_only_failures_since_the_last_summary_count(): void {
		$this->row( 'old_hook', 2 * HOUR_IN_SECONDS );
		update_option( FailureSummary::STATE_OPTION, array( 'window_end' => time() - HOUR_IN_SECONDS ) );
		$this->row( 'new_hook', 60 );

		$this->summary->run( time() );

		$body = (string) $this->mails[0]['message'];
		$this->assertStringContainsString( 'new_hook', $body );
		$this->assertStringNotContainsString( 'old_hook', $body );
	}

	public function test_first_run_covers_the_last_24_hours(): void {
		$this->row( 'too_old', DAY_IN_SECONDS + HOUR_IN_SECONDS );
		$this->row( 'recent', HOUR_IN_SECONDS );

		$this->summary->run( time() );

		$body = (string) $this->mails[0]['message'];
		$this->assertStringContainsString( 'recent', $body );
		$this->assertStringNotContainsString( 'too_old', $body );
	}

	public function test_a_failed_send_is_logged_keeps_the_window_and_the_next_run_covers_both_days(): void {
		$start = time() - 2 * DAY_IN_SECONDS;
		update_option( FailureSummary::STATE_OPTION, array( 'window_end' => $start ) );
		$this->row( 'day_one', DAY_IN_SECONDS + 60 );
		$this->mail_result = false;

		$this->summary->run( time() - DAY_IN_SECONDS );

		$state = $this->summary->state();
		$this->assertSame( $start, $state['window_end'] );
		$this->assertFalse( $state['last']['sent'] );
		$this->assertSame( 'SMTP connect() failed.', $state['last']['error'] );
		$alerts = array_values( array_filter( $this->log->recent( 10 ), static fn( $r ) => 'alert' === $r['context'] ) );
		$this->assertCount( 1, $alerts );
		$this->assertSame( FailureSummary::HOOK, $alerts[0]['hook'] );
		$this->assertSame( 'failed', $alerts[0]['status'] );

		// Its own failed send was logged "now"; make it fall inside the next window.
		$this->row( 'day_two', 60 );
		$this->mail_result = true;
		$this->mails       = array();
		$this->summary->run( time() + 5 );

		$body = (string) $this->mails[0]['message'];
		$this->assertStringContainsString( 'day_one', $body );
		$this->assertStringContainsString( 'day_two', $body );
		$this->assertStringNotContainsString( FailureSummary::HOOK, $body );
		$this->assertTrue( $this->summary->state()['last']['sent'] );
	}

	public function test_no_url_but_the_sites_own_admin_url(): void {
		$this->row( 'hook_a', 60, 'failed', 'cURL error 28' );

		$this->summary->run( time() );

		$text = $this->mails[0]['subject'] . "\n" . $this->mails[0]['message'];
		preg_match_all( '#https?://\S+#', $text, $urls );
		$this->assertSame( array( admin_url( 'tools.php?page=performant-cron-manager&tab=log&status=failed' ) ), $urls[0] );
	}

	public function test_a_missing_table_sends_nothing_and_records_nothing(): void {
		$this->row( 'hook_a', 60 );
		$this->log->drop_table();

		$this->summary->run( time() );

		$this->assertCount( 0, $this->mails );
		$this->assertFalse( get_option( FailureSummary::STATE_OPTION ) );
	}

	public function test_switching_the_setting_on_forgets_the_old_window(): void {
		Plugin::settings()->update( array( 'failure_summary' => false ) );
		update_option( FailureSummary::STATE_OPTION, array( 'window_end' => 1 ) );
		$this->summary->hook();

		Plugin::settings()->update( array( 'failure_summary' => true ) );

		$this->assertFalse( get_option( FailureSummary::STATE_OPTION ) );
	}

	public function test_site_setup_schedules_the_daily_event_once(): void {
		wp_clear_scheduled_hook( FailureSummary::HOOK );

		Plugin::site_setup()->run();
		Plugin::site_setup()->run();

		$this->assertSame( 'daily', wp_get_schedule( FailureSummary::HOOK ) );
		$events = 0;
		foreach ( _get_cron_array() as $hooks ) {
			$events += count( $hooks[ FailureSummary::HOOK ] ?? array() );
		}
		$this->assertSame( 1, $events );
	}

	public function test_uninstall_removes_the_state_even_when_keeping_data(): void {
		Plugin::settings()->update( array( 'keep_data_on_uninstall' => true ) );
		update_option( FailureSummary::STATE_OPTION, array( 'window_end' => 5 ), false );

		Plugin::lifecycle()->uninstall_site();

		$this->assertFalse( get_option( FailureSummary::STATE_OPTION ) );
	}
}
