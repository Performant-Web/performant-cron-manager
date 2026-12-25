<?php
/**
 * SPEC §8 F13, §9 (AdminScreens): the Week tab under Tools → Cron Manager.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals.

namespace Performant\CronManager\Tests;

use Performant\CronManager\WeekScreen;
use WP_UnitTestCase;

/**
 * Covers the Week tab's markup and script data.
 */
class WeekScreenTest extends WP_UnitTestCase {

	/**
	 * The tab's HTML.
	 */
	private function render(): string {
		ob_start();
		( new WeekScreen() )->render();
		return (string) ob_get_clean();
	}

	public function test_a_subscriber_gets_nothing(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( '', $this->render() );
	}

	public function test_an_administrator_gets_both_sections_loading(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$html = $this->render();
		$this->assertStringContainsString( 'Coming up', $html );
		$this->assertStringContainsString( 'Last 7 days', $html );
		$this->assertSame( 2, substr_count( $html, 'aria-busy="true"' ) );
		$this->assertSame( 2, substr_count( $html, 'Loading' ) );
	}

	public function test_script_data_names_the_route_and_links(): void {
		$data = ( new WeekScreen() )->screen_data();
		$this->assertSame( '/performant-cron/v1/week', $data['path'] );
		$this->assertStringContainsString( 'tab=events', $data['eventsUrl'] );
		$this->assertStringContainsString( 'tab=log', $data['logUrl'] );
	}
}
