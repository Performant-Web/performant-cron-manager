<?php
/**
 * F6 tick recorder (SPEC §8 F6, §9 #5, §12 P7).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Cli\ErrorCapture;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\EventActions;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\TickRecorder;
use WP_UnitTestCase;

/**
 * Covers TickRecorder.
 */
class TickRecorderTest extends WP_UnitTestCase {

	/**
	 * The run log the recorder writes to.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Recorder under test.
	 *
	 * @var TickRecorder
	 */
	private TickRecorder $recorder;

	/**
	 * A fresh table and recorder for each test. Table DDL commits implicitly, so tear_down drops it.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->log = new RunLog( $wpdb );
		// A real table, not the test suite's temporary one: SHOW TABLES (RunLog::table_exists())
		// lists temporary tables only on MariaDB 11.2+, so MySQL and older MariaDB missed it.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->recorder = new TickRecorder( $this->log, new OwnerResolver() );
	}

	/**
	 * Remove the table, the option and the cron filter.
	 */
	public function tear_down() {
		remove_filter( 'wp_doing_cron', '__return_true' );
		remove_all_actions( 'wp_loaded' );
		parent::tear_down();
		// After the rollback: DROP TABLE commits, which would keep the test's writes.
		$this->log->drop_table();
	}

	/**
	 * Outside cron, nothing is written or registered (SPEC §6.4, P11).
	 */
	public function test_does_nothing_outside_cron(): void {
		delete_option( TickRecorder::LAST_TICK_OPTION );
		$this->recorder->hook();

		$this->assertFalse( get_option( TickRecorder::LAST_TICK_OPTION ) );
		$this->assertFalse( has_action( 'wp_loaded', array( $this->recorder, 'watch_due_hooks' ) ) );
	}

	/**
	 * In a cron request the tick time is stored, autoloaded, and the due hooks get watched.
	 */
	public function test_records_the_tick_in_a_cron_request(): void {
		global $wpdb;
		delete_option( TickRecorder::LAST_TICK_OPTION );
		add_filter( 'wp_doing_cron', '__return_true' );

		$this->recorder->hook();

		$this->assertEqualsWithDelta( time(), (int) get_option( TickRecorder::LAST_TICK_OPTION ), 2 );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", TickRecorder::LAST_TICK_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertContains( $autoload, array( 'yes', 'on', 'auto-on' ) );
		$this->assertSame( PHP_INT_MAX, has_action( 'wp_loaded', array( $this->recorder, 'watch_due_hooks' ) ) );
	}

	/**
	 * `wp cron event run --due-now` is a tick: the due hooks are logged with context cli, others aren't watched.
	 */
	public function test_cli_due_now_run_is_a_tick_logged_as_cli(): void {
		update_option( TickRecorder::LAST_TICK_OPTION, time() - DAY_IN_SECONDS );
		$ticks = did_action( 'perfcron_tick_recorded' );
		wp_schedule_single_event( time() - 60, 'perfcron_test_due' );
		wp_schedule_single_event( time() - 60, 'perfcron_test_due_two' );
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'perfcron_test_later' );

		$this->recorder->start_cli_run( array(), array( 'due-now' => true ) );
		do_action( 'perfcron_test_due' );
		do_action( 'perfcron_test_due_two' );
		$this->recorder->write( null );

