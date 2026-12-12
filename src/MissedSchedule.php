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
 * WordPress publishes a scheduled post from a cron event; when cron doesn't run, the post stays
 * `future` after its time. This lists those posts and publishes them the way that event would.
 */
final class MissedSchedule {

	// SPEC §8 F7: more than 5 minutes late. Exactly 300 seconds is not missed.
	public const GRACE_SECONDS = 300;
	public const LIMIT         = 100;

	/**
	 * Returns the current Unix time. Injectable so tests can pin the boundary.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Create the component.
	 *
	 * @param RunLog       $log   Where each published post is recorded.
	 * @param Closure|null $clock Returns the current Unix time; defaults to time().
	 *
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( private RunLog $log, ?Closure $clock = null ) {
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * Missed posts on the current site, oldest first, at most LIMIT.
	 *
	 * @return array<int, array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}>
	 */
	public function find(): array {
		global $wpdb;
		$types = $this->public_types();
		$now   = ( $this->clock )();
		// A direct query: WP_Query can't order by post_date_gmt, and local dates jump at DST changes.
		$sql  = "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'future' AND post_type IN ("
			. implode( ', ', array_fill( 0, count( $types ), '%s' ) )
			. ") AND post_date_gmt > '0000-00-00 00:00:00' AND post_date_gmt < %s ORDER BY post_date_gmt ASC, ID ASC LIMIT %d";
		$args = array_merge( $types, array( gmdate( 'Y-m-d H:i:s', $now - self::GRACE_SECONDS ), self::LIMIT ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, $args ) ) );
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
	 * Publish each post that is still missed, through wp_publish_post() so the normal hooks fire.
	 *
	 * @param array<int, int> $ids Post IDs.
	 * @return array<int, array{id: int, result: string, reason: string}> One result per ID, in order.
	 */
	public function publish( array $ids ): array {
		$results = array();
		foreach ( $ids as $id ) {
			$id     = (int) $id;
			$reason = $this->why_not_missed( $id );
			if ( '' === $reason ) {
				$reason = $this->publish_one( $id );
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
	 * Why a post isn't missed now: it may have been published, deleted or rescheduled since the list was shown.
	 *
	 * @param int $id Post ID.
	 * @return string Empty when the post is missed.
	 */
	private function why_not_missed( int $id ): string {
		clean_post_cache( $id );
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post ) {
			return 'not_found';
		}
		if ( 'future' !== $post->post_status ) {
			return 'not_future';
		}
		if ( ! in_array( $post->post_type, $this->public_types(), true ) ) {
			return 'not_public';
		}
		// A zero GMT date has no real time to be late from; find() leaves it out too.
		if ( '0000-00-00 00:00:00' === $post->post_date_gmt || $this->seconds_late( $post, ( $this->clock )() ) <= self::GRACE_SECONDS ) {
			return 'not_due';
		}
		return '';
	}

	/**
	 * Publish one missed post and log it.
	 *
	 * @param int $id Post ID.
	 * @return string Empty when published; otherwise the reason it wasn't.
	 */
	private function publish_one( int $id ): string {
		$started = microtime( true );
		wp_publish_post( $id );
		// A callback on the transition hooks can stop the publish; report it rather than claim success.
		if ( 'publish' !== get_post_status( $id ) ) {
			return 'not_published';
		}
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => 'publish_future_post',
				'owner'       => 'core',
				'started_at'  => gmdate( 'Y-m-d H:i:s', (int) $started ),
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
				'status'      => 'ok',
				'context'     => 'missed_schedule',
			)
		);
		return '';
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
			'scheduled_gmt' => gmdate( 'c', $this->scheduled( $post ) ),
			'seconds_late'  => $this->seconds_late( $post, $now ),
			'edit_link'     => (string) get_edit_post_link( $post->ID, 'raw' ),
		);
	}

	/**
	 * When the post was due, as a Unix time.
	 *
	 * @param WP_Post $post Post.
	 */
	private function scheduled( WP_Post $post ): int {
		return (int) strtotime( $post->post_date_gmt . ' UTC' );
	}

	/**
	 * Seconds since the post was due.
	 *
	 * @param WP_Post $post Post.
	 * @param int     $now  Current time.
	 */
	private function seconds_late( WP_Post $post, int $now ): int {
		return $now - $this->scheduled( $post );
	}

	/**
	 * Public post type names.
	 *
	 * @return string[]
	 */
	private function public_types(): array {
		return array_values( get_post_types( array( 'public' => true ) ) );
	}
}
