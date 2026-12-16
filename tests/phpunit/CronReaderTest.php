<?php
/**
 * SPEC §8 F2: the cron array, normalised.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\CronReader;
use Performant\CronManager\OwnerResolver;
use WP_UnitTestCase;

/**
 * Covers CronReader.
 */
class CronReaderTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
	}

	public function test_events_are_normalised_and_sorted_by_next_run(): void {
		$later = time() + 7200;
		$soon  = time() + 60;
		wp_schedule_event( $later, 'hourly', 'perfcron_test_b', array( 1, 'x' ) );
		wp_schedule_single_event( $soon, 'perfcron_test_a' );

		$events = ( new CronReader() )->events();

		$this->assertCount( 2, $events );
		$this->assertSame( 'perfcron_test_a', $events[0]['hook'] );
		$this->assertFalse( $events[0]['schedule'] );
		$this->assertNull( $events[0]['interval'] );
		$this->assertSame( array(), $events[0]['args'] );
		$this->assertSame( $soon, $events[0]['timestamp'] );
		$this->assertSame( 'perfcron_test_b', $events[1]['hook'] );
		$this->assertSame( 'hourly', $events[1]['schedule'] );
		$this->assertSame( HOUR_IN_SECONDS, $events[1]['interval'] );
		$this->assertSame( array( 1, 'x' ), $events[1]['args'] );
	}

	public function test_same_hook_with_different_arguments_gives_distinct_keys(): void {
		$when = time() + 600;
		wp_schedule_single_event( $when, 'perfcron_test_same', array( 1 ) );
		wp_schedule_single_event( $when, 'perfcron_test_same', array( 2 ) );

		$events = ( new CronReader() )->events();

		$this->assertCount( 2, $events );
		$this->assertNotSame( $events[0]['key'], $events[1]['key'] );
	}

	public function test_empty_and_malformed_cron_arrays_do_not_fatal(): void {
		_set_cron_array( array() );
		$this->assertSame( array(), ( new CronReader() )->events() );

		// "version" is the only non-timestamp key WordPress stores; a broken entry must be skipped.
		update_option(
			'cron',
			array(
				time() + 60 => array(
					'perfcron_test_ok'  => array(
						'abc' => array(
							'schedule' => false,
							'args'     => array(),
						),
					),
					'perfcron_test_bad' => 'junk',
				),
				'version'   => 2,
			)
		);
		$events = ( new CronReader() )->events();
		$this->assertCount( 1, $events );
		$this->assertSame( 'perfcron_test_ok', $events[0]['hook'] );
	}

	public function test_reading_never_changes_the_cron_array(): void {
		wp_schedule_event( time() + 60, 'hourly', 'perfcron_test_ro' );
		$before = get_option( 'cron' );
		( new CronReader() )->events();
		$this->assertSame( $before, get_option( 'cron' ) );
	}

	public function test_paused_flag_comes_from_the_paused_hooks_option(): void {
		wp_schedule_single_event( time() + 60, 'perfcron_test_p', array( 'a' ) );
		wp_schedule_single_event( time() + 61, 'perfcron_test_p', array( 'b' ) );
		update_option( 'perfcron_paused_hooks', array( CronReader::pause_key( 'perfcron_test_p', array( 'a' ) ) ), false );

		$events = ( new CronReader() )->events();

		$this->assertTrue( $events[0]['paused'] );
		$this->assertFalse( $events[1]['paused'] );
	}

	public function test_keyed_arguments_keep_their_keys(): void {
		wp_schedule_single_event(
			time() + 60,
			'perfcron_test_keyed',
			array(
				'post_id' => 7,
				'mode'    => 'full',
			)
		);

		$events = ( new CronReader() )->events();

		$this->assertSame(
			array(
				'post_id' => 7,
				'mode'    => 'full',
			),
			$events[0]['args']
		);
	}

	public function test_same_values_with_different_keys_get_different_pause_keys(): void {
		wp_schedule_single_event( time() + 60, 'perfcron_test_k', array( 'a' => 1 ) );
		wp_schedule_single_event( time() + 61, 'perfcron_test_k', array( 1 ) );

		$this->assertNotSame(
			CronReader::pause_key( 'perfcron_test_k', array( 'a' => 1 ) ),
			CronReader::pause_key( 'perfcron_test_k', array( 1 ) )
		);

		update_option( 'perfcron_paused_hooks', array( CronReader::pause_key( 'perfcron_test_k', array( 'a' => 1 ) ) ), false );
		$events = ( new CronReader() )->events();

		$this->assertSame( array( 'a' => 1 ), $events[0]['args'] );
		$this->assertTrue( $events[0]['paused'] );
		$this->assertSame( array( 1 ), $events[1]['args'] );
		$this->assertFalse( $events[1]['paused'], 'Pausing the keyed event must not pause the list one.' );
	}

	public function test_pause_key_matches_the_event_signature_wordpress_stores(): void {
		$args = array(
			'id'   => 3,
			'tags' => array( 'x', 'y' ),
		);
		wp_schedule_single_event( time() + 60, 'perfcron_test_sig', $args );

		$event     = ( new CronReader() )->events()[0];
		$signature = substr( $event['key'], strrpos( $event['key'], ':' ) + 1 );

		$this->assertSame( 'perfcron_test_sig:' . $signature, CronReader::pause_key( 'perfcron_test_sig', $args ) );
	}

	public function test_args_that_json_cannot_encode_still_get_distinct_pause_keys(): void {
		// Invalid UTF-8 makes wp_json_encode() return false, which once collapsed both keys to md5('').
		$this->assertNotSame(
			CronReader::pause_key( 'perfcron_test_bin', array( "\xff" ) ),
			CronReader::pause_key( 'perfcron_test_bin', array( "\xfe" ) )
		);
	}

	public function test_matching_adds_owner_and_status_soonest_first(): void {
		add_action( 'perfcron_test_handled', '__return_null' );
		wp_schedule_single_event( time() + 3600, 'perfcron_test_handled', array( 'later' ) );
		wp_schedule_single_event( time() - HOUR_IN_SECONDS, 'perfcron_test_handled', array( 'late' ) );
		wp_schedule_single_event( time() + 60, 'perfcron_test_nobody' );
		wp_schedule_single_event( time() + 120, 'perfcron_test_handled', array( 'held' ) );
		update_option( 'perfcron_paused_hooks', array( CronReader::pause_key( 'perfcron_test_handled', array( 'held' ) ) ), false );

		$events = ( new CronReader() )->matching( new OwnerResolver(), time() );

		$this->assertSame( array( 'overdue', 'orphaned', 'paused', 'scheduled' ), array_column( $events, 'status' ) );
		$this->assertSame( 'core', $events[0]['owner']['type'], '__return_null lives in wp-includes.' );
		$this->assertSame( 'orphaned', $events[1]['owner']['type'] );
	}

	public function test_matching_filters_by_status_owner_type_and_search(): void {
		add_action( 'perfcron_test_handled', '__return_null' );
		wp_schedule_single_event( time() - HOUR_IN_SECONDS, 'perfcron_test_handled' );
		wp_schedule_single_event( time() + 60, 'perfcron_test_nobody' );
		$reader = new CronReader();
		$owners = new OwnerResolver();

		$this->assertSame( array( 'perfcron_test_handled' ), array_column( $reader->matching( $owners, time(), 'overdue' ), 'hook' ) );
		$this->assertSame( array( 'perfcron_test_nobody' ), array_column( $reader->matching( $owners, time(), '', 'orphaned' ), 'hook' ) );
		$this->assertSame( array( 'perfcron_test_nobody' ), array_column( $reader->matching( $owners, time(), '', '', 'NoBody' ), 'hook' ) );
		$this->assertSame( array(), $reader->matching( $owners, time(), 'paused' ) );
	}

	/**
	 * #233: search covers the owner label, and the owner filter can pick one plugin. The closures
	 * live in this plugin's folder, so the plugin owns both hooks.
	 */
	public function test_matching_searches_owner_labels_and_filters_by_one_plugin(): void {
		add_action( 'perfcron_test_mine_a', static function (): void {} );
		add_action( 'perfcron_test_mine_b', static function (): void {} );
		add_action( 'perfcron_test_core', '__return_null' );
		wp_schedule_single_event( time() + 60, 'perfcron_test_mine_a' );
		wp_schedule_single_event( time() + 61, 'perfcron_test_mine_b' );
		wp_schedule_single_event( time() + 62, 'perfcron_test_core' );
		wp_schedule_single_event( time() + 63, 'perfcron_test_nobody' );
		$reader = new CronReader();
		$owners = new OwnerResolver();
		$mine   = array( 'perfcron_test_mine_a', 'perfcron_test_mine_b' );

		$this->assertSame( $mine, array_column( $reader->matching( $owners, time(), '', '', 'performant CRON manager' ), 'hook' ) );
		$this->assertSame( $mine, array_column( $reader->matching( $owners, time(), '', 'plugin:performant-cron-manager' ), 'hook' ) );
		$this->assertSame( array(), $reader->matching( $owners, time(), '', 'plugin:another-plugin' ) );
		$this->assertSame( array(), $reader->matching( $owners, time(), '', 'theme:performant-cron-manager' ) );
	}

	public function test_owners_lists_each_plugin_with_its_event_count(): void {
		add_action( 'perfcron_test_mine_a', static function (): void {} );
		add_action( 'perfcron_test_core', '__return_null' );
		wp_schedule_single_event( time() + 60, 'perfcron_test_mine_a', array( 1 ) );
		wp_schedule_single_event( time() + 61, 'perfcron_test_mine_a', array( 2 ) );
		wp_schedule_single_event( time() + 62, 'perfcron_test_core' );
		wp_schedule_single_event( time() + 63, 'perfcron_test_nobody' );

		$owners = CronReader::owners( ( new CronReader() )->described( new OwnerResolver(), time() ) );

		$this->assertSame(
			array(
				array(
					'value' => 'plugin:performant-cron-manager',
					'type'  => 'plugin',
					'label' => 'Plugin: Performant Cron Manager',
					'count' => 2,
				),
			),
			$owners
		);
	}

	public function test_matching_gives_late_events_the_overdue_grace(): void {
		add_action( 'perfcron_test_handled', '__return_null' );
		wp_schedule_single_event( time() - 5 * MINUTE_IN_SECONDS, 'perfcron_test_handled' );
		$reader = new CronReader();

		$this->assertSame( array( 'scheduled' ), array_column( $reader->matching( new OwnerResolver(), time() ), 'status' ), 'Five minutes late is within the 10-minute grace.' );

		$grace    = static fn(): int => 60;
		add_filter( 'perfcron_overdue_grace', $grace );
		$statuses = array_column( $reader->matching( new OwnerResolver(), time() ), 'status' );
		remove_filter( 'perfcron_overdue_grace', $grace );
		$this->assertSame( array( 'overdue' ), $statuses, 'The CLI and the screen share perfcron_overdue_grace.' );
	}

	/**
	 * #228: the CLI streams each(), the REST list filters described(): both give the same events.
	 */
	public function test_each_matches_filter_over_described(): void {
		add_action( 'perfcron_test_handled', '__return_null' );
		wp_schedule_single_event( time() - HOUR_IN_SECONDS, 'perfcron_test_handled', array( 'late' ) );
		wp_schedule_single_event( time() + 60, 'perfcron_test_nobody' );
		wp_schedule_single_event( time() + 120, 'perfcron_test_handled', array( 'soon' ) );
		$reader = new CronReader();
		$owners = new OwnerResolver();
		$now    = time();

		foreach ( array( array( '', '', '' ), array( 'overdue', '', '' ), array( '', 'orphaned', '' ), array( '', '', ' HANDLED ' ), array( 'paused', '', '' ) ) as $filters ) {
			$this->assertSame(
				CronReader::filter( $reader->described( $owners, $now ), ...$filters ),
				iterator_to_array( $reader->each( $owners, $now, ...$filters ), false ),
				implode( '|', $filters )
			);
		}
	}
}
