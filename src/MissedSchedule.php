<?php
/**
 * Missed schedule (SPEC §8 F7, §9 component 9): find `future` posts whose publish event never ran, and publish them.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use WP_Post;
use WP_REST_Request;

/**
 * Finds missed posts of every public post type on the current site, and publishes them through
 * wp_publish_post() so the normal hooks fire, as core's own publish_future_post event would.
 */
final class MissedSchedule {

	// Core's cron publishes a scheduled post on time; a few minutes' slack keeps a busy cron from looking broken.
	public const GRACE_SECONDS = 300;
	public const LIMIT         = 100;
	private const HOOK         = 'publish_future_post';
	private const CONTEXT      = 'missed_schedule';

	/**
	 * Create the component.
	 *
	 * @param RunLog $log Where each published post is recorded.
	 */
	public function __construct( private RunLog $log ) {}

	/**
	 * Add GET /missed and POST /missed/publish.
	 *
	 * @param Rest $rest REST base.
	 */
	public function add_to( Rest $rest ): void {
		$rest->route( '/missed', 'GET', 'manage_options', fn() => $this->find() );
		$rest->route(
			'/missed/publish',
			'POST',
			'manage_options',
			fn( WP_REST_Request $request ) => $this->publish( (array) $request->get_param( 'ids' ) ),
			array(
				'ids' => array(
					'type'     => 'array',
					'required' => true,
					'minItems' => 1,
					'maxItems' => self::LIMIT,
					'items'    => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			)
		);
	}

	/**
	 * Missed posts on the current site, oldest first, at most LIMIT.
	 *
	 * @return array<int, array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}>
	 */
	public function find(): array {
		global $wpdb;
		$types = $this->public_types();
		if ( ! $types ) {
			return array();
		}
		$now = time();
		// Direct query: WP_Query can't order by post_date_gmt, and the local post_date jumps at DST changes.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE post_status = 'future'
				AND post_type IN (" . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ")
				AND post_date_gmt > '0000-00-00 00:00:00' AND post_date_gmt < %s
				ORDER BY post_date_gmt ASC, ID ASC LIMIT %d",
				...array_merge( $types, array( gmdate( 'Y-m-d H:i:s', $now - self::GRACE_SECONDS ), self::LIMIT ) )
			)
		);
		// phpcs:enable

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
	 * Publish each post that is still missed; skip the rest with a reason (the list on screen may be stale).
	 *
	 * @param array<int|string, mixed> $ids Post IDs.
	 * @return array<int, array{id: int, status: string, reason: string}> Status published or skipped; reason not_found,
	 *                                                                   not_scheduled, not_public, not_due or publish_failed.
	 */
	public function publish( array $ids ): array {
		$results = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			$reason    = $this->publish_one( $id );
			$results[] = array(
				'id'     => $id,
				'status' => '' === $reason ? 'published' : 'skipped',
				'reason' => $reason,
			);
		}
		return $results;
	}

	/**
	 * Check one post again and publish it. Empty string when published, otherwise why not.
	 *
	 * @param int $id Post ID.
	 */
	private function publish_one( int $id ): string {
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post ) {
			return 'not_found';
		}
		$reason = $this->why_not_missed( $post, time() );
		if ( '' !== $reason ) {
			return $reason;
		}

		$started = microtime( true );
		wp_publish_post( $post );
		if ( 'publish' !== get_post_status( $id ) ) {
			return 'publish_failed';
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
				'context'     => self::CONTEXT,
			)
		);
		return '';
	}

	/**
	 * Why a post isn't a missed post (same rules as find()), or an empty string if it is.
	 *
	 * @param WP_Post $post Post.
	 * @param int     $now  Current time.
	 */
	private function why_not_missed( WP_Post $post, int $now ): string {
		if ( 'future' !== $post->post_status ) {
			return 'not_scheduled';
		}
		if ( ! in_array( $post->post_type, $this->public_types(), true ) ) {
			return 'not_public';
		}
		if ( $this->seconds_late( $post, $now ) <= self::GRACE_SECONDS ) {
			return 'not_due';
		}
		return '';
	}

	/**
	 * Public post types.
	 *
	 * @return string[]
	 */
	private function public_types(): array {
		return array_values( get_post_types( array( 'public' => true ) ) );
	}

	/**
	 * Seconds since the post's scheduled time (negative while it is still to come).
	 *
	 * @param WP_Post $post Post.
	 * @param int     $now  Current time.
	 */
	private function seconds_late( WP_Post $post, int $now ): int {
		return $now - (int) strtotime( $post->post_date_gmt . ' UTC' );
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
			'title'         => get_the_title( $post ),
			'post_type'     => $post->post_type,
			'scheduled_gmt' => gmdate( 'c', (int) strtotime( $post->post_date_gmt . ' UTC' ) ),
			'seconds_late'  => $this->seconds_late( $post, $now ),
			'edit_link'     => (string) get_edit_post_link( $post->ID, 'raw' ),
		);
	}
}
