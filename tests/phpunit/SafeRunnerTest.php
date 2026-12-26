<?php
/**
 * F3 safe Run now (SPEC §8 F3, §12 P1).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\SafeRunner;
use Performant\CronManager\TickRecorder;
use WP_UnitTestCase;

/**
 * Covers SafeRunner: schedule untouched, loopback path, inline fallback, failures.
 */
class SafeRunnerTest extends WP_UnitTestCase {

	private const HOOK = 'perfcron_test_hook';

	/**
	 * Arguments the test callback received, one entry per run.
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $calls = array();

	/**
	 * Run log under test.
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

	public function set_up() {
		global $wpdb;
		parent::set_up();
		$this->calls = array();
		$this->log   = new RunLog( $wpdb );
		// A real table, not the test suite's temporary one: SHOW TABLES (RunLog::table_exists())
		// lists temporary tables only on MariaDB 11.2+, so MySQL and older MariaDB missed it.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->runner = new SafeRunner( $this->log, new OwnerResolver() );
		add_action(
			self::HOOK,
			function ( ...$args ) {
				$this->calls[] = $args;
			},
			10,
			3
		);
	}

	public function tear_down() {
		remove_all_actions( self::HOOK );
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
		// After the rollback: DROP TABLE commits, which would keep the test's writes.
		$this->log->drop_table();
	}

	/**
	 * Make the loopback "work": the HTTP request is served by the runner's own handler, as the real endpoint would.
	 */
	private function serve_loopback(): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( false === strpos( $url, 'admin-ajax.php' ) ) {
					return $pre;
				}
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode( $this->runner->serve( (string) $args['body']['token'] ) ),
					'headers'  => array(),
				);
			},
			10,
			3
		);
	}

	/**
	 * Make the loopback fail, as it does behind a firewall or HTTP auth.
	 */
	private function block_loopback(): void {
		add_filter( 'pre_http_request', fn() => new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) );
	}

	public function test_run_now_keeps_schedule(): void {
		$next = time() + 3600;
		wp_schedule_event( $next, 'hourly', self::HOOK, array( 'a', 2 ) );
		$before = _get_cron_array();
		$this->serve_loopback();

		$result = $this->runner->run( self::HOOK, array( 'a', 2 ) );

		$this->assertSame( 'ok', $result['status'] );
		$this->assertSame( array( array( 'a', 2 ) ), $this->calls );
		$this->assertSame( $next, wp_next_scheduled( self::HOOK, array( 'a', 2 ) ) );
		$this->assertSame( $before, _get_cron_array(), 'The cron array must be untouched, with no duplicate event.' );
	}

	public function test_loopback_path_is_logged(): void {
		$this->serve_loopback();
		$result = $this->runner->run( self::HOOK, array() );
		$this->assertSame( 'run_now_loopback', $result['context'] );
		$rows = $this->log->recent( 5 );
		$this->assertCount( 1, $rows );
		$this->assertSame( self::HOOK, $rows[0]['hook'] );
		$this->assertSame( 'run_now_loopback', $rows[0]['context'] );
		$this->assertSame( 'ok', $rows[0]['status'] );
	}

	/**
	 * #230: Run now rows carry the owner as cron rows do. This test's callback lives in this
	 * plugin's folder, so it is a fixture plugin hook whose slug is the folder name.
	 */
	public function test_run_now_records_the_plugin_slug_as_owner(): void {
		$expected = ( new OwnerResolver() )->owner_for_file( __FILE__ );
		$this->assertSame( 'plugin', $expected['type'] );

		$this->serve_loopback();
		$this->runner->run( self::HOOK, array() );
		remove_all_filters( 'pre_http_request' );
		$this->block_loopback();
		$this->runner->run( self::HOOK, array() );

		$rows = $this->log->recent( 5 );
		$this->assertCount( 2, $rows );
		$this->assertSame( array( $expected['slug'], $expected['slug'] ), array_column( $rows, 'owner' ) );
		$this->assertEqualsCanonicalizing( array( 'run_now_loopback', 'run_now_inline' ), array_column( $rows, 'context' ) );
	}

	public function test_run_now_of_a_hook_nothing_handles_records_orphaned(): void {
		$this->block_loopback();
		$this->runner->run( 'perfcron_test_nobody_handles_this', array() );
		$this->assertSame( 'orphaned', $this->log->recent( 1 )[0]['owner'] );
	}

	public function test_blocked_loopback_runs_inline(): void {
		$next = time() + 600;
		wp_schedule_single_event( $next, self::HOOK, array( 'x' ) );
		$before = _get_cron_array();
		$this->block_loopback();

		$result = $this->runner->run( self::HOOK, array( 'x' ) );

		$this->assertSame( 'ok', $result['status'] );
		$this->assertSame( 'run_now_inline', $result['context'] );
		$this->assertSame( array( array( 'x' ) ), $this->calls );
		$this->assertSame( $before, _get_cron_array() );
		$this->assertSame( 'run_now_inline', $this->log->recent( 1 )[0]['context'] );
	}

	public function test_exception_is_reported_not_thrown(): void {
		add_action(
			self::HOOK,
			static function () {
				throw new \RuntimeException( 'boom' );
			}
		);
		$this->block_loopback();

		$result = $this->runner->run( self::HOOK, array() );

		$this->assertSame( 'failed', $result['status'] );
		$this->assertStringContainsString( 'boom', $result['error'] );
		$this->assertMatchesRegularExpression( '/SafeRunnerTest\.php:\d+/', $result['error'] );
		$row = $this->log->recent( 1 )[0];
		$this->assertSame( 'failed', $row['status'] );
		$this->assertStringContainsString( 'boom', $row['error'] );
	}

	/**
	 * The same throwing hook stores the same first line from Run now as from cron, where PHP's
	 * "Uncaught …" fatal reaches the shutdown handler (#231).
	 */
	public function test_run_now_and_cron_log_an_exception_alike(): void {
		add_action(
			self::HOOK,
			static function () {
				throw new \RuntimeException( 'boom' );
			}
		);
		$this->block_loopback();
		$this->runner->run( self::HOOK, array() );
		$run_now = (string) $this->log->recent( 1 )[0]['error'];

		$recorder = new TickRecorder( $this->log, new OwnerResolver() );
		$recorder->watch( array( self::HOOK ) );
		try {
			do_action( self::HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The test hook, perfcron_test_hook.
		} catch ( \RuntimeException $e ) {
			$recorder->write(
				array(
					'type'    => E_ERROR,
					'message' => 'Uncaught ' . $e . "\n  thrown",
					'file'    => $e->getFile(),
					'line'    => $e->getLine(),
				)
			);
		}
		$cron = (string) $this->log->recent( 1 )[0]['error'];

		$this->assertMatchesRegularExpression( '/^RuntimeException: boom \(SafeRunnerTest\.php:\d+\)$/', strtok( $run_now, "\n" ) );
		$this->assertSame( strtok( $run_now, "\n" ), strtok( $cron, "\n" ) );
		$this->assertStringContainsString( "\nStack trace:\n", $run_now );
	}

	public function test_token_is_one_time_and_signed(): void {
		$this->serve_loopback();
		$token = $this->runner->issue_token( self::HOOK, array() );
		$this->assertSame( 'ok', $this->runner->serve( $token )['status'] );
		$this->assertSame( 'invalid', $this->runner->serve( $token )['status'], 'A token works once.' );
		$this->assertSame( 'invalid', $this->runner->serve( 'abc.def' )['status'] );
		$this->assertCount( 1, $this->calls );
	}

	/**
	 * #232: Run now of a hook nothing handles says so, in the answer and the log, and isn't a failure.
	 */
	public function test_run_now_of_an_orphaned_hook_is_no_handler(): void {
		$this->serve_loopback();

		$result = $this->runner->run( 'perfcron_test_orphan_run', array() );

		$this->assertSame( 'no_handler', $result['status'] );
		$this->assertSame( 'Nothing handles this event: no plugin or theme added a callback.', $result['error'] );
		$row = $this->log->recent( 1 )[0];
		$this->assertSame( 'perfcron_test_orphan_run', $row['hook'] );
		$this->assertSame( 'no_handler', $row['status'] );
		$this->assertSame( $result['error'], $row['error'] );
		$this->assertSame( array( 0, 0, 0, 0, 0 ), $this->activity_of( $row ) );
	}

	/**
	 * The row's five activity counts, as integers.
	 *
	 * @param array<string, mixed> $row Log row.
	 * @return array<int, int>
	 */
	private function activity_of( array $row ): array {
		return array_map( fn( $key ) => (int) $row[ $key ], array( 'http_count', 'http_failed', 'mail_count', 'mail_failed', 'query_count' ) );
	}

	/**
	 * F14 part 3: an inline Run now stores the hook's own HTTP requests, emails and queries,
	 * not the queries this request made before it.
	 */
	public function test_inline_run_now_stores_the_hooks_activity(): void {
		global $wpdb;
		add_filter(
			'pre_http_request',
			fn( $pre, $args, $url ) => false === strpos( $url, 'perfcron-activity' )
				? new \WP_Error( 'http_request_failed', 'loopback blocked' )
				: array(
					'response' => array( 'code' => 200 ),
					'body'     => '',
					'headers'  => array(),
				),
			10,
			3
		);
		$hook    = 'perfcron_test_activity_hook';
		$queries = 0;
		add_action(
			$hook,
			function () use ( $wpdb, &$queries ) {
				$before = $wpdb->num_queries;
				wp_remote_get( 'http://example.test/perfcron-activity' );
				wp_mail( 'a@example.test', 'Hi', 'Body' );
				get_option( 'perfcron_activity_probe_a' );
				get_option( 'perfcron_activity_probe_b' );
				$queries = $wpdb->num_queries - $before;
			}
		);
		for ( $i = 0; $i < 5; $i++ ) {
			$wpdb->query( 'SELECT 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		$result = $this->runner->run( $hook, array() );

		$this->assertSame( 'run_now_inline', $result['context'] );
		$this->assertGreaterThanOrEqual( 2, $queries );
		$this->assertSame( array( 1, 0, 1, 0, $queries ), $this->activity_of( $this->log->recent( 1 )[0] ), 'Only the hook\'s own work, not the 5 queries made before it.' );
		remove_all_actions( $hook );
	}

	/**
	 * The loopback answers as it does when admin-ajax has no callback for the hook (#270).
	 */
	private function loopback_has_no_handler(): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args ) {
				// The loopback redeemed the token; it can't call serve() here, where the hook has a callback.
				delete_transient( 'perfcron_run_' . strtok( (string) $args['body']['token'], '.' ) );
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode(
						array(
							'status'      => 'no_handler',
							'context'     => 'run_now_loopback',
							'duration_ms' => 0,
							'error'       => '',
						)
					),
					'headers'  => array(),
				);
			},
			10,
			2
		);
	}

	/**
	 * #270: the background request has no callback (core's update hooks in admin-ajax), this one does.
	 */
	public function test_hook_handled_only_here_runs_inline_once(): void {
		$next = time() + 3600;
		wp_schedule_event( $next, 'hourly', self::HOOK, array( 'u' ) );
		$before = _get_cron_array();
		$this->loopback_has_no_handler();

		$result = $this->runner->run( self::HOOK, array( 'u' ) );

		$this->assertSame( 'ok', $result['status'] );
		$this->assertSame( 'run_now_inline', $result['context'] );
		$this->assertSame( "Ran directly because WordPress doesn't load this event's handler in a background request.", $result['message'] );
		$this->assertSame( array( array( 'u' ) ), $this->calls, 'The hook runs once, here.' );
		$rows = $this->log->recent( 5 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'run_now_inline', $rows[0]['context'] );
		$this->assertSame( 'ok', $rows[0]['status'] );
		$this->assertSame( $next, wp_next_scheduled( self::HOOK, array( 'u' ) ) );
		$this->assertSame( $before, _get_cron_array() );
	}

	public function test_hook_handled_nowhere_logs_one_no_handler_row(): void {
		$this->loopback_has_no_handler();

		$result = $this->runner->run( 'perfcron_test_handled_nowhere', array() );

		$this->assertSame( 'no_handler', $result['status'] );
		$this->assertSame( 'run_now_loopback', $result['context'] );
		$this->assertSame( 'Nothing handles this event: no plugin or theme added a callback.', $result['error'] );
		$rows = $this->log->recent( 5 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'perfcron_test_handled_nowhere', $rows[0]['hook'] );
		$this->assertSame( 'run_now_loopback', $rows[0]['context'] );
		$this->assertSame( 'no_handler', $rows[0]['status'] );
	}

	public function test_consumed_token_with_no_response_does_not_run_twice(): void {
		// The loopback started the hook (token consumed) but the response never came back.
		add_filter(
			'pre_http_request',
			function ( $pre, $args ) {
				$this->runner->serve( (string) $args['body']['token'] );
				return new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
			},
			10,
			2
		);
		$result = $this->runner->run( self::HOOK, array() );
		$this->assertSame( 'unknown', $result['status'] );
		$this->assertCount( 1, $this->calls, 'The hook must not run a second time inline.' );
	}
}
