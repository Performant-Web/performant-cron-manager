<?php
/**
 * SPEC §8 F6, §9 (AdminScreens): the Log screen's markup and the data its script gets.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\LogScreen;
use WP_UnitTestCase;

/**
 * Covers Tools → Cron Manager → Log.
 */
class LogScreenTest extends WP_UnitTestCase {

	/**
	 * Run log behind the screen.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Screen under test.
	 *
	 * @var LogScreen
	 */
	private LogScreen $screen;

	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->log = new RunLog( $wpdb );
		// A real table, as in RunLogTest: SHOW TABLES misses temporary tables on MySQL and older MariaDB.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->screen = new LogScreen( $this->log );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		parent::tear_down();
		// After the rollback: DROP TABLE commits, which would keep the test's writes.
		$this->log->drop_table();
	}

	/**
	 * The screen's HTML.
	 */
	private function html(): string {
		ob_start();
		$this->screen->render();
		return (string) ob_get_clean();
	}

	public function test_render_has_labelled_filters_table_live_region_and_pager(): void {
		$html = $this->html();

		$this->assertStringContainsString( '<h2', $html );
		$this->assertMatchesRegularExpression( '/<label[^>]+for="perfcron-log-hook"/', $html );
		$this->assertMatchesRegularExpression( '/<label[^>]+for="perfcron-log-status"/', $html );
		$this->assertStringContainsString( 'value="failed"', $html );
		$this->assertStringContainsString( 'id="perfcron-log"', $html );
		$this->assertMatchesRegularExpression( '/id="perfcron-log-state"[^>]+role="status"[^>]+aria-live="polite"/', $html );
		$this->assertMatchesRegularExpression( '/<nav[^>]+id="perfcron-log-pager"[^>]+aria-label="Log pages"/', $html );
		foreach ( array( 'Started', 'Hook', 'Owner', 'Duration', 'Peak memory', 'Status', 'Error' ) as $column ) {
			$this->assertStringContainsString( '>' . $column . '</th>', $html );
		}
	}

	public function test_hook_filter_lists_logged_hooks_once_each(): void {
		foreach ( array( 'b_hook', 'a_hook', 'b_hook' ) as $hook ) {
			$this->log->record(
				array(
					'hook'       => $hook,
					'started_at' => gmdate( 'Y-m-d H:i:s' ),
					'status'     => 'ok',
				)
			);
		}
		$html = $this->html();
		$this->assertSame( 1, substr_count( $html, '<option value="b_hook">' ) );
		$this->assertLessThan( strpos( $html, 'value="b_hook"' ), strpos( $html, 'value="a_hook"' ), 'Sorted by name.' );
	}

	public function test_screen_data_has_route_statuses_and_text(): void {
		$data = $this->screen->screen_data();

		$this->assertSame( '/performant-cron/v1/log', $data['path'] );
		$this->assertSame( 50, $data['perPage'] );
		$this->assertSame( array( 'ok', 'failed', 'skipped' ), array_keys( $data['statuses'] ) );
		foreach ( array( 'loading', 'error', 'retry', 'empty', 'noMatch', 'ms', 'seconds', 'megabytes', 'noError' ) as $key ) {
			$this->assertArrayHasKey( $key, $data['text'] );
		}
	}

	public function test_render_refuses_without_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->html() );
	}
}
