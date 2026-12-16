<?php
/**
 * SPEC §3 P5, §8 F4 (#186): a diagnosis check that names low traffic as the cause.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests\Diagnosis;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Diagnosis\ServerCron;
use Performant\CronManager\Diagnosis\TrafficCheck;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Diagnosis\TrafficCheck.
 */
class TrafficCheckTest extends WP_UnitTestCase {

	/**
	 * Run log the check reads.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Now, fixed for the test.
	 *
	 * @var int
	 */
	private int $now;

	/**
	 * A real table, as in RunLogTest (SHOW TABLES misses temporary tables on MySQL).
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->now = time();
		$this->log = new RunLog( $wpdb );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
	}

	/**
	 * Drop the table after the rollback.
	 */
	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * Record one cron tick every $gap seconds over the last 24 hours, newest $gap / 2 ago.
	 *
	 * @param int    $gap     Seconds between ticks.
	 * @param string $context Context of the rows.
	 */
	private function ticks_every( int $gap, string $context = 'cron' ): void {
		$rows = array();
		for ( $ago = intdiv( $gap, 2 ); $ago < DAY_IN_SECONDS; $ago += $gap ) {
			$rows[] = $this->tick( $ago, bin2hex( random_bytes( 8 ) ), $context );
		}
		$this->log->record_many( $rows );
	}

	/**
	 * One run-log row.
	 *
	 * @param int    $ago     Seconds before now.
	 * @param string $run_id  Run id.
	 * @param string $context Context.
	 * @return array<string, mixed>
	 */
	private function tick( int $ago, string $run_id, string $context = 'cron' ): array {
		return array(
			'run_id'     => $run_id,
			'hook'       => 'my_hook',
			'started_at' => gmdate( 'Y-m-d H:i:s', $this->now - $ago ),
			'status'     => 'ok',
			'context'    => $context,
		);
	}

	/**
	 * Run the check.
	 *
	 * @param bool $disabled DISABLE_WP_CRON.
	 * @return array<string, mixed>
	 */
	private function run_check( bool $disabled = false ): array {
		return ( new TrafficCheck( $disabled, $this->log, $this->now ) )->run()->to_array();
	}

	public function test_ticks_every_five_minutes_pass(): void {
		$this->ticks_every( 5 * MINUTE_IN_SECONDS );
		$result = $this->run_check();

		$this->assertSame( 'traffic', $result['id'] );
		$this->assertSame( 'pass', $result['status'] );
		$this->assertSame( 5 * MINUTE_IN_SECONDS, $result['details']['median_gap_seconds'] );
		$this->assertSame( 288, $result['details']['ticks'] );
	}

	public function test_ticks_every_60_to_65_minutes_pass(): void {
		$rows = array();
		$ago  = 30;
		for ( $i = 0; $ago < DAY_IN_SECONDS; $i++ ) {
			$rows[] = $this->tick( $ago, sprintf( '%016d', $i ) );
			$ago   += ( 0 === $i % 2 ? 60 : 65 ) * MINUTE_IN_SECONDS;
		}
		$this->log->record_many( $rows );

		$this->assertSame( 'pass', $this->run_check()['status'] );
	}

	public function test_ticks_every_three_hours_warn_with_the_gap_and_the_server_cron_line(): void {
		$this->ticks_every( 3 * HOUR_IN_SECONDS );
		$result = $this->run_check();

		$this->assertSame( 'warn', $result['status'] );
		$this->assertStringContainsString( 'about every 3 hours', $result['cause'] );
		$this->assertSame( ServerCron::line(), $result['command'] );
		$this->assertStringNotContainsString( 'wget', $result['fix'] );
		$this->assertStringEndsWith( ':', $result['fix'] );
		$this->assertSame( 8, $result['details']['ticks'] );
		$this->assertSame( 3 * HOUR_IN_SECONDS, $result['details']['median_gap_seconds'] );
	}

	public function test_fewer_than_three_ticks_pass_with_not_enough_history(): void {
		$this->log->record_many( array( $this->tick( 10 * HOUR_IN_SECONDS, 'aaaaaaaaaaaaaaaa' ), $this->tick( 60, 'bbbbbbbbbbbbbbbb' ) ) );
		$result = $this->run_check();

		$this->assertSame( 'pass', $result['status'] );
		$this->assertSame( 'not_enough_history', $result['details']['reason'] );
		$this->assertSame( 2, $result['details']['ticks'] );
	}

	public function test_disable_wp_cron_passes_whatever_the_gaps(): void {
		$this->ticks_every( 3 * HOUR_IN_SECONDS );
		$this->assertSame( 'pass', $this->run_check( true )['status'] );
	}

	public function test_alternate_wp_cron_does_not_skip_the_check(): void {
		// ALTERNATE_WP_CRON is not an input: visits still start cron, by redirect (core's spawn_cron()).
		$this->ticks_every( 3 * HOUR_IN_SECONDS );
		$this->assertSame( 'warn', $this->run_check()['status'] );
	}

	public function test_cli_admin_and_run_now_rows_are_not_ticks(): void {
		foreach ( array( 'cli', 'admin', 'run_now', 'run_now_inline' ) as $context ) {
			$this->ticks_every( 5 * MINUTE_IN_SECONDS, $context );
		}
		$this->ticks_every( 3 * HOUR_IN_SECONDS );

		$result = $this->run_check();
		$this->assertSame( 'warn', $result['status'] );
		$this->assertSame( 8, $result['details']['ticks'] );
	}

	public function test_rows_sharing_a_run_id_count_once(): void {
		$rows = array();
		foreach ( array( 1, 4, 7, 10 ) as $hours ) {
			$id = sprintf( '%016d', $hours );
			array_push( $rows, $this->tick( $hours * HOUR_IN_SECONDS, $id ), $this->tick( $hours * HOUR_IN_SECONDS - 5, $id ), $this->tick( $hours * HOUR_IN_SECONDS - 9, $id ) );
		}
		$this->log->record_many( $rows );

		$result = $this->run_check();
		$this->assertSame( 4, $result['details']['ticks'] );
		$this->assertSame( 3 * HOUR_IN_SECONDS, $result['details']['median_gap_seconds'] );
		$this->assertSame( 'warn', $result['status'] );
	}

	public function test_missing_table_warns_without_a_php_warning(): void {
		$this->log->drop_table();
		$result = $this->run_check();

		$this->assertSame( 'warn', $result['status'] );
		$this->assertStringContainsString( 'Run log unavailable: table missing', $result['cause'] );
		$this->assertStringContainsString( 'Repair', $result['fix'] );
	}

	public function test_one_query_and_no_http_request(): void {
		global $wpdb;
		$this->ticks_every( 3 * HOUR_IN_SECONDS );
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$requests ) {
				++$requests;
				return new WP_Error( 'blocked', 'No HTTP in this test.' );
			}
		);

		$before = $wpdb->num_queries;
		$this->run_check();

		$this->assertSame( 1, $wpdb->num_queries - $before );
		$this->assertSame( 0, $requests );
	}
}
