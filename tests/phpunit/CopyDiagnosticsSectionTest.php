<?php
/**
 * SPEC §9 component 16 (Diagnostics): the Copy diagnostics section on the Diagnosis tab (#156).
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
 * Covers the section's markup, escaping, capability and cost.
 */
class CopyDiagnosticsSectionTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * The Diagnosis tab's HTML, which prints the section.
	 */
	private function render(): string {
		ob_start();
		( new DiagnosisScreen( new CopyDiagnosticsSection( Plugin::diagnostics() ) ) )->render();
		return (string) ob_get_clean();
	}

	public function test_the_diagnosis_tab_prints_the_block_in_a_readonly_textarea_after_the_results(): void {
		// The block has ages in seconds and a "Generated" minute: one of the two builds around the render matches it.
		$before = Plugin::diagnostics()->text();
		$html   = $this->render();
		$after  = Plugin::diagnostics()->text();

		$this->assertSame( 1, preg_match( '/<textarea[^>]*>(.*?)<\/textarea>/s', $html, $match ) );
		$this->assertContains( $match[1], array( esc_textarea( $before ), esc_textarea( $after ) ), 'The textarea holds Diagnostics::text(), escaped.' );
		$this->assertStringContainsString( '<h2 id="perfcron-diagnostics-title">Copy diagnostics</h2>', $html );
		$this->assertStringContainsString( 'Paste this into a support request. It has no email addresses, no passwords and no addresses beyond your site&#039;s domain.', $html );
		$this->assertStringContainsString( '<label for="perfcron-diagnostics">Diagnostics</label>', $html );
		$this->assertMatchesRegularExpression( '/<textarea id="perfcron-diagnostics" readonly rows="20" class="large-text code">/', $html );
		$this->assertMatchesRegularExpression( '/<button type="button" class="button button-primary" id="perfcron-copy-diagnostics"[^>]* hidden>Copy diagnostics<\/button>/', $html );
		$this->assertMatchesRegularExpression( '/id="perfcron-copy-diagnostics-state"[^>]+role="status"[^>]+aria-live="polite"/', $html );
		$this->assertGreaterThan( strpos( $html, 'id="perfcron-diagnosis-results"' ), strpos( $html, 'id="perfcron-diagnostics"' ), 'Below the Run diagnosis results.' );
	}

	public function test_the_block_is_escaped(): void {
		update_option( 'perfcron_db_version', '</textarea><script>alert(1)</script>' );

		$html = $this->render();

		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		$this->assertStringContainsString( '&lt;/textarea&gt;&lt;script&gt;', $html );
	}

	public function test_the_button_carries_its_messages(): void {
		$html = $this->render();

		$this->assertStringContainsString( 'data-copied="Diagnostics copied."', $html );
		$this->assertStringContainsString( 'data-fallback="Press Ctrl+C (Cmd+C on a Mac) to copy."', $html );
	}

	public function test_refuses_without_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		ob_start();
		( new CopyDiagnosticsSection( Plugin::diagnostics() ) )->render();
		$this->assertSame( '', (string) ob_get_clean() );
		$this->assertSame( '', $this->render() );
	}

	public function test_rendering_makes_no_http_request(): void {
		$requests = 0;
		$count    = static function ( $pre ) use ( &$requests ) {
			++$requests;
			return $pre;
		};
		add_filter( 'pre_http_request', $count );

		$this->render();
		remove_filter( 'pre_http_request', $count );

		$this->assertSame( 0, $requests );
	}
}
