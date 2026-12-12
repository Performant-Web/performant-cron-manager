<?php
/**
 * SPEC §8 F7, §9 component 9: find scheduled posts that cron missed, and publish them through WordPress.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\RunLog\RunLog;
use WP_Post;
use WP_Query;

/**
 * Finds `future` posts more than GRACE_SECONDS past their time, and publishes them with wp_publish_post()
 * so the normal hooks fire. Every publish is logged.
 */
final class MissedSchedule {

	/** A post is missed when it is more than this many seconds past its scheduled time. */
	public const GRACE_SECONDS = 300;

	/** Most posts one find() or publish() call handles. */
	public const LIMIT = 100;

	private const LOG_HOOK    = 'publish_future_post';
	private const LOG_OWNER   = 'core';
	private const LOG_CONTEXT = 'missed_schedule';

	/**
	 * Create the finder.
	 *
	 * @param RunLog $log Run log for the publishes.
	 */
	public function __construct( private RunLog $log ) {}

	/**
	 * Missed posts of every public post type, oldest first, at most LIMIT.
	 *
	 * The query returns the oldest future posts first. Missed posts are the oldest ones, so they form
	 * a prefix of that list and the LIMIT is exact without a date filter.
	 *
	 * @param int|null $now Current time (tests pass a fixed one); null means time().
	 * @return array<int, array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}>
	 */
	public function find( ?int $now = null ): array {
		$now   = $now ?? time();
		$query = new WP_Query(
			array(
				'post_type'           => $this->public_types(),
				'post_status'         => 'future',
				'orderby'             => 'post_date_gmt',
				'order'               => 'ASC',
				'posts_per_page'      => self::LIMIT,
				'no_found_rows'       => true,
				'ignore_sticky_posts' => true,
			)
		);

		// WP_Query types ->posts loosely; this typed copy keeps PHPStan on the posts.
		/**
		 * The oldest future posts, oldest first.
		 *
		 * @var WP_Post[] $posts
		 */
		$posts  = $query->posts;
		$missed = array();
		foreach ( $posts as $post ) {
			$late = $this->seconds_late( $post, $now );
			if ( $late > self::GRACE_SECONDS ) {
				$missed[] = $this->present( $post, $late );
			}
		}
		return $missed;
	}

	/**
	 * Publish the given posts. Each id is checked again first: a post published or edited since the list
	 * was shown is skipped, with the reason.
	 *
	 * @param array<int, int> $ids Post ids.
	 * @param int|null        $now Current time (tests pass a fixed one); null means time().
	 * @return array<int, array{id: int, status: string, reason?: string}>
	 */
	public function publish( array $ids, ?int $now = null ): array {
		$now     = $now ?? time();
		$run_id  = bin2hex( random_bytes( 8 ) );
		$results = array();
		foreach ( $ids as $id ) {
			$results[] = $this->publish_one( (int) $id, $now, $run_id );
		}
		return $results;
	}

	/**
	 * Check one post, publish it, and log it.
	 *
	 * @param int    $id     Post id.
	 * @param int    $now    Current time.
	 * @param string $run_id Id shared by one publish() call.
	 * @return array{id: int, status: string, reason?: string}
	 */
	private function publish_one( int $id, int $now, string $run_id ): array {
		$post   = get_post( $id );
		$reason = $this->skip_reason( $post, $now );
		if ( null !== $reason || ! $post instanceof WP_Post ) {
			return array(
				'id'     => $id,
				'status' => 'skipped',
				'reason' => $reason ?? 'not_found',
			);
		}

		$started = microtime( true );
		wp_publish_post( $post ); // Returns nothing, so the result is read back below.
		if ( 'publish' !== get_post_status( $id ) ) {
			return array(
				'id'     => $id,
				'status' => 'skipped',
				'reason' => 'publish_failed',
			);
		}

		$this->log->record(
			array(
				'run_id'      => $run_id,
				'hook'        => self::LOG_HOOK,
				'owner'       => self::LOG_OWNER,
				'started_at'  => gmdate( 'Y-m-d H:i:s', (int) $started ),
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
				'status'      => 'ok',
				'error'       => null,
				'context'     => self::LOG_CONTEXT,
			)
		);
		return array(
			'id'     => $id,
			'status' => 'published',
		);
	}

	/**
	 * Why a post may not be published now, or null when it is a missed future post.
	 *
	 * @param WP_Post|null $post Post, or null when it doesn't exist.
	 * @param int          $now  Current time.
	 */
	private function skip_reason( ?WP_Post $post, int $now ): ?string {
		if ( ! $post instanceof WP_Post ) {
			return 'not_found';
		}
		if ( 'future' !== $post->post_status ) {
			return 'not_future';
		}
		if ( ! in_array( $post->post_type, $this->public_types(), true ) ) {
			return 'not_public_type';
		}
		if ( $this->seconds_late( $post, $now ) <= self::GRACE_SECONDS ) {
			return 'not_missed';
		}
		return null;
	}

	/**
	 * Names of the public post types.
	 *
	 * @return string[]
	 */
	private function public_types(): array {
		return array_values( get_post_types( array( 'public' => true ) ) );
	}

	/**
	 * Seconds between the scheduled time (GMT) and now.
	 *
	 * @param WP_Post $post Post.
	 * @param int     $now  Current time.
	 */
	private function seconds_late( WP_Post $post, int $now ): int {
		return $now - (int) strtotime( $post->post_date_gmt . ' GMT' );
	}

	/**
	 * One item for the screen and the REST response.
	 *
	 * @param WP_Post $post Post.
	 * @param int     $late Seconds late.
	 * @return array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}
	 */
	private function present( WP_Post $post, int $late ): array {
		$title = get_the_title( $post );
		return array(
			'id'            => (int) $post->ID,
			'title'         => '' === $title ? __( '(no title)', 'performant-cron-manager' ) : $title,
			'post_type'     => $post->post_type,
			'scheduled_gmt' => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $post->post_date_gmt . ' GMT' ) ),
			'seconds_late'  => $late,
			'edit_link'     => (string) get_edit_post_link( $post->ID, 'raw' ),
		);
	}
}
