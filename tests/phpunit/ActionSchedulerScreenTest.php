<?php
/**
 * SPEC §8 F5, §9 (AdminScreens): the Action Scheduler tab under Tools → Cron Manager.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\ActionSchedulerAdapter;
use Performant\CronManager\ActionSchedulerScreen;
use WP_UnitTestCase;

/**
 * Covers the Action Scheduler tab's markup and script data.
 */
class ActionSchedulerScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * The tab under test, with Action Scheduler present or not.
	 *
	 * @param bool $available Whether the adapter reports Action Scheduler as loaded.
	 */
	private function screen( bool $available = true ): ActionSchedulerScreen {
		return new ActionSchedulerScreen( new ActionSchedulerAdapter( static fn(): bool => $available ) );
	}

	/**
	 * The tab's HTML.
	 */
	private function render(): string {
		ob_start();
		$this->screen()->render();
		return (string) ob_get_clean();
	}

	public function test_is_available_follows_the_adapter(): void {
		$this->assertTrue( $this->screen( true )->is_available() );
		$this->assertFalse( $this->screen( false )->is_available() );
	}

	public function test_has_heading_counts_table_and_live_region(): void {
		$html = $this->render();

		$this->assertMatchesRegularExpression( '/<h2>Action Scheduler<\/h2>/', $html );
		$this->assertStringContainsString( 'id="perfcron-as"', $html );
		$this->assertMatchesRegularExpression( '/id="perfcron-as-state"[^>]+role="status"[^>]+aria-live="polite"/', $html );
		foreach ( array( 'Status', 'Actions' ) as $column ) {
			$this->assertStringContainsString( '>' . $column . '</th>', $html );
		}
		$this->assertStringContainsString( '<noscript>', $html );
	}

	public function test_refuses_without_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->render() );
	}

	public function test_screen_data_has_route_labels_and_states(): void {
		$data = $this->screen()->screen_data();

		$this->assertSame( '/performant-cron/v1/as/summary', $data['path'] );
		$this->assertSame( ActionSchedulerAdapter::STATUSES, array_keys( $data['statuses'] ) );
		$this->assertSame( 'In progress', $data['statuses']['in-progress'] );
		foreach ( array( 'loading', 'error', 'unavailable', 'retry', 'pastDue', 'pastDueHelp', 'loaded' ) as $key ) {
			$this->assertArrayHasKey( $key, $data['text'] );
		}
	}

	public function test_screen_data_links_errors_to_copy_diagnostics(): void {
		$data = $this->screen()->screen_data();

		$this->assertStringEndsWith( '&tab=diagnosis#perfcron-diagnostics', $data['diagnosticsUrl'] );
		$this->assertSame( 'Copy diagnostics', $data['text']['copyDiagnostics'] );
		foreach ( $data['lists'] as $list ) {
			$this->assertSame( $data['diagnosticsUrl'], $list['diagnosticsUrl'], 'table.js reads each list\'s own data.' );
			$this->assertSame( 'Copy diagnostics', $list['text']['copyDiagnostics'] );
		}
	}
}
