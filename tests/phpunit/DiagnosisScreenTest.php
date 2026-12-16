<?php
/**
 * SPEC §8 F4, §9 (AdminScreens): the Diagnosis tab under Tools → Cron Manager (#182).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals.

namespace Performant\CronManager\Tests;

use Performant\CronManager\CopyDiagnosticsSection;
use Performant\CronManager\DiagnosisScreen;
use Performant\CronManager\Plugin;
use WP_UnitTestCase;

/**
 * Covers the Diagnosis tab's markup and script data.
 */
class DiagnosisScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * The tab's HTML.
	 */
	private function render(): string {
		ob_start();
		( new DiagnosisScreen( new CopyDiagnosticsSection( Plugin::diagnostics() ) ) )->render();
		return (string) ob_get_clean();
	}

	public function test_renders_the_button_an_empty_results_region_and_a_live_region(): void {
		$html = $this->render();

		$this->assertMatchesRegularExpression( '/<button type="button" id="perfcron-diagnose"[^>]*>Run diagnosis<\/button>/', $html );
		$this->assertMatchesRegularExpression( '/<div id="perfcron-diagnosis-results"[^>]*><\/div>/', $html );
		$this->assertMatchesRegularExpression( '/id="perfcron-diagnosis-state"[^>]+role="status"[^>]+aria-live="polite"/', $html );
	}

	public function test_opening_the_tab_runs_no_check(): void {
		$requests = 0;
		$count    = static function ( $pre ) use ( &$requests ) {
			++$requests;
			return $pre;
		};
		add_filter( 'pre_http_request', $count );

		$this->render();
		( new DiagnosisScreen( new CopyDiagnosticsSection( Plugin::diagnostics() ) ) )->screen_data();
		remove_filter( 'pre_http_request', $count );

		$this->assertSame( 0, $requests );
	}

	public function test_refuses_without_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->render() );
	}

	public function test_screen_data_has_the_route_status_words_and_states(): void {
		$data = ( new DiagnosisScreen( new CopyDiagnosticsSection( Plugin::diagnostics() ) ) )->screen_data();

		$this->assertSame( '/performant-cron/v1/diagnose', $data['path'] );
		$this->assertSame(
			array(
				'pass'  => 'Passed',
				'warn'  => 'Warning',
				'fail'  => 'Failed',
				'error' => "Couldn't run",
			),
			$data['statuses']
		);
		$this->assertSame( 'Running the checks. This can take up to 10 seconds.', $data['text']['loading'] );
		foreach ( array( 'error', 'overall', 'cause', 'fix', 'details' ) as $key ) {
			$this->assertArrayHasKey( $key, $data['text'] );
		}
		$this->assertSame( 'Learn more', $data['text']['learnMore'] );
		$this->assertSame( 'Learn more: %s', $data['text']['learnMoreAbout'] );
	}
}
