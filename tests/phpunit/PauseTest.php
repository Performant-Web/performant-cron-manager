<?php
/**
 * SPEC §12 PauseTest: a paused recurring event keeps its schedule and its callbacks don't run during cron.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\EventActions;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\TickRecorder;
use WP_UnitTestCase;

/**
 * Fires the hook the way wp-cron.php does (do_action_ref_array) with TickRecorder's bookends on it.
 */
class PauseTest extends WP_UnitTestCase {

	private const HOOK = 'perfcron_test_pause_hook';

	/**
	 * Run log.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Recorder under test (it owns the pause guard).
	 *
	 * @var TickRecorder
	 */
	private TickRecorder $recorder;

	/**
	 * Priority and args of each callback call.
	 *
	 * @var array<int, array{0: int, 1: array<int, mixed>}>
	 */
	private array $calls = array();

	public function set_up() {
		global $wpdb;
		parent::set_up();
		$this->log = new RunLog( $wpdb );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->calls = array();
		foreach ( array( 1, 10, 99 ) as $priority ) {
			add_action(
				self::HOOK,
				function ( ...$args ) use ( $priority ) {
					$this->calls[] = array( $priority, $args );
				},
				$priority,
				2
			);
		}
		wp_schedule_event( time() + 60, 'hourly', self::HOOK, array( 'a' ) );
		wp_schedule_event( time() + 60, 'hourly', self::HOOK, array( 'b' ) );
		$this->recorder = new TickRecorder( $this->log, new OwnerResolver() );
		$this->recorder->watch( array( self::HOOK ) );
		add_filter( 'wp_doing_cron', '__return_true' );
	}

	public function tear_down() {
		remove_filter( 'wp_doing_cron', '__return_true' );
		remove_all_actions( self::HOOK );
		wp_clear_scheduled_hook( self::HOOK, array( 'a' ) );
		wp_clear_scheduled_hook( self::HOOK, array( 'b' ) );
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * Pause the event with these args, as the REST route does.
	 *
	 * @param array<int, mixed> $args Args.
	 * @param bool              $paused Pause or resume.
	 */
	private function set_paused( array $args, bool $paused ): void {
		$actions = new EventActions( $this->log, new OwnerResolver() );
		$key     = wp_next_scheduled( self::HOOK, $args ) . ':' . self::HOOK . ':' . md5( serialize( $args ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$this->assertTrue( $actions->pause( $key, $paused, 'admin' ) );
	}

	/**
	 * Statuses of the cron rows written at shutdown.
	 *
	 * @return string[]
	 */
	private function cron_statuses(): array {
		$this->recorder->write( null );
		$rows = array_filter( $this->log->recent( 20 ), static fn( array $row ) => 'cron' === $row['context'] );
		return array_values( array_map( static fn( array $row ) => $row['status'], $rows ) );
	}

	public function test_paused_event_runs_no_callback_at_any_priority_and_logs_one_skip(): void {
		$this->set_paused( array( 'a' ), true );
		$cron = _get_cron_array();

		do_action_ref_array( self::HOOK, array( 'a' ) );

		$this->assertSame( array(), $this->calls );
		$this->assertSame( array( 'skipped' ), $this->cron_statuses() );
		$this->assertSame( $cron, _get_cron_array() );
	}

	public function test_unpaused_sibling_with_other_args_still_runs(): void {
		$this->set_paused( array( 'a' ), true );

		do_action_ref_array( self::HOOK, array( 'a' ) );
		do_action_ref_array( self::HOOK, array( 'b' ) );

		$this->assertSame( array( array( 1, array( 'b' ) ), array( 10, array( 'b' ) ), array( 99, array( 'b' ) ) ), $this->calls );
		$this->assertSame( array( 'ok', 'skipped' ), $this->cron_statuses() );
	}

	public function test_outside_cron_the_paused_hook_runs_normally(): void {
		$this->set_paused( array( 'a' ), true );
		remove_filter( 'wp_doing_cron', '__return_true' );

		do_action_ref_array( self::HOOK, array( 'a' ) );

		$this->assertCount( 3, $this->calls );
	}

	public function test_after_unpause_mid_request_the_next_run_executes(): void {
		$this->set_paused( array( 'a' ), true );
		do_action_ref_array( self::HOOK, array( 'a' ) );
		$this->set_paused( array( 'a' ), false );
		$cron = _get_cron_array();

		do_action_ref_array( self::HOOK, array( 'a' ) );

		$this->assertCount( 3, $this->calls );
		$this->assertSame( array( 'ok', 'skipped' ), $this->cron_statuses() );
		$this->assertSame( $cron, _get_cron_array() );
	}

	public function test_callbacks_are_back_after_a_skipped_run(): void {
		$this->set_paused( array( 'a' ), true );
		do_action_ref_array( self::HOOK, array( 'a' ) );

		$this->assertSame( 3, count( $GLOBALS['wp_filter'][ self::HOOK ]->callbacks[1] ) + count( $GLOBALS['wp_filter'][ self::HOOK ]->callbacks[10] ) + count( $GLOBALS['wp_filter'][ self::HOOK ]->callbacks[99] ) );
	}

	public function test_paused_status_shows_in_the_reader(): void {
		$this->set_paused( array( 'a' ), true );

		$paused = array_filter( ( new CronReader() )->events(), static fn( array $e ) => self::HOOK === $e['hook'] && $e['paused'] );

		$this->assertCount( 1, $paused );
		$this->assertSame( array( 'a' ), array_values( $paused )[0]['args'] );
	}
}
