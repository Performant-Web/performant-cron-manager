<?php
/**
 * SPEC §8 F2, §9 #6 (EventTable): one list of events with owner and status, shared by the REST route and the CLI.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests;

use Performant\CronManager\CronReader;
use Performant\CronManager\EventTable;
use Performant\CronManager\OwnerResolver;
use WP_UnitTestCase;

/**
 * Covers status precedence, filters and the shared presentation.
 */
class EventTableTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
		delete_option( 'perfcron_paused_hooks' );
		// This test file lives in the plugin folder, so this hook has a plugin owner.
		add_action( 'perfcron_test_handled', static function (): void {} );
	}

	public function tear_down() {
		remove_all_actions( 'perfcron_test_handled' );
		_set_cron_array( array() );
		delete_option( 'perfcron_paused_hooks' );
		parent::tear_down();
	}

	private function table(): EventTable {
		return new EventTable( new CronReader(), new OwnerResolver() );
	}

	/**
	 * Schedule the events every test below uses.
	 *
	 * @param int $now Current time.
	 */
	private function schedule_events( int $now ): void {
		wp_schedule_single_event( $now + 600, 'perfcron_test_handled', array( 'paused' ) );
		wp_schedule_single_event( $now + 600, 'perfcron_test_nobody', array( 'paused' ) );
		wp_schedule_single_event( $now - 600, 'perfcron_test_handled', array( 'late' ) );
		wp_schedule_single_event( $now - 600, 'perfcron_test_nobody' );
		wp_schedule_single_event( $now + 600, 'perfcron_test_handled', array( 'later' ) );
		update_option(
			'perfcron_paused_hooks',
			array(
				CronReader::pause_key( 'perfcron_test_handled', array( 'paused' ) ),
				CronReader::pause_key( 'perfcron_test_nobody', array( 'paused' ) ),
			)
		);
	}

	/**
	 * Status by "hook:first argument", so the assertions read as the events do.
	 *
	 * @param array<int, array<string, mixed>> $events Events.
	 * @return array<string, string>
	 */
	private function statuses( array $events ): array {
		$by_name = array();
		foreach ( $events as $event ) {
			$by_name[ $event['hook'] . ':' . ( $event['args'][0] ?? '' ) ] = $event['status'];
		}
		return $by_name;
	}

	public function test_paused_wins_over_orphaned_then_overdue_and_scheduled(): void {
		$now = time();
		$this->schedule_events( $now );

		$expected = array(
			'perfcron_test_handled:paused' => 'paused',
			'perfcron_test_nobody:paused'  => 'paused',
			'perfcron_test_handled:late'   => 'overdue',
			'perfcron_test_nobody:'        => 'orphaned',
			'perfcron_test_handled:later'  => 'scheduled',
		);
		$actual   = $this->statuses( $this->table()->matching( '', '', '', $now ) );
		ksort( $expected );
		ksort( $actual );
		$this->assertSame( $expected, $actual );
	}

	public function test_filters_by_status_owner_and_hook_search(): void {
		$now = time();
		$this->schedule_events( $now );

		$this->assertSame(
			array( 'perfcron_test_handled:late' ),
			array_keys( $this->statuses( $this->table()->matching( 'overdue', '', '', $now ) ) )
		);
		// The owner filter looks at who handles the hook, not at the status: both orphaned events match.
		$this->assertSame(
			array( 'perfcron_test_nobody:', 'perfcron_test_nobody:paused' ),
			array_keys( $this->statuses( $this->table()->matching( '', 'orphaned', '', $now ) ) )
		);
		$this->assertSame(
			array( 'perfcron_test_nobody:', 'perfcron_test_nobody:paused' ),
			array_keys( $this->statuses( $this->table()->matching( '', '', 'NOBODY', $now ) ) )
		);
	}

	public function test_present_gives_the_rest_shape_and_relative_times(): void {
		$now = time();
		$this->schedule_events( $now );

		$later = null;
		foreach ( $this->table()->matching( 'scheduled', '', '', $now ) as $event ) {
			$later = $this->table()->present( $event, $now );
		}

		$this->assertSame(
			array( 'key', 'hook', 'owner', 'schedule', 'interval', 'next_run', 'next_run_local', 'next_run_relative', 'args', 'status' ),
			array_keys( (array) $later )
		);
		$this->assertSame( 'in 10 minutes', $later['next_run_relative'] );
		$this->assertSame( 'scheduled', $later['status'] );
	}
}
