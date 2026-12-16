<?php
/**
 * SPEC §7, §9 component 11: the two Site Health tests and their status mapping (#130).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\ActionSchedulerAdapter;
use Performant\CronManager\Diagnosis\Guides;
use Performant\CronManager\SiteHealthTests;
use WP_UnitTestCase;

/**
 * Covers SiteHealthTests.
 */
class SiteHealthTestsTest extends WP_UnitTestCase {

	/**
	 * Tests built on a fixed diagnosis report.
	 *
	 * @param string                           $status Overall diagnosis status.
	 * @param array<int, array<string, mixed>> $checks Check results.
	 */
	private function with_report( string $status, array $checks = array() ): SiteHealthTests {
		return new SiteHealthTests(
			new ActionSchedulerAdapter(),
			static fn(): array => array(
				'status' => $status,
				'checks' => $checks,
			)
		);
	}

	/**
	 * One non-passing check result.
	 *
	 * @param string $status warn or fail.
	 */
	private function check( string $status ): array {
		return array(
			'id'         => 'last_tick',
			'label'      => 'Cron ran 5 hours ago',
			'status'     => $status,
			'cause'      => 'Cron has not run for 5 hours & more.',
			'fix'        => 'Look at the loopback test.',
			'details'    => array(),
			'learn_more' => Guides::for_check( 'last_tick' ),
		);
	}

	public function test_registers_both_direct_tests_when_action_scheduler_is_present(): void {
		$tests = ( new SiteHealthTests( new ActionSchedulerAdapter( static fn() => true ) ) )->add_tests( array( 'direct' => array() ) );

		$this->assertSame( array( SiteHealthTests::CRON_TEST, SiteHealthTests::PAST_DUE_TEST ), array_keys( $tests['direct'] ) );
		$this->assertIsCallable( $tests['direct'][ SiteHealthTests::CRON_TEST ]['test'] );
		$this->assertIsCallable( $tests['direct'][ SiteHealthTests::PAST_DUE_TEST ]['test'] );
	}

	public function test_past_due_test_is_absent_without_action_scheduler(): void {
		$tests = ( new SiteHealthTests( new ActionSchedulerAdapter( static fn() => false ) ) )->add_tests( array( 'direct' => array() ) );

		$this->assertSame( array( SiteHealthTests::CRON_TEST ), array_keys( $tests['direct'] ) );
	}

	public function test_nothing_is_registered_on_front_end_requests(): void {
		$this->assertFalse( is_admin() );
		$this->assertFalse( has_filter( 'site_status_tests' ) );
	}

	public function test_hook_adds_the_site_status_tests_filter(): void {
		$tests = $this->with_report( 'pass' );
		$tests->hook();

		$this->assertSame( 10, has_filter( 'site_status_tests', array( $tests, 'add_tests' ) ) );
	}

	public function test_cron_pass_is_good_with_badge_and_link(): void {
		$result = $this->with_report( 'pass' )->cron_running();

		$this->assertSame( 'good', $result['status'] );
		$this->assertSame( 'Cron is running', $result['label'] );
		$this->assertSame( SiteHealthTests::CRON_TEST, $result['test'] );
		$this->assertSame(
			array(
				'label' => 'Performance',
				'color' => 'blue',
			),
			$result['badge']
		);
		$this->assertStringContainsString( 'page=performant-cron-manager', $result['actions'] );
		$this->assertStringNotContainsString( 'Learn more', $result['description'] );
	}

	public function test_cron_warn_is_recommended_with_cause_and_fix(): void {
		$result = $this->with_report( 'warn', array( $this->check( 'warn' ) ) )->cron_running();

		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( 'Cron has not run for 5 hours &amp; more.', $result['description'] );
		$this->assertStringContainsString( 'Look at the loopback test.', $result['description'] );
	}

	public function test_cron_fail_is_critical(): void {
		$result = $this->with_report( 'fail', array( $this->check( 'fail' ) ) )->cron_running();

		$this->assertSame( 'critical', $result['status'] );
		$this->assertSame( 'Cron is not running', $result['label'] );
		$this->assertStringContainsString( 'Cron ran 5 hours ago', $result['description'] );
		$this->assertStringContainsString(
			'<p>Look at the loopback test.</p><p><a class="perfcron-learn-more" href="https://performantweb.com/guides/wp-cron-not-running" aria-label="Learn more: Cron ran 5 hours ago">Learn more</a></p>',
			$result['description'],
			'The link comes after the fix.'
		);
	}

