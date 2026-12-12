<?php
/**
 * F7 missed schedule: find future posts whose time has passed, and publish them (SPEC §8 F7, §9 #9).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Closure;
use Performant\CronManager\Core\RunLog\RunLog;
use WP_Post;

/**
 * A post is missed when it is still `future`, belongs to a public post type, and its time is more
 * than GRACE seconds past. Publishing goes through wp_publish_post() so the normal hooks fire.
 */
final class MissedSchedule {

	// WP-Cron runs on page loads, so a few minutes late is normal, not missed (SPEC §8 F7).
	public const GRACE = 300;
	// One page for the screen; also the most POST /missed/publish takes at once.
	public const LIMIT = 100;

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
	 * @param (Closure(): int)|null $clock Current time; tests pin it. Defaults to time().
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
		$now   = ( $this->clock )();
		$posts = get_posts(
			array(
				'post_type'        => array_values( get_post_types( array( 'public' => true ) ) ),
				'post_status'      => 'future',
				'date_query'       => array(
					array(
						'column'    => 'post_date_gmt',
						'before'    => gmdate( 'Y-m-d H:i:s', $now - self::GRACE ),
						'inclusive' => false,
					),
				),
				'orderby'          => array(
					'post_date' => 'ASC',
					'ID'        => 'ASC',
				),
				'posts_per_page'   => self::LIMIT,
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);

		$items = array();
		foreach ( $posts as $post ) {
			$scheduled = $this->scheduled_at( $post );
			$items[]   = array(
				'id'            => $post->ID,
				'title'         => $post->post_title,
				'post_type'     => $post->post_type,
				'scheduled_gmt' => gmdate( 'c', $scheduled ),
				'seconds_late'  => $now - $scheduled,
				'edit_link'     => (string) get_edit_post_link( $post->ID, 'raw' ),
			);
		}
		return $items;
	}

	/**
	 * Publish each post that is still missed; skip the rest with the reason.
	 *
	 * @param int[] $ids Post ids.
	 * @return array<int, array{id: int, result: string, reason: string}>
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
	 * Check again, right before publishing: the post may have been published, edited or
	 * rescheduled since find() listed it. Empty when the post is still missed.
	 *
	 * @param int $id Post id.
	 */
	private function why_not_missed( int $id ): string {
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post ) {
			return 'not_found';
		}
		if ( 'future' !== $post->post_status ) {
			return 'not_future';
		}
		if ( ! in_array( $post->post_type, get_post_types( array( 'public' => true ) ), true ) ) {
			return 'not_public';
		}
		if ( $this->scheduled_at( $post ) >= ( $this->clock )() - self::GRACE ) {
			return 'not_due';
		}
		return '';
	}

	/**
	 * Publish one post and log it. Empty on success; a reason if the post didn't end up published
	 * (a plugin on transition_post_status can stop it).
	 *
	 * @param int $id Post id.
	 */
	private function publish_one( int $id ): string {
		$started = microtime( true );
		wp_publish_post( $id );
		if ( 'publish' !== get_post_status( $id ) ) {
			return 'publish_failed';
		}
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => 'publish_future_post',
				'owner'       => 'core',
				'started_at'  => gmdate( 'Y-m-d H:i:s', ( $this->clock )() ),
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
				'status'      => 'ok',
				'error'       => null,
				'context'     => 'missed_schedule',
			)
		);
		return '';
	}

	/**
	 * The post's scheduled time as a Unix timestamp.
	 *
	 * @param WP_Post $post Post.
	 */
	private function scheduled_at( WP_Post $post ): int {
		return (int) strtotime( $post->post_date_gmt . ' UTC' );
	}
}
