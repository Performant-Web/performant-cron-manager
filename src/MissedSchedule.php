<?php
/**
 * F7 missed schedule: find `future` posts whose time has passed and publish them (SPEC §8 F7, §9 #9).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Closure;
use Performant\CronManager\Core\RunLog\RunLog;
use WP_Post;

/**
 * A post is missed when it is still `future`, of a public type, and more than GRACE seconds late.
 * Publishing goes through wp_publish_post() so every normal hook fires, and is logged.
 */
final class MissedSchedule {

	// WP-Cron runs on page loads, so a post a few minutes late is normal (SPEC F7: "more than 5 minutes").
	public const GRACE = 300;
	public const LIMIT = 100;

	private const HOOK    = 'publish_future_post';
	private const CONTEXT = 'missed_schedule';

	/**
	 * Returns the current Unix time.
	 *
	 * @var Closure
	 */
	private Closure $clock;

	/**
	 * Create the component.
	 *
	 * @param RunLog       $log   Where each publish is logged.
	 * @param Closure|null $clock Returns the current Unix time; time() when null.
	 */
	public function __construct( private RunLog $log, ?Closure $clock = null ) {
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * Missed posts of the current site, oldest first, at most LIMIT.
	 *
	 * @return array<int, array{id: int, title: string, post_type: string, scheduled_at: string, seconds_late: int, edit_link: string}>
	 */
	public function find(): array {
		$now   = ( $this->clock )();
		$posts = get_posts(
			array(
				'post_type'              => array_values( get_post_types( array( 'public' => true ) ) ),
				'post_status'            => 'future',
				'date_query'             => array(
					array(
						'column'    => 'post_date_gmt',
						'before'    => gmdate( 'Y-m-d H:i:s', $now - self::GRACE ),
						'inclusive' => false,
					),
				),
				// post_date, not post_date_gmt (WP_Query can't order by it): the same order except across a DST change.
				'orderby'                => array(
					'date' => 'ASC',
					'ID'   => 'ASC',
				),
				'posts_per_page'         => self::LIMIT,
				'suppress_filters'       => true,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		return array_map( fn( WP_Post $post ): array => $this->present( $post, $now ), $posts );
	}

	/**
	 * Publish each post that is still missed; skip the others with a reason.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int, array{id: int, status: string, reason: string}> One result per ID, in order.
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
				'status' => '' === $reason ? 'published' : 'skipped',
				'reason' => $reason,
			);
		}
		return $results;
	}

	/**
	 * Why a post isn't missed (anymore), or '' when it is. Read fresh: it may have changed since find().
	 *
	 * @param int $id Post ID.
	 */
	private function why_not_missed( int $id ): string {
		clean_post_cache( $id );
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post ) {
			return 'not_found';
		}
		if ( 'future' !== $post->post_status ) {
			return 'not_scheduled';
		}
		if ( ! in_array( $post->post_type, get_post_types( array( 'public' => true ) ), true ) ) {
			return 'not_public';
		}
		if ( ( $this->clock )() - $this->scheduled_at( $post ) <= self::GRACE ) {
			return 'not_missed';
		}
		return '';
	}

	/**
	 * Publish through wp_publish_post() and log it. '' on success, else the reason.
	 *
	 * @param int $id Post ID of a missed post.
	 */
	private function publish_one( int $id ): string {
		$started = microtime( true );
		wp_publish_post( $id );
		if ( 'publish' !== get_post_status( $id ) ) {
			// A callback on the publish hooks changed the status again.
			return 'not_published';
		}
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => self::HOOK,
				'owner'       => 'core',
				'started_at'  => gmdate( 'Y-m-d H:i:s', (int) $started ),
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
				'status'      => 'ok',
				'error'       => null,
				'context'     => self::CONTEXT,
			)
		);
		return '';
	}

	/**
	 * Shape one missed post for the screen.
	 *
	 * @param WP_Post $post Post.
	 * @param int     $now  Current time.
	 * @return array{id: int, title: string, post_type: string, scheduled_at: string, seconds_late: int, edit_link: string}
	 */
	private function present( WP_Post $post, int $now ): array {
		$scheduled = $this->scheduled_at( $post );
		return array(
			'id'           => $post->ID,
			'title'        => $post->post_title,
			'post_type'    => $post->post_type,
			'scheduled_at' => gmdate( 'Y-m-d\TH:i:s\Z', $scheduled ),
			'seconds_late' => $now - $scheduled,
			'edit_link'    => (string) get_edit_post_link( $post, 'raw' ),
		);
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