		$this->assertEqualsWithDelta( time(), (int) get_option( TickRecorder::LAST_TICK_OPTION ), 2 );
		$this->assertSame( $ticks + 1, did_action( 'perfcron_tick_recorded' ), 'A CLI tick ends an outage like a cron request.' );
		$this->assertFalse( has_action( 'perfcron_test_later', array( $this->recorder, 'start' ) ) );
		$rows = $this->log->recent();
		$this->assertEqualsCanonicalizing( array( 'perfcron_test_due', 'perfcron_test_due_two' ), wp_list_pluck( $rows, 'hook' ) );
		$this->assertSame( array( 'cli', 'cli' ), wp_list_pluck( $rows, 'context' ) );
	}

	/**
	 * `--all` watches every scheduled hook, due or not, and is a tick; `--exclude` hooks are left alone.
	 */
	public function test_cli_all_run_watches_every_hook_but_the_excluded(): void {
		delete_option( TickRecorder::LAST_TICK_OPTION );
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'perfcron_test_later' );
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'perfcron_test_skipped' );

		$this->recorder->start_cli_run(
			array(),
			array(
				'all'     => true,
				'exclude' => 'perfcron_test_skipped',
			)
		);

		$this->assertSame( PHP_INT_MIN, has_action( 'perfcron_test_later', array( $this->recorder, 'start' ) ) );
		$this->assertFalse( has_action( 'perfcron_test_skipped', array( $this->recorder, 'start' ) ) );
		$this->assertNotFalse( get_option( TickRecorder::LAST_TICK_OPTION ) );
	}

	/**
	 * Running a named hook by hand logs it with context cli but is not a tick.
	 */
	public function test_cli_named_hook_run_is_logged_but_not_a_tick(): void {
		$old = time() - DAY_IN_SECONDS;
		update_option( TickRecorder::LAST_TICK_OPTION, $old );
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'perfcron_test_named' );

		$this->recorder->start_cli_run( array( 'perfcron_test_named' ), array() );
		do_action( 'perfcron_test_named' );
		$this->recorder->write( null );

		$this->assertSame( $old, (int) get_option( TickRecorder::LAST_TICK_OPTION ) );
		$rows = $this->log->recent();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'perfcron_test_named', $rows[0]['hook'] );
		$this->assertSame( 'cli', $rows[0]['context'] );
	}

	/**
	 * `--due-now` with named hooks runs (and watches) only those that are due, and is not a tick.
	 */
	public function test_cli_due_now_with_named_hooks_watches_only_those(): void {
		$old = time() - DAY_IN_SECONDS;
		update_option( TickRecorder::LAST_TICK_OPTION, $old );
		wp_schedule_single_event( time() - 60, 'perfcron_test_due' );
		wp_schedule_single_event( time() - 60, 'perfcron_test_due_two' );

		$this->recorder->start_cli_run( array( 'perfcron_test_due' ), array( 'due-now' => true ) );

		$this->assertSame( PHP_INT_MIN, has_action( 'perfcron_test_due', array( $this->recorder, 'start' ) ) );
		$this->assertFalse( has_action( 'perfcron_test_due_two', array( $this->recorder, 'start' ) ) );
		$this->assertSame( $old, (int) get_option( TickRecorder::LAST_TICK_OPTION ) );
	}

	/**
	 * A WP-CLI command inside a cron request is recorded once, as cron: the CLI hook does nothing.
	 */
	public function test_cli_run_inside_a_cron_request_is_not_recorded_twice(): void {
		add_filter( 'wp_doing_cron', '__return_true' );
		$this->recorder->hook();
		$ticks = did_action( 'perfcron_tick_recorded' );
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'perfcron_test_named' );

		$this->recorder->start_cli_run( array( 'perfcron_test_named' ), array( 'all' => true ) );

		$this->assertSame( $ticks, did_action( 'perfcron_tick_recorded' ) );
		$this->assertFalse( has_action( 'perfcron_test_named', array( $this->recorder, 'start' ) ) );
		$this->recorder->watch( array( 'perfcron_test_hook' ) );
		do_action( 'perfcron_test_hook' );
		$this->recorder->write( null );
		$this->assertSame( array( 'cron' ), wp_list_pluck( $this->log->recent(), 'context' ) );
	}

	/**
	 * `--network` (each site in turn) is not recorded.
	 */
	public function test_cli_network_run_is_not_recorded(): void {
		delete_option( TickRecorder::LAST_TICK_OPTION );
		wp_schedule_single_event( time() - 60, 'perfcron_test_due' );

		$this->recorder->start_cli_run(
			array(),
			array(
				'due-now' => true,
				'network' => true,
			)
		);

		$this->assertFalse( get_option( TickRecorder::LAST_TICK_OPTION ) );
		$this->assertFalse( has_action( 'perfcron_test_due', array( $this->recorder, 'start' ) ) );
	}

	/**
	 * A fatal error in a hook run through WP-CLI is attributed to that hook, as in a cron request.
	 */
	public function test_cli_fatal_is_attributed_to_the_running_hook(): void {
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'perfcron_test_fatal' );
		$recorder = $this->recorder;
		add_action(
			'perfcron_test_fatal',
			static function () use ( $recorder ) {
				$recorder->write(
					array(
						'type'    => E_ERROR,
						'message' => 'Uncaught Exception: nope',
						'file'    => '/var/www/wp-content/plugins/demo/demo.php',
						'line'    => 7,
					)
				);
			}
		);
		$this->recorder->start_cli_run( array( 'perfcron_test_fatal' ), array() );

		do_action( 'perfcron_test_fatal' );

		$rows = $this->log->recent();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'perfcron_test_fatal', $rows[0]['hook'] );
		$this->assertSame( 'failed', $rows[0]['status'] );
		$this->assertSame( 'cli', $rows[0]['context'] );
		$this->assertSame( 'Uncaught Exception: nope (demo.php:7)', $rows[0]['error'] );
	}

	/**
	 * Under WP-CLI a hook's \Exception is caught by WP-CLI, which calls WP_CLI::error() and exits: the
	 * recorder keeps that message, as WP-CLI prints it, and puts the previous logger back (#231).
	 */
	public function test_cli_exception_reported_by_wp_cli_is_logged_and_logger_restored(): void {
		$printed = $this->fake_logger();
		$logger  = $printed;
		$capture = new ErrorCapture(
			static function () use ( &$logger ) {
				return $logger;
			},
			static function ( $next ) use ( &$logger ): void {
				$logger = $next;
			}
		);
		add_action(
			'perfcron_test_throws',
			static function () use ( &$logger ) {
				// What WP_CLI::error() does with the exception WP-CLI caught: log it, then exit, so the
				// rows are written now (WP-CLI's fatal handler exits inside shutdown, before ours runs).
				$logger->error( 'RuntimeException: sync failed' );
			}
		);

		$this->recorder->start_cli_run( array( 'perfcron_test_throws' ), array(), $capture );
		$this->assertSame( $capture, $logger );
		$logger->info( 'Executing the cron event' );
		do_action( 'perfcron_test_throws' );

		$this->assertSame( $printed, $logger, 'The previous WP-CLI logger is back.' );
		$this->assertSame( array( 'info: Executing the cron event', 'RuntimeException: sync failed' ), $printed->errors, 'Every call reached it unchanged.' );
		$rows = $this->log->recent();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'failed', $rows[0]['status'] );
		$this->assertSame( 'RuntimeException: sync failed', $rows[0]['error'] );
	}

	/**
	 * A stand-in for WP-CLI's logger that keeps what it is asked to print.
	 */
	private function fake_logger(): object {
		return new class() {
			/**
			 * Lines printed.
			 *
			 * @var string[]
			 */
			public array $errors = array();

			/**
			 * Print an error.
			 *
			 * @param string $message Message.
			 */
			public function error( $message ): void {
				$this->errors[] = $message;
			}

			/**
			 * Print a line.
			 *
			 * @param string $message Message.
			 */
			public function info( $message ): void {
				$this->errors[] = 'info: ' . $message;
			}
		};
	}

	/**
	 * An error WP-CLI reports outside a running hook (a bad event name) is not kept, and a real exit
	 * still says the request ended; the logger is restored either way.
	 */
	public function test_cli_error_outside_a_hook_is_not_kept(): void {
		$inner    = $this->fake_logger();
		$logger   = $inner;
		$capture  = new ErrorCapture(
			static function () use ( &$logger ) {
				return $logger;
			},
			static function ( $next ) use ( &$logger ): void {
				$logger = $next;
			}
		);
		$recorder = $this->recorder;
		// The hook exits: shutdown writes the rows while it is still running.
		add_action( 'perfcron_test_exits', static fn() => $recorder->write( null ) );
		$this->recorder->start_cli_run( array( 'perfcron_test_exits' ), array(), $capture );
		$logger->error( 'Invalid cron event' );
		do_action( 'perfcron_test_exits' );

		$this->assertSame( $inner, $logger );
		$rows = $this->log->recent();
		$this->assertCount( 1, $rows );
		$this->assertStringStartsWith( 'The request ended before this hook finished', (string) $rows[0]['error'] );
		$this->assertNull( $capture->restore() );
	}

	/**
	 * A due hook is bookended; a hook that isn't due yet is left alone.
	 */
	public function test_watches_only_due_hooks(): void {
		wp_schedule_single_event( time() - 60, 'perfcron_test_due' );
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'perfcron_test_later' );

		$this->recorder->watch_due_hooks();

		$this->assertSame( PHP_INT_MIN, has_action( 'perfcron_test_due', array( $this->recorder, 'start' ) ) );
		$this->assertSame( PHP_INT_MAX, has_action( 'perfcron_test_due', array( $this->recorder, 'finish' ) ) );
		$this->assertFalse( has_action( 'perfcron_test_later', array( $this->recorder, 'start' ) ) );
	}

	/**
	 * A run is logged at shutdown with its hook, owner, duration, memory and context.
	 */
	public function test_logs_a_finished_hook(): void {
		add_action( 'perfcron_test_hook', static fn() => usleep( 20000 ) );
		$this->recorder->watch( array( 'perfcron_test_hook' ) );

		do_action( 'perfcron_test_hook' );
		$this->assertSame( array(), $this->log->recent(), 'Rows wait for shutdown (one batch per request).' );
		$this->recorder->write( null );

		$rows = $this->log->recent();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'perfcron_test_hook', $rows[0]['hook'] );
		$this->assertSame( 'ok', $rows[0]['status'] );
		$this->assertSame( 'cron', $rows[0]['context'] );
		$this->assertNull( $rows[0]['error'] );
		$this->assertNotSame( '', $rows[0]['owner'] );
		$this->assertSame( 16, strlen( $rows[0]['run_id'] ) );
		$this->assertGreaterThanOrEqual( 20, (int) $rows[0]['duration_ms'] );
		$this->assertGreaterThan( 0, (int) $rows[0]['peak_mem_kb'] );
	}

	/**
	 * A hook handled only by core is logged as core, not as this plugin (whose bookends sit on the hook too).
	 */
	public function test_a_core_only_hook_is_logged_as_core(): void {
		add_action( 'perfcron_test_core', '__return_null', 10, 0 );

		$this->assertSame( 'core', $this->owner_logged_for( 'perfcron_test_core' ) );
	}

	/**
	 * A hook nothing handles is logged as orphaned, although the recorder's own callbacks are on it.
	 */
	public function test_a_hook_nothing_handles_is_logged_orphaned(): void {
		$this->assertSame( 'orphaned', $this->owner_logged_for( 'perfcron_test_orphan' ) );
	}

	/**
	 * #232: a due hook nothing handles is logged as no_handler with the reason, and isn't a failure.
	 */
	public function test_a_hook_nothing_handles_logs_no_handler_not_a_failure(): void {
		$failed = did_action( 'perfcron_event_failed' );
		wp_schedule_single_event( time() - 60, 'perfcron_test_orphan' );
		add_filter( 'wp_doing_cron', '__return_true' );

		$this->recorder->watch_due_hooks();
		do_action( 'perfcron_test_orphan' );
		$this->recorder->write( null );

		$rows = $this->log->recent();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'no_handler', $rows[0]['status'] );
		$this->assertSame( 'Nothing handles this event: no plugin or theme added a callback.', $rows[0]['error'] );
		$this->assertSame( $failed, did_action( 'perfcron_event_failed' ), 'No handler is not a failure.' );
	}

	/**
	 * #232: a callback a plugin adds only during the cron request counts, whether before or after the bookends.
	 */
	public function test_a_callback_added_during_the_cron_request_logs_ok(): void {
		add_filter( 'wp_doing_cron', '__return_true' );
		add_action( 'perfcron_test_cron_only', '__return_null', 10, 0 );
		$this->recorder->watch( array( 'perfcron_test_cron_only', 'perfcron_test_late' ) );
		// Added after watch(), as by an earlier hook in the same tick.
		add_action( 'perfcron_test_late', '__return_null', 10, 0 );

		do_action( 'perfcron_test_cron_only' );
		do_action( 'perfcron_test_late' );
		$this->recorder->write( null );

		$this->assertSame( array( 'ok', 'ok' ), wp_list_pluck( $this->log->recent(), 'status' ) );
	}

	/**
	 * #232: a paused hook is still logged as skipped, even when nothing handles it.
	 */
	public function test_a_paused_hook_nothing_handles_still_logs_skipped(): void {
		add_filter( 'wp_doing_cron', '__return_true' );
		update_option( EventActions::PAUSED_OPTION, array( CronReader::pause_key( 'perfcron_test_paused_orphan', array() ) ) );

		$this->recorder->watch( array( 'perfcron_test_paused_orphan' ) );
		do_action_ref_array( 'perfcron_test_paused_orphan', array() ); // As wp-cron.php fires it: no arguments.
		$this->recorder->write( null );

		$rows = $this->log->recent();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'skipped', $rows[0]['status'] );
	}

	/**
	 * A hook handled by another plugin keeps that plugin's slug (Action Scheduler, as the test bootstrap loads it).
	 */
	public function test_a_hook_of_another_plugin_keeps_its_slug(): void {
		$this->assertTrue( class_exists( \ActionScheduler::class ), 'Action Scheduler is loaded by the test bootstrap.' );
		add_action( 'perfcron_test_other_plugin', array( \ActionScheduler::class, 'store' ), 10, 0 );
		$file     = (string) perfcron_accessible( new \ReflectionMethod( \ActionScheduler::class, 'store' ) )->getFileName();
		$expected = ( new OwnerResolver() )->owner_for_file( $file );

		$this->assertSame( 'plugin', $expected['type'] );
		$this->assertNotSame( 'performant-cron-manager', $expected['slug'] );
		$this->assertSame( $expected['slug'], $this->owner_logged_for( 'perfcron_test_other_plugin' ) );
	}

	/**
	 * Run a hook through the real watch(), do_action() and write() path and return the logged owner.
	 *
	 * @param string $hook Hook name.
	 */
	private function owner_logged_for( string $hook ): string {
		$this->recorder->watch( array( $hook ) );
		do_action( $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- every caller passes a perfcron_test_ hook.
		$this->recorder->write( null );

		$rows = $this->log->recent();
		$this->assertCount( 1, $rows );
		$this->assertSame( $hook, $rows[0]['hook'] );
		return (string) $rows[0]['owner'];
	}

	/**
	 * Nested due hooks are each logged once, with the same run id.
	 */
	public function test_logs_nested_hooks_once_each(): void {
		add_action( 'perfcron_test_outer', static fn() => do_action( 'perfcron_test_inner' ) );
		$this->recorder->watch( array( 'perfcron_test_outer', 'perfcron_test_inner' ) );

		do_action( 'perfcron_test_outer' );
		$this->recorder->write( null );

		$rows = $this->log->recent();
		$this->assertCount( 2, $rows );
		$this->assertEqualsCanonicalizing( array( 'perfcron_test_outer', 'perfcron_test_inner' ), wp_list_pluck( $rows, 'hook' ) );
		$this->assertSame( $rows[0]['run_id'], $rows[1]['run_id'] );
	}

	/**
	 * A fatal error during a hook is logged against that hook with file:line, and perfcron_event_failed fires.
	 */
	public function test_fatal_is_attributed_to_the_running_hook(): void {
		$failed = array();
		add_action(
			'perfcron_event_failed',
			static function ( $row ) use ( &$failed ) {
				$failed[] = $row;
			}
		);
		$recorder = $this->recorder;
		add_action(
			'perfcron_test_fatal',
			static function () use ( $recorder ) {
				// What the shutdown handler sees after a fatal inside this callback.
				$recorder->write(
					array(
						'type'    => E_ERROR,
						'message' => 'Allowed memory size exhausted',
						'file'    => '/var/www/wp-content/plugins/demo/demo.php',
						'line'    => 42,
					)
				);
			}
		);
		$this->recorder->watch( array( 'perfcron_test_fatal' ) );

		do_action( 'perfcron_test_fatal' );

		$rows = $this->log->recent();
		$this->assertCount( 1, $rows, 'The finish bookend after a fatal must not log a second row.' );
		$this->assertSame( 'failed', $rows[0]['status'] );
		$this->assertSame( 'Allowed memory size exhausted (demo.php:42)', $rows[0]['error'] );
		$this->assertCount( 1, $failed );
		$this->assertSame( 'perfcron_test_fatal', $failed[0]['hook'] );
	}

	/**
	 * SPEC §10: 20 hooks, the last ending in a fatal, give the same 20 rows (hook, status, error,
	 * context) as one record() each did, written in a single INSERT.
	 */
	public function test_twenty_hooks_with_a_fatal_are_logged_in_one_insert(): void {
		$recorder = $this->recorder;
		$hooks    = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$hooks[] = 'perfcron_test_many_' . $i;
			// Each has a handler, so the first 19 log ok rather than no_handler (#232).
			add_action( $hooks[ $i ], '__return_null', 10, 0 );
		}
		add_action(
			$hooks[19],
			static function () use ( $recorder ) {
				$recorder->write(
					array(
						'type'    => E_ERROR,
						'message' => "Call to undefined function it's_gone()",
						'file'    => '/var/www/wp-content/plugins/demo/demo.php',
						'line'    => 7,
					)
				);
			}
		);
		$this->recorder->watch( $hooks );

		$inserts = array();
		$count   = static function ( string $sql ) use ( &$inserts ): string {
			if ( str_starts_with( ltrim( $sql ), 'INSERT INTO' ) && str_contains( $sql, 'perfcron_log' ) ) {
				$inserts[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $count );
		foreach ( $hooks as $hook ) {
			do_action( $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- test hooks.
		}
		remove_filter( 'query', $count );

		$this->assertCount( 1, $inserts, 'The log write is a single INSERT.' );
		$expected = array();
		foreach ( $hooks as $i => $hook ) {
			$expected[ $hook ] = array(
				'hook'    => $hook,
				'status'  => 19 === $i ? 'failed' : 'ok',
				'error'   => 19 === $i ? "Call to undefined function it's_gone() (demo.php:7)" : null,
				'context' => 'cron',
			);
		}
		$logged = array();
		foreach ( $this->log->recent( 100 ) as $row ) {
			$logged[ $row['hook'] ] = array_intersect_key( $row, array_flip( array( 'hook', 'status', 'error', 'context' ) ) );
		}
		ksort( $expected );
		ksort( $logged );
		$this->assertSame( $expected, $logged );
	}

	/**
	 * A hook that exits without a fatal is still logged, as failed, with a plain reason.
	 */
	public function test_unfinished_hook_without_a_fatal_is_logged(): void {
		$recorder = $this->recorder;
		$warning  = array(
			'type'    => E_WARNING,
			'message' => 'x',
			'file'    => 'x.php',
			'line'    => 1,
		);
		add_action( 'perfcron_test_exit', static fn() => $recorder->write( $warning ) );
		$this->recorder->watch( array( 'perfcron_test_exit' ) );

		do_action( 'perfcron_test_exit' );

		$rows = $this->log->recent();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'failed', $rows[0]['status'] );
		$this->assertStringContainsString( 'ended before this hook finished', (string) $rows[0]['error'] );
	}

	/**
	 * #172: WP Crontrol pauses a hook by calling remove_all_actions() on it as it starts, which takes our
	 * closing bookend too. That run is logged once, as skipped, not as a run that was cut short; the
	 * next hook in the same request is still logged as usual.
	 */
	public function test_a_hook_emptied_while_it_runs_is_logged_as_skipped(): void {
		$ran = false;
		add_action( 'perfcron_test_emptied', static fn() => remove_all_actions( 'perfcron_test_emptied' ), -99999, 0 );
		add_action(
			'perfcron_test_emptied',
			static function () use ( &$ran ) {
				$ran = true;
			}
		);
		add_action( 'perfcron_test_after', '__return_null', 10, 0 );
		$this->recorder->watch( array( 'perfcron_test_emptied', 'perfcron_test_after' ) );

		do_action( 'perfcron_test_emptied' );
		do_action( 'perfcron_test_after' );
		$this->recorder->write( null );

		$this->assertFalse( $ran );
		$logged = array();
		foreach ( $this->log->recent() as $row ) {
			$logged[ $row['hook'] ] = $row;
		}
		$this->assertCount( 2, $logged );
		$this->assertSame( 'skipped', $logged['perfcron_test_emptied']['status'] );
		$this->assertStringContainsString( 'WP Crontrol', (string) $logged['perfcron_test_emptied']['error'] );
		$this->assertSame( 'ok', $logged['perfcron_test_after']['status'] );
	}

	/**
	 * The same when the emptied hook is the last one of the request: found at shutdown.
	 */
	public function test_a_last_hook_emptied_while_it_runs_is_logged_as_skipped_at_shutdown(): void {
		add_action( 'perfcron_test_emptied', static fn() => remove_all_actions( 'perfcron_test_emptied' ), -99999, 0 );
		$this->recorder->watch( array( 'perfcron_test_emptied' ) );

		do_action( 'perfcron_test_emptied' );
		$this->recorder->write( null );

		$rows = $this->log->recent();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'skipped', $rows[0]['status'] );
	}

	/**
	 * Retention runs in the same cron request (SPEC §6.5, F6).
	 */
	public function test_prunes_old_rows_after_writing(): void {
		$this->log->record(
			array(
				'hook'       => 'perfcron_test_old',
				'started_at' => gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS ),
				'status'     => 'ok',
				'context'    => 'cron',
			)
		);
		$this->recorder->watch( array( 'perfcron_test_hook' ) );

		do_action( 'perfcron_test_hook' );
		$this->recorder->write( null );

		$this->assertSame( array( 'perfcron_test_hook' ), wp_list_pluck( $this->log->recent(), 'hook' ) );
	}

	/**
	 * With the table missing, hooks still run and nothing throws (F6, SPEC §6.7).
	 */
	public function test_missing_table_does_not_affect_cron(): void {
		$this->log->drop_table();
		$ran = false;
		add_action(
			'perfcron_test_hook',
			static function () use ( &$ran ) {
				$ran = true;
			}
		);
		$this->recorder->watch( array( 'perfcron_test_hook' ) );

		do_action( 'perfcron_test_hook' );
		$this->recorder->write( null );

		$this->assertTrue( $ran );
		$this->assertFalse( $this->log->table_exists() );
	}

	/**
	 * A missing or old table is created again in the next cron request (P7).
	 */
	public function test_cron_request_repairs_a_missing_table(): void {
		$this->log->drop_table();

		$this->recorder->maybe_upgrade_table();

		$this->assertTrue( $this->log->table_exists() );
		$this->assertSame( PERFCRON_DB_VERSION, get_option( 'perfcron_db_version' ) );
	}
}
