<?php
/**
 * F8's one-time offer of the cron-stopped email on the Overview tab (SPEC §8 F8; #334).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\ActionSchedulerAdapter;
use Performant\CronManager\AlertOffer;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\CronReader;
use Performant\CronManager\OverviewScreen;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\Plugin;
use Performant\CronManager\TickRecorder;
use WP_UnitTestCase;

/**
 * Covers AlertOffer: the two answers are stored, and the block shows until one is.
 */
class AlertOfferTest extends WP_UnitTestCase {

	/**
	 * Offer under test.
	 *
	 * @var AlertOffer
	 */
	private AlertOffer $offer;

	/**
	 * An administrator, default settings, no answer yet.
	 */
	public function set_up() {
		parent::set_up();
		delete_option( 'perfcron_settings' );
		delete_option( AlertOffer::OPTION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->offer = new AlertOffer( Plugin::settings() );
	}

	/**
	 * The block's HTML.
	 */
	private function rendered(): string {
		ob_start();
		$this->offer->render();
		return (string) ob_get_clean();
	}

	public function test_the_block_shows_until_answered_with_an_unticked_box_and_the_admin_email(): void {
		$html = $this->rendered();

		$this->assertStringContainsString( 'Email me when cron stops', $html );
		$this->assertStringNotContainsString( 'checked', $html );
		$this->assertStringContainsString( 'value="' . esc_attr( get_option( 'admin_email' ) ) . '"', $html );
		$this->assertStringContainsString( 'No thanks', $html );
		$this->assertStringContainsString( '_wpnonce', $html, 'Works without JavaScript: a form with a nonce.' );
	}

	public function test_save_stores_the_box_and_the_address_and_hides_the_block(): void {
		$this->assertTrue( $this->offer->answer( 'save', true, 'ops@example.com' ) );

		$this->assertTrue( Plugin::settings()->get( 'stopped_alert' ) );
		$this->assertSame( 'ops@example.com', Plugin::settings()->get( 'alert_email' ) );
		$this->assertSame( 'saved', get_option( AlertOffer::OPTION ) );
		$this->assertSame( '', $this->rendered() );
	}

	public function test_save_with_the_admin_email_keeps_following_it(): void {
		$this->offer->answer( 'save', true, (string) get_option( 'admin_email' ) );

		$this->assertSame( '', Plugin::settings()->get( 'alert_email' ) );
	}

	public function test_no_thanks_keeps_the_alert_off_and_hides_the_block_for_every_admin(): void {
		$this->assertTrue( $this->offer->answer( 'decline', false, '' ) );

		$this->assertFalse( Plugin::settings()->get( 'stopped_alert' ) );
		$this->assertSame( 'declined', get_option( AlertOffer::OPTION ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( '', $this->rendered() );
	}

	public function test_an_invalid_address_stores_nothing_and_keeps_the_block_open(): void {
		$result = $this->offer->answer( 'save', true, 'not-an-email' );

		$this->assertWPError( $result );
		$this->assertFalse( Plugin::settings()->get( 'stopped_alert' ) );
		$this->assertFalse( get_option( AlertOffer::OPTION ) );
		$this->assertStringContainsString( 'Email me when cron stops', $this->rendered() );
	}

	public function test_not_shown_to_users_who_cannot_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( '', $this->rendered() );
	}

	public function test_sits_under_the_stopped_state_on_the_overview_tab(): void {
		global $wpdb;
		update_option( TickRecorder::LAST_TICK_OPTION, time() - 30 * HOUR_IN_SECONDS, true );
		$screen = new OverviewScreen( new CronReader(), new OwnerResolver(), new RunLog( $wpdb ), new ActionSchedulerAdapter( static fn() => false ), $this->offer );

		ob_start();
		$screen->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'perfcron-overview-red', $html );
		$this->assertGreaterThan( strpos( $html, 'perfcron-overview-title' ), strpos( $html, 'perfcron-alert-offer' ) );
	}

	public function test_comes_first_on_the_overview_tab_while_cron_runs(): void {
		global $wpdb;
		update_option( TickRecorder::LAST_TICK_OPTION, time() - 60, true );
		$screen = new OverviewScreen( new CronReader(), new OwnerResolver(), new RunLog( $wpdb ), new ActionSchedulerAdapter( static fn() => false ), $this->offer );

		ob_start();
		$screen->render();
		$html = (string) ob_get_clean();

		$this->assertNotFalse( strpos( $html, 'perfcron-alert-offer' ) );
		$this->assertLessThan( strpos( $html, 'perfcron-overview-title' ), strpos( $html, 'perfcron-alert-offer' ) );
	}
}
