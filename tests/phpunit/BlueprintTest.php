<?php
/**
 * SPEC §11: the WordPress Playground blueprint for the wordpress.org Live Preview (#321).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use ActionScheduler;
use Performant\CronManager\ActionSchedulerAdapter;
use Performant\CronManager\CronReader;
use Performant\CronManager\OwnerResolver;
use WP_UnitTestCase;

/**
 * Proves the blueprint is well-formed and that its demo code leaves the screen with something to show.
 */
class BlueprintTest extends WP_UnitTestCase {

	/**
	 * Path to the blueprint in the repository (it is served from SVN assets/ on wordpress.org).
	 *
	 * @var string
	 */
	private const BLUEPRINT = __DIR__ . '/../../.wordpress-org/blueprints/blueprint.json';

	/**
	 * Temporary files written by the test, removed in tear_down.
	 *
	 * @var string[]
	 */
	private array $files = array();

	public function set_up() {
		parent::set_up();
		$this->empty_action_tables();
		$this->assertTrue( class_exists( ActionScheduler::class ), 'Action Scheduler is installed in the dev image and CI' );
	}

	/**
	 * Start with no Action Scheduler rows, so a large fixture on the shared site can't change the counts.
	 * DELETE, not TRUNCATE: it is rolled back with the test's transaction.
	 */
	private function empty_action_tables(): void {
		global $wpdb;
		foreach ( array( 'actionscheduler_logs', 'actionscheduler_actions', 'actionscheduler_claims' ) as $table ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Fixed table names, test setup.
		}
	}

	public function tear_down() {
		// The must-use file the demo code wrote, and the callback it registered in this process.
		remove_all_actions( 'performant_demo_send_digest' );
		remove_all_actions( 'performant_demo_sync_stock' );
		$mu_file = WPMU_PLUGIN_DIR . '/performant-demo.php';
		if ( file_exists( $mu_file ) ) {
			unlink( $mu_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Our own fixture file.
		}
		wp_clear_scheduled_hook( 'performant_demo_send_digest' );
		wp_clear_scheduled_hook( 'performant_demo_sync_stock' );
		foreach ( $this->files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Our own temp file.
			}
		}
		parent::tear_down();
	}

	/**
	 * The blueprint as an array, asserting it parses.
	 *
	 * @return array<string, mixed>
	 */
	private function blueprint(): array {
		$json = file_get_contents( self::BLUEPRINT ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local repo file.
		$this->assertIsString( $json, 'The blueprint file exists' );
		$data = json_decode( $json, true );
		$this->assertSame( JSON_ERROR_NONE, json_last_error(), 'The blueprint is valid JSON' );
		$this->assertIsArray( $data );
		return $data;
	}

	/**
	 * The demo code from the blueprint's runPHP step, run in this process.
	 *
	 * @param array<string, mixed> $blueprint The blueprint.
	 */
	private function run_demo_code( array $blueprint ): void {
		$code = null;
		foreach ( $blueprint['steps'] as $step ) {
			if ( 'runPHP' === ( $step['step'] ?? '' ) ) {
				$code = $step['code'];
			}
		}
		$this->assertIsString( $code, 'The blueprint has a runPHP step with code' );

		$file          = wp_tempnam( 'performant-demo' );
		$this->files[] = $file;
		file_put_contents( $file, $code ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temp file in the test.
		require $file; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Running the blueprint's own code is the test.
	}

	public function test_blueprint_is_valid_and_lands_on_the_screen() {
		$blueprint = $this->blueprint();

		$this->assertSame( '/wp-admin/tools.php?page=performant-cron-manager', $blueprint['landingPage'] );
		$this->assertTrue( $blueprint['login'] );
		$this->assertSame( '8.3', $blueprint['preferredVersions']['php'] );
	}

	public function test_steps_install_action_scheduler_then_the_plugin_then_one_demo_step() {
		$steps = $this->blueprint()['steps'];

		$this->assertSame( 'installPlugin', $steps[0]['step'] );
		$this->assertSame( 'action-scheduler', $steps[0]['pluginData']['slug'] ?? '' );
		$this->assertSame( 'installPlugin', $steps[1]['step'] );
		$this->assertSame( 'performant-cron-manager', $steps[1]['pluginData']['slug'] ?? '' );
		$this->assertCount( 3, $steps );
		$this->assertSame( 'runPHP', $steps[2]['step'] );
	}

	public function test_demo_code_leaves_one_overdue_event_one_recurring_event_and_one_failed_action() {
		$this->run_demo_code( $this->blueprint() );
		// Playground loads must-use files on every request; this test process loads it once, here.
		require WPMU_PLUGIN_DIR . '/performant-demo.php';
		$rows    = ( new CronReader() )->matching( new OwnerResolver(), time() );
		$by_hook = array();
		foreach ( $rows as $row ) {
			$by_hook[ $row['hook'] ] = $row;
		}

		$this->assertArrayHasKey( 'performant_demo_send_digest', $by_hook );
		$this->assertSame( 'overdue', $by_hook['performant_demo_send_digest']['status'] );

		$this->assertArrayHasKey( 'performant_demo_sync_stock', $by_hook );
		$this->assertSame( 'hourly', $by_hook['performant_demo_sync_stock']['schedule'] );
		$this->assertNotSame( 'orphaned', $by_hook['performant_demo_sync_stock']['owner']['type'] );

		$adapter = new ActionSchedulerAdapter();
		$failed  = $adapter->failed();
		$this->assertSame( 1, $failed['total'] );
		$this->assertSame( 'Demo: the import service timed out.', $failed['rows'][0]['last_log'] );
	}
}
