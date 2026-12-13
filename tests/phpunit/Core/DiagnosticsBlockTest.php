<?php
/**
 * C8 Copy diagnostics, the shared plain-text block (SPEC §9 component 16, §13; factory CORE.md C8).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests\Core;

use Performant\CronManager\Core\Diagnostics\DiagnosticsBlock;
use WP_UnitTestCase;

/**
 * Covers Core\Diagnostics\DiagnosticsBlock.
 */
class DiagnosticsBlockTest extends WP_UnitTestCase {

	private const OUR_PLUGIN = 'performant-cron-manager/performant-cron-manager.php';

	/**
	 * SERVER_SOFTWARE as it was before the test.
	 *
	 * @var string|null
	 */
	private ?string $server_software = null;

	/**
	 * Remember SERVER_SOFTWARE, which some tests change.
	 */
	public function set_up() {
		parent::set_up();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- restored verbatim in tear_down.
		$this->server_software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? $_SERVER['SERVER_SOFTWARE'] : null;
	}

	/**
	 * Restore SERVER_SOFTWARE.
	 */
	public function tear_down() {
		if ( null === $this->server_software ) {
			unset( $_SERVER['SERVER_SOFTWARE'] );
		} else {
			$_SERVER['SERVER_SOFTWARE'] = $this->server_software;
		}
		parent::tear_down();
	}

	/**
	 * Build a block for a test plugin.
	 */
	private function block(): DiagnosticsBlock {
		return new DiagnosticsBlock( 'Performant Cron Manager', '0.1.0' );
	}

	/**
	 * The lines of a block's text.
	 *
	 * @param string $text Block text.
	 * @return string[]
	 */
	private function lines( string $text ): array {
		return explode( "\n", $text );
	}

