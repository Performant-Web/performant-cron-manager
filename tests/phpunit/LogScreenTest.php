<?php
/**
 * SPEC §8 F6, §9 (AdminScreens): the Log tab under Tools → Cron Manager.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals.

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\LogScreen;
use WP_UnitTestCase;

/**
 * Covers the Log tab's markup and script data.
 */
class LogScreenTest extends WP_UnitTestCase {

	/**
	 * Run log the screen reads its hook choices from.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->log = new RunLog( $wpdb );
		// A real table, as in RunLogTest: SHOW TABLES misses the suite's temporary tables before MariaDB 11.2.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		parent::tear_down();
		$this->log->drop_table();
		$this->log->create_table();
	}

	/**
	 * The tab's HTML.
	 */
	private function render(): string {
		ob_start();
		( new LogScreen( $this->log ) )->render();
		return (string) ob_get_clean();
	}

	public function test_hook_filter_offers_the_logged_hooks(): void {
		foreach ( array( 'zeta_hook', 'alpha_hook', 'zeta_hook' ) as $hook ) {
			$this->log->record(
				array(
					'hook'       => $hook,
					'started_at' => gmdate( 'Y-m-d H:i:s' ),
					'status'     => 'ok',
				)
			);
		}

		$html = $this->render();

		$this->assertMatchesRegularExpression( '/<label[^>]+for="perfcron-log-hook"/', $html );
		$this->assertMatchesRegularExpression( '/<select id="perfcron-log-hook" name="hook">.*value="alpha_hook".*value="zeta_hook".*<\/select>/s', $html );
		$this->assertSame( 1, substr_count( $html, 'value="zeta_hook"' ) );
	}

	public function test_activity_is_the_last_column_after_error(): void {
		$this->assertMatchesRegularExpression( '/Error<\/th>\s*<th scope="col">Activity<\/th>\s*<\/tr>/', $this->render() );
	}

	public function test_has_status_filter_table_live_region_and_pager(): void {
		$html = $this->render();

		$this->assertMatchesRegularExpression( '/<label[^>]+for="perfcron-log-status"/', $html );
		foreach ( array( 'ok', 'failed', 'skipped' ) as $status ) {
			$this->assertStringContainsString( 'value="' . $status . '"', $html );
		}
		$this->assertStringContainsString( 'id="perfcron-log"', $html );
		$this->assertMatchesRegularExpression( '/id="perfcron-log-state"[^>]+role="status"[^>]+aria-live="polite"/', $html );
		$this->assertStringContainsString( 'id="perfcron-log-pager"', $html );
		foreach ( array( 'Started', 'Hook', 'Owner', 'Duration', 'Peak memory', 'Status', 'Error' ) as $column ) {
			$this->assertStringContainsString( '>' . $column . '</th>', $html );
		}
	}

	public function test_refuses_without_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->render() );
	}

	public function test_screen_data_has_route_labels_and_states(): void {
		$data = ( new LogScreen( $this->log ) )->screen_data();

		$this->assertSame( '/performant-cron/v1/log', $data['path'] );
		$this->assertSame( 'Failed', $data['statuses']['failed'] );
		$this->assertSame( 'Skipped (paused)', $data['statuses']['skipped'] );
		$this->assertSame( 'No handler', $data['statuses']['no_handler'] );
		foreach ( array( 'loading', 'error', 'unavailable', 'empty', 'noMatch', 'notRecorded' ) as $key ) {
			$this->assertArrayHasKey( $key, $data['text'] );
		}
		$this->assertSame( 'Not recorded', $data['text']['notRecorded'] );
	}

	public function test_screen_data_links_errors_to_copy_diagnostics(): void {
		$data = ( new LogScreen( $this->log ) )->screen_data();

		$this->assertStringEndsWith( '&tab=diagnosis#perfcron-diagnostics', $data['diagnosticsUrl'] );
		$this->assertSame( 'Copy diagnostics', $data['text']['copyDiagnostics'] );
	}
}
