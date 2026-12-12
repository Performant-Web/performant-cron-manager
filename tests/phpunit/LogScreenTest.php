<?php
/**
 * SPEC §8 F6, §9 (AdminScreens): the Log tab's markup and script data.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\LogScreen;
use WP_UnitTestCase;

/**
 * Covers the Tools → Cron Manager → Log tab.
 */
class LogScreenTest extends WP_UnitTestCase {

	/**
	 * Run log the screen reads hooks from.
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
		// A real table (see RunLogTest): SHOW TABLES misses temporary tables on MySQL and older MariaDB.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		$this->screen = new LogScreen( $this->log );
	}

	public function tear_down() {
		parent::tear_down();
		$this->log->drop_table();
	}

	public function test_screen_data_has_the_route_statuses_and_text(): void {
		$data = $this->screen->screen_data();

		$this->assertSame( '/performant-cron/v1/log', $data['path'] );
		$this->assertSame( 50, $data['perPage'] );
		$this->assertSame( 'Failed', $data['statuses']['failed'] );
		foreach ( array( 'loading', 'error', 'empty', 'noMatch', 'noError' ) as $key ) {
			$this->assertArrayHasKey( $key, $data['text'] );
		}
	}

	public function test_render_has_labelled_filters_table_and_live_region(): void {
		foreach ( array( 'perfcron_b_hook', 'perfcron_a_hook', 'perfcron_b_hook' ) as $hook ) {
			$this->log->record(
				array(
					'hook'       => $hook,
					'started_at' => gmdate( 'Y-m-d H:i:s' ),
					'status'     => 'ok',
				)
			);
		}

		ob_start();
		$this->screen->render();
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '/<label[^>]+for="perfcron-log-hook"/', $html );
		$this->assertMatchesRegularExpression( '/<label[^>]+for="perfcron-log-status"/', $html );
		$this->assertStringContainsString( 'value="failed"', $html );
		$this->assertMatchesRegularExpression( '/value="perfcron_a_hook".*value="perfcron_b_hook"/s', $html, 'Each logged hook once, sorted.' );
		$this->assertSame( 1, substr_count( $html, 'value="perfcron_b_hook"' ) );
		$this->assertStringContainsString( 'id="perfcron-log"', $html );
		$this->assertStringContainsString( 'aria-live="polite"', $html );
		foreach ( array( 'Time', 'Hook', 'Owner', 'Duration', 'Peak memory', 'Status', 'Error' ) as $column ) {
			$this->assertStringContainsString( '>' . $column . '</th>', $html );
		}
	}
}