	/**
	 * The block opens and closes with fixed lines and holds the shared sections, then the plugin's, in order.
	 */
	public function test_block_has_frame_shared_sections_and_added_sections_in_order(): void {
		$_SERVER['SERVER_SOFTWARE'] = 'nginx/1.27.0';
		update_option( 'active_plugins', array( self::OUR_PLUGIN ) );

		$text = $this->block()
			->add_section(
				'First',
				array(
					'Enabled'  => true,
					'Disabled' => false,
					'Count'    => 3,
				)
			)
			->add_section( 'Second', array( 'a free line', 'another line' ) )
			->text();

		$lines = $this->lines( rtrim( $text, "\n" ) );
		$this->assertSame( '=== Performant Cron Manager diagnostics ===', $lines[0] );
		$this->assertMatchesRegularExpression( '/^Generated: \d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC$/', $lines[1] );
		$this->assertSame( '=== End of diagnostics ===', end( $lines ) );

		$this->assertContains( 'Plugin version: 0.1.0', $lines );
		$this->assertContains( 'WordPress: ' . get_bloginfo( 'version' ) . ' (multisite: ' . ( is_multisite() ? 'yes' : 'no' ) . ')', $lines );
		$this->assertContains( 'PHP: ' . PHP_VERSION, $lines );
		$this->assertMatchesRegularExpression( '/^Database: (MySQL|MariaDB) \d+\.\d+/m', $text );
		$this->assertContains( 'Web server: nginx/1.27.0', $lines );
		$this->assertContains( 'Site: ' . wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://' . wp_parse_url( home_url(), PHP_URL_HOST ), $lines );
		$this->assertContains( 'Performant Cron Manager: ' . PERFCRON_VERSION, $lines );
		$theme = wp_get_theme();
		$this->assertMatchesRegularExpression( '/^' . preg_quote( $theme->get( 'Name' ) . ': ' . $theme->get( 'Version' ), '/' ) . '/m', $text );

		$order     = array( '-- Environment --', '-- Active plugins --', '-- Theme --', '-- First --', '-- Second --' );
		$positions = array_map( static fn( string $heading ) => array_search( $heading, $lines, true ), $order );
		$this->assertNotContains( false, $positions, 'Every section heading is present.' );
		$sorted = $positions;
		sort( $sorted );
		$this->assertSame( $sorted, $positions, 'Sections print in order.' );

		$this->assertContains( 'Enabled: yes', $lines );
		$this->assertContains( 'Disabled: no', $lines );
		$this->assertContains( 'Count: 3', $lines );
		$this->assertContains( 'a free line', $lines );
		$this->assertContains( 'another line', $lines );
	}

	/**
	 * The Site line keeps the home URL's scheme and host only; nothing else leaks the rest of it.
	 */
	public function test_site_line_is_scheme_and_host_only(): void {
		add_filter( 'home_url', static fn() => 'https://user:pass@example.com:8080/blog/?x=1' );

		$lines = $this->lines( $this->block()->text() );

		$this->assertContains( 'Site: https://example.com', $lines );
		foreach ( $lines as $line ) {
			$this->assertStringNotContainsString( 'example.com/blog', $line );
			$this->assertStringNotContainsString( 'user:', $line );
			$this->assertStringNotContainsString( 'pass@', $line );
		}
	}

	/**
	 * Every value passes the sanitiser: emails, other URLs, newlines and server paths are masked; values are capped.
	 */
	public function test_values_are_sanitised(): void {
		$path = ABSPATH . 'wp-content/plugins/x/x.php';
		$text = $this->block()
			->add_section(
				'Mixed',
				array(
					'Email' => 'Contact admin@example.com today',
					'Link'  => 'See https://other.test/path now',
					'Multi' => "one\ntwo\r\nthree",
					'Path'  => 'Fatal in ' . $path,
					'Long'  => str_repeat( 'a', 1000 ),
				)
			)
			->add_section( 'Free', array( "Log line from admin@example.com\nwith https://other.test/path" ) )
			->text();

		$lines = $this->lines( $text );

		$this->assertContains( 'Email: Contact [email] today', $lines );
		$this->assertContains( 'Link: See [url] now', $lines );
		$this->assertContains( 'Multi: one two three', $lines );
		$this->assertContains( 'Path: Fatal in <ABSPATH>/wp-content/plugins/x/x.php', $lines );
		$this->assertContains( 'Long: ' . str_repeat( 'a', 300 ), $lines );
		$this->assertContains( 'Log line from [email] with [url]', $lines );
		$this->assertStringNotContainsString( 'admin@example.com', $text );
		$this->assertStringNotContainsString( 'other.test', $text );
		$this->assertStringNotContainsString( ABSPATH, $text );
	}

	/**
	 * Under WP-CLI there is no web server: the fact reads unknown.
	 */
	public function test_web_server_is_unknown_when_unset(): void {
		unset( $_SERVER['SERVER_SOFTWARE'] );

		$this->assertContains( 'Web server: unknown', $this->lines( $this->block()->text() ) );
	}

	/**
	 * A network-active plugin is listed on multisite.
	 *
	 * @group ms-required
	 */
	public function test_network_active_plugin_is_listed_on_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite (WP_TESTS_MULTISITE=1).' );
		}
		update_option( 'active_plugins', array() );
		update_site_option( 'active_sitewide_plugins', array( self::OUR_PLUGIN => time() ) );

		$this->assertContains( 'Performant Cron Manager: ' . PERFCRON_VERSION, $this->lines( $this->block()->text() ) );
	}

	/**
	 * Building the block writes no option and makes no HTTP request.
	 */
	public function test_building_writes_nothing_and_calls_nothing(): void {
		$block  = $this->block()->add_section( 'S', array( 'k' => 'v' ) );
		$writes = 0;
		$count  = static function () use ( &$writes ) {
			++$writes;
		};
		add_action( 'added_option', $count );
		add_action( 'updated_option', $count );
		add_action( 'add_site_option', $count );
		add_action( 'update_site_option', $count );
		add_filter(
			'pre_http_request',
			function () {
				$this->fail( 'The diagnostics block made an HTTP request.' );
			}
		);

		$block->text();

		$this->assertSame( 0, $writes );
	}
}
