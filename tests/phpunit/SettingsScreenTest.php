<?php
/**
 * SPEC §8 F8: the Settings tab prints the settings fields, the test button and the delivery log.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Plugin;
use Performant\CronManager\SettingsScreen;
use Performant\CronManager\StoppedAlert;
use WP_UnitTestCase;

/**
 * Covers SettingsScreen.
 */
class SettingsScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( StoppedAlert::STATE_OPTION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * The printed tab.
	 */
	private function render(): string {
		global $wpdb;
		ob_start();
		( new SettingsScreen( Plugin::settings(), new StoppedAlert( new RunLog( $wpdb ) ) ) )->render();
		return (string) ob_get_clean();
	}

	public function test_prints_every_setting_with_a_label_and_the_test_button(): void {
		$html = $this->render();
		foreach ( array_keys( Plugin::settings()->all() ) as $key ) {
			$id = 'perfcron-setting-' . str_replace( '_', '-', $key );
			$this->assertStringContainsString( 'for="' . $id . '"', $html );
			$this->assertStringContainsString( 'id="' . $id . '" name="' . $key . '"', $html );
		}
		$this->assertStringContainsString( 'Send test email', $html );
		$this->assertStringContainsString( 'Last test email: none sent yet.', $html );
	}

	public function test_shows_the_last_failed_test_with_its_error(): void {
		update_option(
			StoppedAlert::STATE_OPTION,
			array(
				'last' => array(
					'test' => array(
						'time'  => time(),
						'sent'  => false,
						'error' => 'SMTP connect() failed.',
					),
				),
			)
		);
		$this->assertMatchesRegularExpression( '/Last test email: not sent at .+\. SMTP connect\(\) failed\./', $this->render() );
	}

	/**
	 * #315: "Last test email" after a send uses the site's format and timezone, as after a reload.
	 */
	public function test_passes_the_site_date_format(): void {
		global $wpdb;
		$data = ( new SettingsScreen( Plugin::settings(), new StoppedAlert( new RunLog( $wpdb ) ) ) )->screen_data();
		$this->assertSame( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $data['dateFormat'] );
	}

	public function test_prints_nothing_without_the_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->render() );
	}
}
