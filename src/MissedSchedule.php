<?php
/**
 * Missed schedule: find scheduled posts cron never published, and publish them (SPEC §8 F7, §9 component 9).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use WP_Post;
use WP_REST_Request;

/**
 * A post is missed when it is `future`, of a public type, and its time passed more than GRACE seconds ago.
 * Publishing goes through wp_publish_post() so every hook a normal scheduled publish fires still fires.
 */
final class MissedSchedule {

	// Cron runs on page loads, so a few minutes late is normal and not "missed" (SPEC §8 F7).
	public const GRACE = 300;
	public const LIMIT = 100;

	// The hook and owner core's own scheduled publish runs under, so the log reads the same.
	private const HOOK    = 'publish_future_post';
	private const OWNER   = 'core';
	private const CONTEXT = 'missed_schedule';

	/**
	 * Create the component.
	 *
	 * @param RunLog $log Where each publish is recorded.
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
	 * @param int|null $now Current time; defaults to time().
	 * @return array<int, array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}>
	 */
	public function find( ?int $now = null ): array {
		global $wpdb;
		$now   = $now ?? time();
		$types = $this->public_types();
		// Direct query: WP_Query sorts by local post_date, which a DST change can put out of order.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'future' AND post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND post_date_gmt < %s ORDER BY post_date_gmt ASC, ID ASC LIMIT %d',
				array_merge( $types, array( gmdate( 'Y-m-d H:i:s', $now - self::GRACE ), self::LIMIT ) )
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
	 * Publish each post that is still missed; skip the rest with a reason.
	 *
	 * @param array<int|string, mixed> $ids Post IDs.
	 * @param int|null                 $now Current time; defaults to time().
	 * @return array<int, array{id: int, status: string, reason: string}>
	 */
	public function publish( array $ids, ?int $now = null ): array {
		$now     = $now ?? time();
		$results = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			$reason = $this->why_not_missed( $id, $now );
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
	 * Check a post again just before publishing: it may have been published or edited since find().
	 *
	 * @param int $id  Post ID.
	 * @param int $now Current time.
	 * @return string Empty when the post is missed, otherwise the reason it isn't.
	 */
	private function why_not_missed( int $id, int $now ): string {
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
		if ( $this->scheduled_at( $post ) >= $now - self::GRACE ) {
			return 'not_due';
		}
		return '';
	}

	/**
	 * Publish one post and log it.
	 *
	 * @param int $id Post ID.
	 * @return string Empty when published, `publish_failed` when a callback kept the post from publishing.
	 */
	private function publish_one( int $id ): string {
		$started = microtime( true );
		wp_publish_post( $id );
		$published = 'publish' === get_post_status( $id );
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => self::HOOK,
				'owner'       => self::OWNER,
				'started_at'  => gmdate( 'Y-m-d H:i:s', (int) $started ),
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
				'status'      => $published ? 'ok' : 'failed',
				'error'       => $published ? null : sprintf( 'Post %d is still not published.', $id ),
				'context'     => self::CONTEXT,
			)
		);
		return $published ? '' : 'publish_failed';
	}

	/**
	 * Shape one missed post for the screen.
	 *
	 * @param WP_Post $post Post.
	 * @param int     $now  Current time.
	 * @return array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}
	 */
	private function present( WP_Post $post, int $now ): array {
		$scheduled = $this->scheduled_at( $post );
		return array(
			'id'            => $post->ID,
			'title'         => get_the_title( $post ),
			'post_type'     => $post->post_type,
			'scheduled_gmt' => gmdate( 'c', $scheduled ),
			'seconds_late'  => $now - $scheduled,
			'edit_link'     => (string) get_edit_post_link( $post->ID, 'raw' ),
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

	/**
	 * Names of the public post types.
	 *
	 * @return string[]
	 */
	private function public_types(): array {
		return array_values( get_post_types( array( 'public' => true ) ) );
	}
}
