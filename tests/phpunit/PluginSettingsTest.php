<?php
/**
 * Cron Manager's own settings (SPEC §7, §8 F8, §14; DECISIONS.md row 26).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Plugin;
use WP_UnitTestCase;

/**
 * Covers Plugin::settings().
 */
class PluginSettingsTest extends WP_UnitTestCase {

	public function test_defaults_follow_the_spec() {
		delete_option( 'perfcron_settings' );

		$this->assertSame(
			array(
				'stopped_alert'          => false, // F8: off until the owner switches it on (DECISIONS row 115, #334).
				'failure_summary'        => false, // F12: off until the owner switches it on (#333, #343).
				'stopped_after_hours'    => 2,     // F8: 2 h, configurable 1–24.
				'alert_email'            => '',    // F8: empty sends to admin_email (#128).
				'dashboard_widget'       => false, // §7: opt-in, off by default.
				'keep_data_on_uninstall' => false, // §14.
			),
			Plugin::settings()->all()
		);
	}

	public function test_failure_summary_sits_right_after_the_stopped_alert_switch() {
		$keys = array_keys( Plugin::settings()->schema()['properties'] );

		$this->assertSame( 'failure_summary', $keys[ array_search( 'stopped_alert', $keys, true ) + 1 ] );
		$this->assertSame( 'boolean', Plugin::settings()->schema()['properties']['failure_summary']['type'] );
	}

	public function test_alert_threshold_is_limited_to_1_to_24_hours() {
		$schema = Plugin::settings()->schema()['properties']['stopped_after_hours'];

		$this->assertSame( 1, $schema['minimum'] );
		$this->assertSame( 24, $schema['maximum'] );
	}

	public function test_settings_live_in_perfcron_settings() {
		Plugin::settings()->update( array( 'dashboard_widget' => true ) );

		$this->assertTrue( get_option( 'perfcron_settings' )['dashboard_widget'] );
	}
}
