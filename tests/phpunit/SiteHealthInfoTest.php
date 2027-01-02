<?php
/**
 * SPEC §9 component 16: Cron Manager's facts in Tools → Site Health → Info (#157).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\ActionSchedulerAdapter;
use Performant\CronManager\Cli\StatusReport;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\Diagnostics;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\Plugin;
use Performant\CronManager\SiteHealthInfo;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers SiteHealthInfo.
 */
class SiteHealthInfoTest extends WP_UnitTestCase {

	private const SECTIONS = array(
		'Settings'         => 'settings',
		'Cron'             => 'cron',
		'Action Scheduler' => 'action_scheduler',
		'Problems'         => 'problems',
	);

	public function set_up() {
		parent::set_up();
		global $wpdb;
		// A real table, as in DiagnosticsTest: SHOW TABLES misses the test suite's temporary tables on MySQL.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		( new RunLog( $wpdb ) )->create_table();
		_set_cron_array( array() );
		delete_option( 'perfcron_settings' );
		update_option( 'perfcron_last_tick', time() - 60 );
		add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked', 'No HTTP in this test.' ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			// On multisite only super admins can view Site Health.
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
	}

	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'debug_information' );
		set_current_screen( 'front' );
		parent::tear_down();
		global $wpdb;
		( new RunLog( $wpdb ) )->drop_table();
	}

	/**
	 * The diagnostics builder, on a prefix with no tables when $table_exists is false.
	 *
	 * @param bool $table_exists Whether the run log table exists.
	 */
	private function diagnostics( bool $table_exists = true ): Diagnostics {
		global $wpdb;
		$db = $wpdb;
		if ( ! $table_exists ) {
			// Flush first: a clone shares the last result, which the original frees on its next query.
			$wpdb->flush();
			$db         = clone $wpdb;
			$db->prefix = 'perfcron_missing_';
		}
		$log = new RunLog( $db );
		return new Diagnostics( new StatusReport( new CronReader(), new OwnerResolver(), $log ), new ActionSchedulerAdapter(), $log, Plugin::settings() );
	}

	/**
	 * Our section of Site Health's Info, through core's filter.
	 *
	 * @param bool $table_exists Whether the run log table exists.
	 * @return array<string, mixed>
	 */
	private function section( bool $table_exists = true ): array {
		( new SiteHealthInfo( $this->diagnostics( $table_exists ) ) )->hook();
		$info = apply_filters( 'debug_information', array() );
		$this->assertArrayHasKey( SiteHealthInfo::KEY, $info );
		return $info[ SiteHealthInfo::KEY ];
	}

	/**
	 * Field key => debug value, from core's copy format.
	 *
	 * @param array<string, mixed> $section Our section.
	 * @return array<string, string>
	 */
	private function debug_values( array $section ): array {
		return array_map( static fn( array $field ): string => $field['debug'], $section['fields'] );
	}

	/**
	 * The lines of the block's section with this title.
	 *
	 * @param string $text  Block.
	 * @param string $title Section title.
	 * @return string[]
	 */
	private function block_lines( string $text, string $title ): array {
		$parts = explode( "\n-- " . $title . " --\n", $text, 2 );
		$this->assertCount( 2, $parts, "No section $title" );
		return explode( "\n", explode( "\n\n", $parts[1], 2 )[0] );
	}

	public function test_fields_match_the_diagnostics_block_line_for_line(): void {
		$section = $this->section();
		$this->assertSame( 'Performant Cron Manager', $section['label'] );
		$this->assertStringContainsString( 'tools.php?page=performant-cron-manager&#038;tab=diagnosis#perfcron-diagnostics', $section['description'] );

		$text     = $this->diagnostics()->text();
		$expected = array();
		foreach ( self::SECTIONS as $title => $key ) {
			foreach ( $this->block_lines( $text, $title ) as $i => $line ) {
				if ( 'Problems' === $title ) {
					$expected[ $key . '_' . ( $i + 1 ) ] = $line;
					continue;
				}
				list( $label, $value ) = explode( ': ', $line, 2 );
				$field                 = $key . '_' . str_replace( ' ', '_', $label );
				$expected[ $field ]    = $value;
			}
		}
		$this->assertSame( $expected, $this->debug_values( $section ) );
		$this->assertArrayHasKey( 'cron_last_tick', $section['fields'] );
		$this->assertArrayHasKey( 'settings_stopped_alert', $section['fields'] );
		$this->assertStringNotContainsString( 'Last 20 log rows', implode( "\n", array_keys( $section['fields'] ) ) );
	}

	public function test_never_prints_the_alert_email(): void {
		Plugin::settings()->update( array( 'alert_email' => 'ops-team@example.org' ) );

		$values = $this->debug_values( $this->section() );

		$this->assertSame( 'custom', $values['settings_alert_email'] );
		$this->assertStringNotContainsString( 'ops-team', implode( "\n", $values ) );
		foreach ( $this->section()['fields'] as $field ) {
			$this->assertStringNotContainsString( 'ops-team', $field['value'] );
		}
	}

	public function test_missing_table_is_reported(): void {
		$values = $this->debug_values( $this->section( false ) );

		$this->assertSame( 'missing', $values['cron_run_log'] );
		$this->assertStringStartsWith( 'Run log (warn): Run log unavailable', $values['problems_1'] );
	}

	public function test_adds_nothing_for_users_who_cannot_view_site_health(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		( new SiteHealthInfo( $this->diagnostics() ) )->hook();

		$this->assertSame( array(), apply_filters( 'debug_information', array() ) );
	}

	public function test_boot_hooks_the_section_on_admin_requests_only(): void {
		// A front-end request; REST requests are not admin requests either.
		$this->assertFalse( is_admin() );
		$this->boot_again();
		$this->assertFalse( has_filter( 'debug_information' ), 'Hooked on a front-end request' );

		set_current_screen( 'site-health' );
		$this->assertTrue( is_admin() );
		$this->boot_again();
		$info = apply_filters( 'debug_information', array() );
		$this->assertArrayHasKey( SiteHealthInfo::KEY, $info, 'Not hooked on an admin request' );
		$this->assertArrayHasKey( 'cron_last_tick', $info[ SiteHealthInfo::KEY ]['fields'] );
	}

	/**
	 * Run Plugin::boot() again, as the request now looks, with nothing on debug_information.
	 * The test case restores every hook in tear_down, so the second boot's hooks don't leak.
	 */
	private function boot_again(): void {
		remove_all_filters( 'debug_information' );
		$booted = perfcron_accessible( new \ReflectionProperty( Plugin::class, 'booted' ) );
		// Needed on PHP 8.0 only; a no-op since 8.1 and deprecated in 8.5.
		if ( PHP_VERSION_ID < 80100 ) {
			$booted->setAccessible( true );
		}
		$booted->setValue( null, false );
		Plugin::boot();
	}
}