	public function test_cron_problem_shows_its_line_to_copy_in_its_own_code_element(): void {
		$check            = $this->check( 'fail' );
		$check['fix']     = 'Set up a server cron with this line:';
		$check['command'] = '*/5 * * * * wget -q -O - https://example.org/wp-cron.php?doing_wp_cron >/dev/null 2>&1';

		$result = $this->with_report( 'fail', array( $check ) )->cron_running();

		$this->assertStringContainsString(
			'<p>Set up a server cron with this line:</p><p><code>*/5 * * * * wget -q -O - https://example.org/wp-cron.php?doing_wp_cron &gt;/dev/null 2&gt;&amp;1</code></p><p><a class="perfcron-learn-more"',
			$result['description']
		);
	}

	public function test_cron_problem_without_a_guide_has_no_link(): void {
		$check               = $this->check( 'fail' );
		$check['learn_more'] = null;

		$result = $this->with_report( 'fail', array( $check ) )->cron_running();

		$this->assertStringContainsString( 'Look at the loopback test.', $result['description'] );
		$this->assertStringNotContainsString( 'Learn more', $result['description'] );
	}

	public function test_cron_check_error_is_recommended_not_critical(): void {
		$this->assertSame( 'recommended', $this->with_report( 'error' )->cron_running()['status'] );
	}

	public function test_cron_uses_the_site_diagnosis_without_http(): void {
		update_option( 'perfcron_last_tick', time() - 5 * HOUR_IN_SECONDS );
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'blocked', 'No HTTP in this test.' );
			}
		);

		$result = ( new SiteHealthTests( new ActionSchedulerAdapter() ) )->cron_running();

		$this->assertSame( 'critical', $result['status'] );
		$this->assertSame( 0, $requests );
	}

	public function test_no_past_due_actions_is_good(): void {
		$this->clear_past_due();

		$result = ( new SiteHealthTests( new ActionSchedulerAdapter() ) )->past_due();

		$this->assertSame( 'good', $result['status'] );
		$this->assertSame( SiteHealthTests::PAST_DUE_TEST, $result['test'] );
		$this->assertStringContainsString( 'tab=action-scheduler', $result['actions'] );
		$this->assertStringNotContainsString( 'Learn more', $result['description'] );
	}

	public function test_past_due_actions_are_recommended_with_count_and_oldest_age(): void {
		$this->clear_past_due();
		as_schedule_single_action( time() - 3 * HOUR_IN_SECONDS, 'perfcron_test_as', array( 1 ), 'perfcron-test' );
		as_schedule_single_action( time() - HOUR_IN_SECONDS, 'perfcron_test_as', array( 2 ), 'perfcron-test' );

		$result = ( new SiteHealthTests( new ActionSchedulerAdapter() ) )->past_due();

		$this->assertSame( 'recommended', $result['status'] );
		$this->assertSame( '2 Action Scheduler actions are past due', $result['label'] );
		$this->assertStringContainsString( 'The oldest was due 3 hours ago.', $result['description'] );
		$this->assertStringContainsString( '<a class="perfcron-learn-more" href="https://performantweb.com/guides/past-due-actions" aria-label="Learn more: 2 Action Scheduler actions are past due">Learn more</a>', $result['description'] );
	}

	/**
	 * Cancel pending actions already past due, so the counts start from zero.
	 */
	private function clear_past_due(): void {
		$this->assertTrue( class_exists( \ActionScheduler::class ), 'Action Scheduler is installed in the dev image and CI' );
		$store = \ActionScheduler::store();
		$ids   = $store->query_actions(
			array(
				'status'   => 'pending',
				'date'     => as_get_datetime_object( time() ),
				'per_page' => -1,
			)
		);
		foreach ( $ids as $id ) {
			$store->cancel_action( (int) $id );
		}
	}
}
