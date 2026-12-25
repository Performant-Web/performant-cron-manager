<?php
/**
 * SPEC §8 F3: the admin-ajax loopback endpoint that runs the hook in the background request.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\SafeRunner;
use WP_Ajax_UnitTestCase;
use WPAjaxDieContinueException;

/**
 * Drives handle_loopback() through the real wp_ajax_ hook, as admin-ajax.php does.
 *
 * @group ajax
 */
class SafeRunnerLoopbackTest extends WP_Ajax_UnitTestCase {

	private const HOOK = 'perfcron_test_loopback_hook';

	/**
	 * Run log.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Runner under test.
	 *
	 * @var SafeRunner
	 */
	private SafeRunner $runner;

	/**
	 * Arguments the test callback received.
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $calls = array();

	public function set_up() {
		global $wpdb;
		parent::set_up();
		$this->log = new RunLog( $wpdb );
		// A real table, not the test suite's temporary one: SHOW TABLES (RunLog::table_exists())
		// lists temporary tables only on MariaDB 11.2+, so MySQL and older MariaDB missed it.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->runner = new SafeRunner( $this->log, new OwnerResolver() );
		$this->runner->add_to( new Rest( 'perfcron-test/v1' ) );
		$this->calls = array();
	}

	public function tear_down() {
		remove_all_actions( self::HOOK );
		remove_all_actions( 'wp_ajax_perfcron_run_now' );
		remove_all_actions( 'wp_ajax_nopriv_perfcron_run_now' );
		unset( $_POST['token'] );
		parent::tear_down();
		// After the rollback: DROP TABLE commits, which would keep the test's writes.
		$this->log->drop_table();
	}

	/**
	 * Post a token to the endpoint and decode its JSON answer.
	 *
	 * @param string $token Token.
	 * @return mixed
	 */
	private function post_token( string $token ) {
		$_POST['token'] = $token;
		try {
			$this->_handleAjax( 'perfcron_run_now' );
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e ); // wp_send_json() ends with wp_die(); this is the normal end.
		}
		return json_decode( $this->_last_response, true );
	}

	public function test_endpoint_runs_the_token_once_and_answers_json(): void {
		add_action(
			self::HOOK,
			function ( ...$args ) {
				$this->calls[] = $args;
			},
			10,
			2
		);
		$token = $this->runner->issue_token( self::HOOK, array( 'a', 1 ) );

		$reply = $this->post_token( $token );

		$this->assertIsArray( $reply );
		$this->assertSame( 'ok', $reply['status'] );
		$this->assertSame( 'run_now_loopback', $reply['context'] );
		$this->assertSame( array( array( 'a', 1 ) ), $this->calls );
		$this->assertSame( 'run_now_loopback', $this->log->recent( 1 )[0]['context'] );
	}

	/**
	 * F14: the row the loopback writes carries the counts of the hook's own requests. The test runs
	 * serve() on its own runner, which is what the endpoint calls: the plugin's runner, already
	 * registered on admin-ajax, would otherwise answer, and its listeners outlive this test.
	 */
	/**
	 * A stand-in answer for an outgoing request, so nothing leaves the test.
	 *
	 * @return array{response: array{code: int}, body: string, headers: array<string, string>}
	 */
	private function answer(): array {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => '',
			'headers'  => array(),
		);
	}

	public function test_loopback_row_carries_the_hooks_activity_counts(): void {
		add_action(
			self::HOOK,
			static function () {
				wp_remote_get( 'https://example.test/feed' );
			}
		);
		add_filter( 'pre_http_request', fn() => $this->answer() );
		$token = $this->runner->issue_token( self::HOOK, array() );

		$result = $this->runner->serve( $token );

		$row = $this->log->recent( 1 )[0];
		$this->assertSame( 'ok', $result['status'] );
		$this->assertSame( self::HOOK, $row['hook'] );
		$this->assertEquals( 1, $row['http_count'] );
		$this->assertEquals( 0, $row['http_failed'] );
		remove_all_filters( 'pre_http_request' );
	}

	public function test_output_from_the_hook_does_not_break_the_json_answer(): void {
		add_action(
			self::HOOK,
			static function () {
				echo 'Stray output from a plugin.';
			}
		);
		$token = $this->runner->issue_token( self::HOOK, array() );

		$reply = $this->post_token( $token );

		$this->assertIsArray( $reply, 'The answer must still be valid JSON.' );
		$this->assertSame( 'ok', $reply['status'] );
	}

	public function test_exception_over_the_loopback_is_reported_with_file_and_line(): void {
		add_action(
			self::HOOK,
			static function () {
				throw new \RuntimeException( 'boom over loopback' );
			}
		);
		$token = $this->runner->issue_token( self::HOOK, array() );

		$reply = $this->post_token( $token );

		$this->assertSame( 'failed', $reply['status'] );
		$this->assertMatchesRegularExpression( '/boom over loopback \(SafeRunnerLoopbackTest\.php:\d+\)/', $reply['error'] );
		$this->assertSame( 'failed', $this->log->recent( 1 )[0]['status'] );
	}

	/**
	 * #270: no callback in this request (core adds its update hooks only outside admin-ajax):
	 * fire nothing, log nothing, and let the caller decide.
	 */
	public function test_hook_with_no_callback_here_fires_nothing_and_logs_nothing(): void {
		$token = $this->runner->issue_token( 'perfcron_test_no_callback_here', array() );

		$reply = $this->post_token( $token );

		$this->assertSame( 0, did_action( 'perfcron_test_no_callback_here' ), 'Nothing is fired.' );
		$this->assertSame(
			array(
				'status'      => 'no_handler',
				'context'     => 'run_now_loopback',
				'duration_ms' => 0,
				'error'       => '',
			),
			$reply
		);
		$this->assertSame( array(), $this->log->recent( 5 ) );
		$this->assertSame( 'invalid', $this->runner->serve( $token )['status'], 'The token is still used up.' );
	}

	public function test_bad_token_runs_nothing(): void {
		add_action(
			self::HOOK,
			function () {
				$this->calls[] = array();
			}
		);

		$reply = $this->post_token( 'abc.def' );

		$this->assertSame( 'invalid', $reply['status'] );
		$this->assertSame( array(), $this->calls );
	}
}
