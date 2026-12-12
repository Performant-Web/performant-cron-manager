<?php
/**
 * Missed-schedule posts (SPEC §8 F7, §9 component 9).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use Throwable;
use WP_Post;
use WP_Query;
use WP_REST_Request;

/**
 * Finds posts of any public type stuck in `future` past their date, and publishes them through
 * core's own cron callback, so every hook fires as on a normal scheduled publish (SPEC §12 P6).
 * GET /missed lists them; POST /missed/publish publishes up to 50, one run-log row each.
 */
final class MissedSchedule {

	public const PER_PAGE = 50;

	// The hook core schedules for each future post; its callback is check_and_publish_future_post().
	private const HOOK    = 'publish_future_post';
	private const CONTEXT = 'missed_publish';

	/**
	 * Create the component.
	 *
	 * @param RunLog $log Run log, one row per published post.
	 */
	public function __construct( private RunLog $log ) {}

	/**
	 * Add the routes to the REST base.
	 *
	 * @param Rest $rest REST base.
	 */
	public function add_to( Rest $rest ): void {
		$rest->route(
			'/missed',
			'GET',
			'manage_options',
			fn( WP_REST_Request $request ): array => $this->find( max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) ) ),
			array(
				'page' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			)
		);
		$rest->route(
			'/missed/publish',
			'POST',
			'manage_options',
			fn( WP_REST_Request $request ): array => $this->publish( array_map( 'intval', (array) $request->get_param( 'ids' ) ) ),
			array(
				'ids' => array(
					'type'     => 'array',
					'required' => true,
					'minItems' => 1,
					'maxItems' => self::PER_PAGE,
					'items'    => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			)
		);
	}

	/**
	 * One page of missed posts, oldest first, with the total.
	 *
	 * @param int $page Page, from 1.
	 * @return array{total: int, posts: array<int, array<string, mixed>>}
	 */
	public function find( int $page = 1 ): array {
		$query = new WP_Query(
			array(
				'post_type'              => array_values( get_post_types( array( 'public' => true ) ) ),
				'post_status'            => 'future',
				'date_query'             => array(
					array(
						'column'    => 'post_date_gmt',
						'before'    => gmdate( 'Y-m-d H:i:s', $this->cutoff() ),
						'inclusive' => false,
					),
				),
				'orderby'                => 'date',
				'order'                  => 'ASC',
				'posts_per_page'         => self::PER_PAGE,
				'paged'                  => max( 1, $page ),
				'ignore_sticky_posts'    => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		$now   = time();
		$posts = array();
		foreach ( (array) $query->posts as $post ) {
			if ( $post instanceof WP_Post ) {
				$posts[] = $this->present( $post, $now );
			}
		}
		return array(
			'total' => (int) $query->found_posts,
			'posts' => $posts,
		);
	}

	/**
	 * Publish each missed post, once. Anything not missed (gone, already published, not public,
	 * not late enough) is skipped and reported, never an error: another request may have published it.
	 *
	 * @param int[] $ids Post ids.
	 * @return array{published: array<int, array{id: int, title: string}>, skipped: array<int, array{id: int, reason: string}>}
	 */
	public function publish( array $ids ): array {
		$result = array(
			'published' => array(),
			'skipped'   => array(),
		);
		foreach ( array_unique( $ids ) as $id ) {
			$post   = get_post( $id );
			$reason = $post instanceof WP_Post ? $this->not_missed( $post ) : __( 'This post no longer exists.', 'performant-cron-manager' );
			if ( '' !== $reason || ! $post instanceof WP_Post ) {
				$result['skipped'][] = array(
					'id'     => $id,
					'reason' => $reason,
				);
				continue;
			}
			$error = $this->publish_one( $post );
			if ( '' === $error ) {
				$result['published'][] = array(
					'id'    => $id,
					'title' => $this->title( $post ),
				);
			} else {
				$result['skipped'][] = array(
					'id'     => $id,
					'reason' => $error,
				);
			}
		}
		return $result;
	}

	/**
	 * Publish one post through core's callback and log it. Empty string on success, else why not.
	 *
	 * @param WP_Post $post A missed post.
	 */
	private function publish_one( WP_Post $post ): string {
		$started = microtime( true );
		$error   = '';
		try {
			check_and_publish_future_post( $post );
		} catch ( Throwable $e ) {
			$error = sprintf( '%s (%s:%d)', $e->getMessage(), basename( $e->getFile() ), $e->getLine() );
		}
		if ( '' === $error && 'publish' !== get_post_status( $post->ID ) ) {
			$error = __( 'WordPress did not publish this post.', 'performant-cron-manager' );
		}
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => self::HOOK,
				'owner'       => 'core',
				'started_at'  => gmdate( 'Y-m-d H:i:s', (int) $started ),
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
				'status'      => '' === $error ? 'ok' : 'failed',
				'error'       => '' === $error ? null : $error,
				'context'     => self::CONTEXT,
			)
		);
		return $error;
	}

	/**
	 * Why a post isn't a missed post, or an empty string when it is. The same rules as find().
	 *
	 * @param WP_Post $post Post.
	 */
	private function not_missed( WP_Post $post ): string {
		if ( 'future' !== $post->post_status ) {
			return __( 'This post is no longer scheduled; it may already be published.', 'performant-cron-manager' );
		}
		if ( ! in_array( $post->post_type, get_post_types( array( 'public' => true ) ), true ) ) {
			return __( 'This post type is not public.', 'performant-cron-manager' );
		}
		if ( $this->scheduled( $post ) >= $this->cutoff() ) {
			return __( 'This post is not late yet.', 'performant-cron-manager' );
		}
		return '';
	}

	/**
	 * Posts scheduled before this moment are missed: the same grace as overdue events, because
	 * a healthy WP-Cron runs on page loads and is always a little late.
	 */
	private function cutoff(): int {
		return time() - CronReader::overdue_grace();
	}

	/**
	 * The scheduled time as a timestamp.
	 *
	 * @param WP_Post $post Post.
	 */
	private function scheduled( WP_Post $post ): int {
		return (int) strtotime( $post->post_date_gmt . ' UTC' );
	}

	/**
	 * The raw title, or a placeholder. The screen inserts it as text, so it isn't escaped here.
	 *
	 * @param WP_Post $post Post.
	 */
	private function title( WP_Post $post ): string {
		return '' !== $post->post_title ? $post->post_title : __( '(no title)', 'performant-cron-manager' );
	}

	/**
	 * Shape one post for the screen: dates in the site timezone, as the Events tab shows them.
	 *
	 * @param WP_Post $post Post.
	 * @param int     $now  Current time.
	 * @return array<string, mixed>
	 */
	private function present( WP_Post $post, int $now ): array {
		$scheduled = $this->scheduled( $post );
		$type      = get_post_type_object( $post->post_type );
		return array(
			'id'                 => $post->ID,
			'title'              => $this->title( $post ),
			'post_type'          => $post->post_type,
			'post_type_label'    => $type ? (string) $type->labels->singular_name : $post->post_type,
			'scheduled'          => $scheduled,
			'scheduled_local'    => wp_date( 'Y-m-d H:i:s T', $scheduled ),
			/* translators: %s: time span such as "5 minutes". */
			'scheduled_relative' => sprintf( __( '%s ago', 'performant-cron-manager' ), human_time_diff( $scheduled, $now ) ),
			'edit_link'          => (string) get_edit_post_link( $post->ID, 'raw' ),
		);
	}
}
