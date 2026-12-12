<?php
/**
 * Test helper: `future` posts whose scheduled time has passed, as when cron didn't run.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

/**
 * For WP_UnitTestCase classes.
 */
trait MissedPosts {

	/**
	 * A `future` post whose GMT date is $seconds_late before $now. wp_insert_post() publishes a
	 * `future` post dated in the past, so the date is moved back afterwards, as when cron didn't run.
	 *
	 * @param int    $seconds_late Seconds between the scheduled time and $now.
	 * @param string $post_type    Post type.
	 * @param int    $now          The time it is late from.
	 */
	public function make_missed_post( int $seconds_late, string $post_type = 'post', int $now = 1700000000 ): int {
		global $wpdb;
		$id   = self::factory()->post->create(
			array(
				'post_type'   => $post_type,
				'post_status' => 'future',
				'post_title'  => 'Late by ' . $seconds_late,
				'post_date'   => gmdate( 'Y-m-d H:i:s', max( $now, time() ) + DAY_IN_SECONDS ),
			)
		);
		$date = gmdate( 'Y-m-d H:i:s', $now - $seconds_late );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_date'     => $date,
				'post_date_gmt' => $date,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $id;
	}
}
