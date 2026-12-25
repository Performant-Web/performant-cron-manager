<?php
/**
 * SPEC §8 F1: the overview header (green, amber, red), the last tick, past-due and failure counts,
 * and the top cause when red. Decisions on #7: red on any `fail`; amber on `warn` or `error`, an
 * overdue WP-Cron event, a past-due Action Scheduler action or a failure in 24 h; green otherwise.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use ActionScheduler;
use Performant\CronManager\ActionSchedulerAdapter;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\Diagnosis\Check;
use Performant\CronManager\Diagnosis\DisableWpCronCheck;
use Performant\CronManager\Diagnosis\Result;
use Performant\CronManager\OverviewScreen;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\TickRecorder;
use WP_UnitTestCase;

/**
 * Covers OverviewScreen.
 */
class OverviewScreenTest extends WP_UnitTestCase {

	/**
	 * The run log the screen counts failures in.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * A real table (temporary tables don't survive SHOW TABLES), an empty cron array and a recent tick.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->log = new RunLog( $wpdb );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		_set_cron_array( array() );
		update_option( TickRecorder::LAST_TICK_OPTION, time() - 3 * MINUTE_IN_SECONDS, true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		remove_all_filters( 'perfcron_diagnosis_checks' );
		remove_all_actions( 'perfcron_test_late' );
		wp_dequeue_script( OverviewScreen::REPAIR_SCRIPT );
		parent::tear_down();
		$this->log->drop_table();
		delete_transient( RunLog::FAILURE_TRANSIENT ); // After the commit, so the rollback can't bring it back.
	}

	/**
	 * The screen, with Action Scheduler hidden unless a test needs it.
	 *
	 * @param bool $with_as Whether Action Scheduler counts.
	 */
	private function screen( bool $with_as = false ): OverviewScreen {
		return new OverviewScreen( new CronReader(), new OwnerResolver(), $this->log, new ActionSchedulerAdapter( static fn() => $with_as ) );
	}

	/**
	 * Render the screen and return its HTML.
	 *
	 * @param OverviewScreen $screen Screen.
	 */
	private function html( OverviewScreen $screen ): string {
		ob_start();
		$screen->render();
		return (string) ob_get_clean();
	}

	/**
	 * Add one more check through the public filter.
	 *
	 * @param Result $result What the check returns.
	 */
	private function add_check( Result $result ): void {
		add_filter(
			'perfcron_diagnosis_checks',
			function ( array $checks ) use ( $result ) {
				$checks[] = new class( $result ) implements Check {
					/**
					 * Create it.
					 *
					 * @param Result $result Result.
					 */
					public function __construct( private Result $result ) {}

					/**
					 * Run it.
					 */
					public function run(): Result {
						return $this->result;
					}
				};
				return $checks;
			}
		);
	}

	public function test_green_when_cron_ran_three_minutes_ago_and_nothing_is_past_due(): void {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'perfcron_test_future' );
		$status = $this->screen()->status( time() );

