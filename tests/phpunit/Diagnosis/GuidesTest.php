<?php
/**
 * SPEC §8 F4, design-guidance #14 (#200): each detected problem links the matching guide.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests\Diagnosis;

use Performant\CronManager\Diagnosis\Guides;
use Performant\CronManager\Diagnosis\Result;
use WP_UnitTestCase;

/**
 * Covers Diagnosis\Guides.
 */
class GuidesTest extends WP_UnitTestCase {

	public function test_each_check_maps_to_its_guide(): void {
		$expected = array(
			'spawn'             => 'https://performantweb.com/guides/wp-cron-not-running',
			'last_tick'         => 'https://performantweb.com/guides/wp-cron-not-running',
			'alternate_wp_cron' => 'https://performantweb.com/guides/wp-cron-not-running',
			'disable_wp_cron'   => 'https://performantweb.com/guides/wordpress-cron-explained',
			'traffic'           => 'https://performantweb.com/guides/wordpress-cron-explained',
		);
		foreach ( $expected as $id => $url ) {
			$this->assertSame( $url, Guides::for_check( $id ), $id );
		}
		$this->assertSame( 'https://performantweb.com/guides/past-due-actions', Guides::PAST_DUE );
	}

	public function test_an_unknown_check_has_no_guide(): void {
		foreach ( array( 'stuck_lock', 'lock_timeout', 'event_count', 'some_plugin_check', '' ) as $id ) {
			$this->assertNull( Guides::for_check( $id ), $id );
		}
	}

	public function test_every_url_is_a_performantweb_guide_with_no_query_string(): void {
		$urls = array( Guides::PAST_DUE );
		foreach ( array( 'spawn', 'last_tick', 'alternate_wp_cron', 'disable_wp_cron', 'traffic' ) as $id ) {
			$urls[] = (string) Guides::for_check( $id );
		}
		foreach ( $urls as $url ) {
			$this->assertStringStartsWith( 'https://performantweb.com/guides/', $url );
			$this->assertStringNotContainsString( '?', $url );
			$this->assertStringNotContainsString( '#', $url );
		}
	}

	public function test_link_is_plain_with_an_accessible_name(): void {
		$html = Guides::link( Guides::PAST_DUE, 'Spawn "test"' );

		$this->assertSame( '<a class="perfcron-learn-more" href="https://performantweb.com/guides/past-due-actions" aria-label="Learn more: Spawn &quot;test&quot;">Learn more</a>', $html );
	}

	public function test_result_array_has_the_guide_only_for_a_problem(): void {
		$this->assertSame( Guides::for_check( 'spawn' ), Result::fail( 'spawn', 'Spawn', 'c', 'f' )->to_array()['learn_more'] );
		$this->assertSame( Guides::for_check( 'traffic' ), Result::warn( 'traffic', 'Traffic', 'c', 'f' )->to_array()['learn_more'] );
		$this->assertNull( Result::pass( 'spawn', 'Spawn' )->to_array()['learn_more'] );
		$this->assertNull( Result::error( 'spawn', 'It threw.' )->to_array()['learn_more'] );
		$this->assertNull( Result::fail( 'stuck_lock', 'Lock', 'c', 'f' )->to_array()['learn_more'] );
	}
}
