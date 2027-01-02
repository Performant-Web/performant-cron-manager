<?php
/**
 * Run-log failure transient: how long the Overview keeps the last failure (SPEC §6.7, §8 F6).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests\Core;

use Performant\CronManager\Core\RunLog\LastFailure;
use WP_UnitTestCase;

/**
 * Covers Core\RunLog\LastFailure.
 */
class LastFailureTest extends WP_UnitTestCase {

	/**
	 * Remove the transient after each test.
	 */
	public function tear_down() {
		delete_transient( LastFailure::TRANSIENT );
		parent::tear_down();
	}

	/**
	 * The failure expires after 7 days, however long the run log keeps its rows (SPEC §8 F6).
	 */
	public function test_failure_expires_after_7_days(): void {
		( new LastFailure() )->remember( 'write', 'SQL syntax' );

		if ( wp_using_ext_object_cache() ) {
			// The timeout lives in the object cache, where WordPress has no API to read it: check the failure is stored.
			$this->assertNotNull( ( new LastFailure() )->get() );
			return;
		}
		$expires = (int) get_option( '_transient_timeout_' . LastFailure::TRANSIENT );
		$this->assertEqualsWithDelta( 7 * DAY_IN_SECONDS, $expires - time(), 5 );
	}
}
