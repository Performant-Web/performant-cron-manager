<?php
/**
 * Missed schedule: find and publish `future` posts whose time has passed (SPEC §8 F7, §9 component 9).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Closure;
use Performant\CronManager\Core\RunLog\RunLog;
use WP_Post;

/**
 * Finds posts of public post types still `future` after their publish time, and publishes them
 * through wp_publish_post() so every normal hook fires. Each published post is logged.
 */
final class MissedSchedule {

	// A post is missed only when it is more than this late: core's cron may simply not have run yet.
	public const GRACE_SECONDS = 300;
	public const LIMIT         = 100;

	private const HOOK    = 'publish_future_post';
	private const CONTEXT = 'missed_schedule';

	/**
	 * Returns the current Unix time.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Create the component.
	 *
	 * @param RunLog                $log   Where each published post is recorded.
	 * @param (Closure(): int)|null $clock Current time; time() when null. Tests pass a fixed one.
	 */
	public function __construct( private RunLog $log, ?Closure $clock = null ) {
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * Missed posts of the current site, oldest first, at most LIMIT.
	 *
	 * @return array<int, array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}>
	 */
	public function find(): array {
		$types = $this->public_types();
		if ( ! $types ) {
			return array();
		}
		global $wpdb;
		$now    = ( $this->clock )();
		$cutoff = gmdate( 'Y-m-d H:i:s', $now - self::GRACE_SECONDS );
		// Direct and uncached: WP_Query can't order by post_date_gmt, and the list must be live.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'future' AND post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND post_date_gmt < %s ORDER BY post_date_gmt ASC, ID ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				array_merge( $types, array( $cutoff, self::LIMIT ) )
			)
		);
		$ids = array_map( 'intval', $ids );
		_prime_post_caches( $ids, false, false );

		$items = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( $post instanceof WP_Post ) {
				$items[] = $this->present( $post, $now );
			}
		}
		return $items;
	}

	/**
	 * Publish each post that is still missed. Others are skipped with a reason, because the post
	 * may have been published, rescheduled or deleted since the list was shown.
	 *
	 * @param array<int|string, mixed> $ids Post IDs.
	 * @return array<int, array{id: int, result: string, reason: string}>
	 */
	public function publish( array $ids ): array {
		$results = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			$reason = $this->why_not_missed( $id );
			if ( '' === $reason ) {
				$this->publish_one( $id );
			}
			$results[] = array(
				'id'     => $id,
				'result' => '' === $reason ? 'published' : 'skipped',
				'reason' => $reason,
			);
		}
		return $results;
	}

	/**
	 * Why a post isn't a missed post now: not_found, not_public, not_future or not_missed. Empty when it is.
	 *
	 * @param int $id Post ID.
	 */
	private function why_not_missed( int $id ): string {
		// Fresh from the database: the cached copy may predate an edit in another request.
		clean_post_cache( $id );
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post ) {
			return 'not_found';
		}
		if ( ! in_array( $post->post_type, $this->public_types(), true ) ) {
			return 'not_public';
		}
		if ( 'future' !== $post->post_status ) {
			return 'not_future';
		}
		if ( $this->seconds_late( $post, ( $this->clock )() ) <= self::GRACE_SECONDS ) {
			return 'not_missed';
		}
		return '';
	}

	/**
	 * Publish one post and log it.
	 *
	 * @param int $id Post ID.
	 */
	private function publish_one( int $id ): void {
		$started = microtime( true );
		wp_publish_post( $id );
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => self::HOOK,
				'owner'       => 'core',
				'started_at'  => gmdate( 'Y-m-d H:i:s', (int) $started ),
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
				'status'      => 'ok',
				'context'     => self::CONTEXT,
			)
		);
	}

	/**
	 * Shape one post for the screen.
	 *
	 * @param WP_Post $post Post.
	 * @param int     $now  Current time.
	 * @return array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}
	 */
	private function present( WP_Post $post, int $now ): array {
		return array(
			'id'            => $post->ID,
			'title'         => $post->post_title,
			'post_type'     => $post->post_type,
			'scheduled_gmt' => gmdate( 'c', $this->scheduled_at( $post ) ),
			'seconds_late'  => $this->seconds_late( $post, $now ),
			'edit_link'     => (string) get_edit_post_link( $post, 'raw' ),
		);
	}

	/**
	 * Seconds between the post's scheduled time and now.
	 *
	 * @param WP_Post $post Post.
	 * @param int     $now  Current time.
	 */
	private function seconds_late( WP_Post $post, int $now ): int {
		return $now - $this->scheduled_at( $post );
	}

	/**
	 * The scheduled time as a Unix timestamp, from the GMT date (the site's timezone can't shift it).
	 *
	 * @param WP_Post $post Post.
	 */
	private function scheduled_at( WP_Post $post ): int {
		return (int) strtotime( $post->post_date_gmt . ' UTC' );
	}

	/**
	 * Names of the public post types.
	 *
	 * @return string[]
	 */
	private function public_types(): array {
		return array_values( get_post_types( array( 'public' => true ) ) );
	}
}