		$this->assertSame( 'green', $status['level'] );
		$this->assertSame( 'Cron ran 3 minutes ago', $status['headline'] );
		$this->assertNull( $status['top_cause'] );
		$html = $this->html( $this->screen() );
		$this->assertStringContainsString( 'Cron ran 3 minutes ago', $html );
		$this->assertStringNotContainsString( 'Learn more', $html );
	}

	public function test_red_names_the_cause_and_fix_when_wp_cron_is_disabled_and_no_tick_for_two_hours(): void {
		$last_tick = time() - 2 * HOUR_IN_SECONDS - 60;
		update_option( TickRecorder::LAST_TICK_OPTION, $last_tick, true );
		// The check as for_site() builds it with the constant set; defining it here would leak into every later test.
		add_filter(
			'perfcron_diagnosis_checks',
			static function ( array $checks ) use ( $last_tick ) {
				$checks[0] = new DisableWpCronCheck( true, $last_tick, time(), 2 * HOUR_IN_SECONDS );
				return $checks;
			}
		);

		$status = $this->screen()->status( time() );
		$this->assertSame( 'red', $status['level'] );
		$this->assertSame( 'disable_wp_cron', $status['top_cause']['id'], 'The first fail in registered order.' );

		$html = $this->html( $this->screen() );
		$this->assertStringContainsString( 'DISABLE_WP_CRON is set in wp-config.php', $html );
		$this->assertStringContainsString( 'wp-cron.php', $html, 'The fix names the server cron.' );
		$this->assertMatchesRegularExpression(
			'#class="perfcron-overview-fix">.*</p>\s*<p class="perfcron-overview-learn-more"><a class="perfcron-learn-more" href="https://performantweb.com/guides/wordpress-cron-explained" aria-label="Learn more: [^"]+">Learn more</a></p>#s',
			$html,
			'The link to the mapped guide comes after the fix.'
		);
	}

	public function test_red_with_a_cause_that_has_no_guide_shows_no_link(): void {
		$this->add_check( Result::fail( 'some_plugin_check', 'Theirs', 'cause one', 'fix one' ) );

		$html = $this->html( $this->screen() );
		$this->assertStringContainsString( 'fix one', $html );
		$this->assertStringNotContainsString( 'Learn more', $html );
	}

	public function test_top_cause_is_the_first_fail_in_registered_order(): void {
		$this->add_check( Result::warn( 'a_warning', 'Warn', 'w', 'fw' ) );
		$this->add_check( Result::fail( 'first_fail', 'First', 'cause one', 'fix one' ) );
		$this->add_check( Result::fail( 'second_fail', 'Second', 'cause two', 'fix two' ) );

		$status = $this->screen()->status( time() );
		$this->assertSame( 'red', $status['level'] );
		$this->assertSame( 'first_fail', $status['top_cause']['id'] );
		$html = $this->html( $this->screen() );
		$this->assertStringContainsString( 'cause one', $html );
		$this->assertStringContainsString( 'fix one', $html );
		$this->assertStringNotContainsString( 'cause two', $html );
	}

	public function test_amber_on_a_warning_or_a_check_that_could_not_run(): void {
		$this->add_check( Result::warn( 'a_warning', 'Warn', 'w', 'fw' ) );
		$this->assertSame( 'amber', $this->screen()->status( time() )['level'] );

		remove_all_filters( 'perfcron_diagnosis_checks' );
		$this->add_check( Result::error( 'broken', 'It threw.' ) );
		$this->assertSame( 'amber', $this->screen()->status( time() )['level'] );
	}

	public function test_amber_and_counted_when_a_wp_cron_event_is_overdue(): void {
		add_action( 'perfcron_test_late', '__return_null' );
		wp_schedule_single_event( time() - HOUR_IN_SECONDS, 'perfcron_test_late' );
		wp_schedule_single_event( time() - 60, 'perfcron_test_late', array( 'within-grace' ) );

		$status = $this->screen()->status( time() );
		$this->assertSame( 1, $status['cron_overdue'], 'Only past the 10-minute grace, as on the Events screen.' );
		$this->assertSame( 'amber', $status['level'] );
		remove_action( 'perfcron_test_late', '__return_null' );
	}

	public function test_amber_and_counted_on_a_run_log_failure_in_the_last_24_hours(): void {
		$this->log_row( 'failed', time() - 2 * DAY_IN_SECONDS );
		$this->log_row( 'ok', time() - HOUR_IN_SECONDS );
		$this->assertSame( 0, $this->screen()->status( time() )['log_failures'], 'Older failures and successes do not count.' );
		$this->assertSame( 'green', $this->screen()->status( time() )['level'] );

		$this->log_row( 'failed', time() - HOUR_IN_SECONDS );
		$status = $this->screen()->status( time() );
		$this->assertSame( 1, $status['log_failures'] );
		$this->assertSame( 'amber', $status['level'] );
	}

	public function test_missing_run_log_is_unavailable_not_zero(): void {
		$this->log->drop_table();
		$status = $this->screen()->status( time() );
		$this->assertNull( $status['log_failures'] );
		$this->assertStringContainsString( 'Run log unavailable: table missing', $this->html( $this->screen() ) );
	}

	/**
	 * Store a run-log failure as RunLog does.
	 *
	 * @param int    $at     When it failed.
	 * @param string $during write or upgrade.
	 */
	private function store_failure( int $at, string $during = 'write' ): void {
		set_transient(
			RunLog::FAILURE_TRANSIENT,
			array(
				'at'     => $at,
				'during' => $during,
				'error'  => 'INSERT command denied to user',
			),
			WEEK_IN_SECONDS
		);
	}

	public function test_write_failure_newer_than_the_newest_row_shows_in_red_with_the_fix(): void {
		global $wpdb;
		$this->log_row( 'ok', time() - HOUR_IN_SECONDS );
		$this->store_failure( time() - MINUTE_IN_SECONDS );

		$status = $this->screen()->status( time() );
		$this->assertSame( 'write', $status['log_broken']['during'] ?? null );
		$this->assertSame( 'amber', $status['level'], 'a broken run log is amber, not red: cron itself works' );

		$html = $this->html( $this->screen() );
		$this->assertStringContainsString( 'notice notice-error inline', $html );
		$this->assertStringContainsString( 'The run log couldn&#039;t be written on', $html );
		$this->assertStringContainsString( 'INSERT command denied to user', $html );
		$this->assertStringContainsString( '<code>' . $wpdb->prefix . 'perfcron_log</code>', $html );
		$this->assertStringContainsString( 'then deactivate and reactivate Cron Manager to create it again.', $html );
	}

	public function test_write_failure_older_than_the_newest_row_is_not_shown(): void {
		$this->store_failure( time() - 2 * HOUR_IN_SECONDS );
		$this->log_row( 'ok', time() - HOUR_IN_SECONDS );

		$status = $this->screen()->status( time() );
		$this->assertNull( $status['log_broken'] );
		$this->assertSame( 'green', $status['level'] );
		$this->assertStringNotContainsString( 'notice-error', $this->html( $this->screen() ) );
	}

	public function test_failure_shows_while_the_table_is_missing(): void {
		$this->store_failure( time() - 2 * HOUR_IN_SECONDS );
		$this->log->drop_table();
		$status = $this->screen()->status( time() );
		$this->assertNotNull( $status['log_broken'] );
		$this->assertSame( 'amber', $status['level'] );
	}

	public function test_no_stored_failure_shows_no_notice(): void {
		$this->assertNull( $this->screen()->status( time() )['log_broken'] );
		$this->assertStringNotContainsString( 'notice-error', $this->html( $this->screen() ) );
	}

	public function test_action_scheduler_counts_are_hidden_without_it(): void {
		$status = $this->screen( false )->status( time() );
		$this->assertNull( $status['as_past_due'] );
		$this->assertNull( $status['as_failures'] );
		$this->assertStringNotContainsString( 'Action Scheduler', $this->html( $this->screen( false ) ) );
	}

	public function test_amber_and_counted_on_action_scheduler_past_due_and_recent_failures(): void {
		$this->assertTrue( class_exists( ActionScheduler::class ), 'Action Scheduler is installed in the dev image and CI' );
		$before = $this->screen( true )->status( time() );

		as_schedule_single_action( time() - HOUR_IN_SECONDS, 'perfcron_test_as_late', array( wp_rand() ), 'perfcron-test' );
		$failed = as_schedule_single_action( time() - HOUR_IN_SECONDS, 'perfcron_test_as_failed', array( wp_rand() ), 'perfcron-test' );
		// As the runner does: the attempt (which marks it in progress), then the failure.
		ActionScheduler::store()->log_execution( $failed );
		ActionScheduler::store()->mark_failure( $failed );

		$after = $this->screen( true )->status( time() );
		$this->assertSame( 1, $after['as_past_due'] - $before['as_past_due'] );
		$this->assertSame( 1, $after['as_failures'] - $before['as_failures'] );
		$this->assertSame( 'amber', $after['level'] );
		$this->assertStringContainsString( 'Action Scheduler', $this->html( $this->screen( true ) ) );
	}

	public function test_render_refuses_without_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->html( $this->screen() ) );
	}

	/**
	 * Store one run-log row.
	 *
	 * @param string $status  ok or failed.
	 * @param int    $started Start (Unix time).
	 */
	private function log_row( string $status, int $started ): void {
		$this->log->record(
			array(
				'run_id'      => substr( md5( (string) wp_rand() ), 0, 16 ),
				'hook'        => 'perfcron_test_hook',
				'owner'       => 'unknown',
				'started_at'  => gmdate( 'Y-m-d H:i:s', $started ),
				'duration_ms' => 1,
				'peak_mem_kb' => 1,
				'status'      => $status,
				'error'       => 'failed' === $status ? 'Boom' : null,
				'context'     => 'cron',
			)
		);
	}

	public function test_amber_and_red_headers_link_to_copy_diagnostics_and_green_does_not(): void {
		$link = 'tab=diagnosis#perfcron-diagnostics">Copy diagnostics</a>';
		$this->assertStringNotContainsString( $link, $this->html( $this->screen() ), 'Green shows no link.' );

		$this->add_check( Result::warn( 'a_warning', 'Warn', 'w', 'fw' ) );
		$amber = $this->html( $this->screen() );
		$this->assertStringContainsString( $link, $amber );
		$this->assertStringContainsString( 'and paste them into a support request.', $amber );

		$this->add_check( Result::fail( 'a_fail', 'Fail', 'cause', 'fix' ) );
		$this->assertStringContainsString( $link, $this->html( $this->screen() ) );
	}

	/**
	 * #234: amber lists each reason, one line each: the warn check with its cause and fix, then the counts.
	 */
	public function test_amber_lists_a_warn_check_and_two_overdue_events(): void {
		$this->add_check( Result::warn( 'a_warning', 'Warn', 'Loopback is slow', 'Ask your host' ) );
		add_action( 'perfcron_test_late', '__return_null' ); // Handled, so overdue rather than orphaned.
		wp_schedule_single_event( time() - HOUR_IN_SECONDS, 'perfcron_test_late', array( 1 ) );
		wp_schedule_single_event( time() - HOUR_IN_SECONDS, 'perfcron_test_late', array( 2 ) );

		$status = $this->screen()->status( time() );
		$this->assertSame( 'amber', $status['level'] );
		$this->assertSame(
			array(
				array(
					'text'    => 'Loopback is slow',
					'fix'     => 'Ask your host',
					'command' => null,
				),
				array(
					'text'    => '2 WP-Cron events past due',
					'fix'     => null,
					'command' => null,
				),
			),
			$status['reasons']
		);
		$html = $this->html( $this->screen() );
		$this->assertStringContainsString( '<ul class="perfcron-overview-reasons"><li>Loopback is slow <strong>Fix:</strong> Ask your host</li><li>2 WP-Cron events past due</li></ul>', $html );
	}

	/**
	 * #235: the line to copy is its own code element after the fix, for an amber reason and the red top cause.
	 */
	public function test_a_server_cron_line_is_its_own_code_element(): void {
		$this->add_check( Result::warn( 'a_warning', 'Warn', 'Cron runs late', 'Set up a server cron with this line:', array(), '*/5 * * * * true' ) );
		$this->assertStringContainsString( '<strong>Fix:</strong> Set up a server cron with this line:<br /><code class="perfcron-command">*/5 * * * * true</code></li>', $this->html( $this->screen() ) );

		$this->add_check( Result::fail( 'a_failure', 'Fail', 'Cron is off', 'Set up a server cron with this line:', array(), '*/5 * * * * true' ) );
		$this->assertStringContainsString( '<p><code class="perfcron-command">*/5 * * * * true</code></p>', $this->html( $this->screen() ) );
	}

	public function test_green_lists_no_reasons(): void {
		$status = $this->screen()->status( time() );
		$this->assertSame( 'green', $status['level'] );
		$this->assertSame( array(), $status['reasons'] );
		$this->assertStringNotContainsString( 'perfcron-overview-reasons', $this->html( $this->screen() ) );
	}

	/**
	 * SPEC §8 F6: a missing table shows Repair on the overview, calling POST /log/repair; only
	 * then does the overview load a script.
	 */
	public function test_missing_run_log_offers_repair_and_loads_its_script(): void {
		$this->log->drop_table();
		$html = $this->html( $this->screen() );
		$this->assertStringContainsString( 'id="perfcron-log-repair"', $html );
		$this->assertStringContainsString( 'data-path="/performant-cron/v1/log/repair"', $html );
		$this->assertStringContainsString( '>Repair</button>', $html );
		$this->assertTrue( wp_script_is( OverviewScreen::REPAIR_SCRIPT, 'enqueued' ) );
	}

	public function test_present_run_log_has_no_repair_and_no_script(): void {
		$html = $this->html( $this->screen() );
		$this->assertStringNotContainsString( 'perfcron-log-repair', $html );
		$this->assertFalse( wp_script_is( OverviewScreen::REPAIR_SCRIPT, 'enqueued' ) );
	}

	public function test_amber_lists_a_missing_run_log(): void {
		$this->log->drop_table();
		$this->assertContains(
			array(
				'text'    => 'Run log unavailable: table missing',
				'fix'     => null,
				'command' => null,
			),
			$this->screen()->status( time() )['reasons']
		);
	}

	/**
	 * #234: a non-zero count links to the view behind it; a zero count stays plain text.
	 */
	public function test_non_zero_counts_link_to_their_view_and_zero_counts_do_not(): void {
		add_action( 'perfcron_test_late', '__return_null' ); // Handled, so overdue rather than orphaned.
		wp_schedule_single_event( time() - HOUR_IN_SECONDS, 'perfcron_test_late' );
		$this->log_row( 'failed', time() - HOUR_IN_SECONDS );
		$base = admin_url( 'tools.php?page=performant-cron-manager' );

		$html = $this->html( $this->screen() );
		$this->assertStringContainsString( '<dt><a href="' . esc_url( $base . '&tab=events&status=overdue' ) . '">WP-Cron events past due</a></dt>', $html );
		$this->assertStringContainsString( '<dt><a href="' . esc_url( $base . '&tab=log&status=failed' ) . '">WP-Cron runs failed in the last 24 hours</a></dt>', $html );

		_set_cron_array( array() );
		$this->log->drop_table();
		$this->log->create_table();
		$this->assertStringContainsString( '<dt>WP-Cron events past due</dt>', $this->html( $this->screen() ) );
		$this->assertStringNotContainsString( 'status=failed', $this->html( $this->screen() ) );
	}

	public function test_action_scheduler_counts_link_to_their_lists(): void {
		as_schedule_single_action( time() - HOUR_IN_SECONDS, 'perfcron_test_as_late', array( wp_rand() ), 'perfcron-test' );
		$html = $this->html( $this->screen( true ) );
		$this->assertStringContainsString( esc_url( admin_url( 'tools.php?page=performant-cron-manager&tab=as&status=past-due' ) ), $html );
	}

	public function test_failed_upgrade_shows_in_red_while_the_version_is_old_even_with_newer_rows(): void {
		update_option( 'perfcron_db_version', '1', false );
		$this->store_failure( time() - HOUR_IN_SECONDS, 'upgrade' );
		$this->log_row( 'ok', time() - MINUTE_IN_SECONDS );

		$status = $this->screen()->status( time() );
		$this->assertSame( 'upgrade', $status['log_broken']['during'] ?? null );
		$this->assertSame( 'amber', $status['level'] );
		$html = $this->html( $this->screen() );
		$this->assertStringContainsString( 'couldn&#039;t be upgraded on', $html );
		$this->assertStringContainsString( 'Runs are still logged', $html );

		update_option( 'perfcron_db_version', PERFCRON_DB_VERSION, false );
		$this->assertNull( $this->screen()->status( time() )['log_broken'], 'a finished upgrade clears it' );
	}
}
