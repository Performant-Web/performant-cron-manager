<?php
/**
 * Missed schedule: find and publish `future` posts whose time has passed (SPEC §8 F7, §9 component 9).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Core\Rest\Rest;
use WP_Post;
use WP_REST_Request;

/**
 * Finds missed posts of every public post type and publishes them through wp_publish_post(),
 * so the normal hooks fire. Works on the current site only.
 */
final class MissedSchedule {

	/**
	 * A post is missed only when it is more than this many seconds late.
	 */
	public const GRACE_SECONDS = 300;

	/**
	 * Most posts found, and most ids one publish request takes.
	 */
	public const LIMIT = 100;

	private const HOOK    = 'publish_future_post';
	private const CONTEXT = 'missed_schedule';

	/**
	 * Create the component.
	 *
	 * @param RunLog $log Run log.
	 */
	public function __construct( private RunLog $log ) {}

	/**
	 * Add the routes to the REST base.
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
	 * Missed posts, oldest first.
	 *
	 * @param int|null $now Current time (Unix); defaults to time().
	 * @return array<int, array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}>
	 */
	public function find( ?int $now = null ): array {
		global $wpdb;
		$now          = $now ?? time();
		$types        = $this->public_types();
		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		// Ordered by post_date_gmt, which WP_Query can't do; the ids come from our own prepared query.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'future' AND post_type IN ({$placeholders}) AND post_date_gmt < %s ORDER BY post_date_gmt ASC, ID ASC LIMIT %d",
				array_merge( $types, array( gmdate( 'Y-m-d H:i:s', $now - self::GRACE_SECONDS ), self::LIMIT ) )
			)
		);

		$items = array();
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( $post ) {
				$items[] = $this->present( $post, $now );
			}
		}
		return $items;
	}

	/**
	 * Publish the given posts, re-checking each one first.
	 *
	 * @param int[]    $ids Post ids.
	 * @param int|null $now Current time (Unix); defaults to time().
	 * @return array<int, array{id: int, status: string, reason: string}>
	 */
	public function publish( array $ids, ?int $now = null ): array {
		$now     = $now ?? time();
		$results = array();
		foreach ( array_slice( array_unique( array_map( 'intval', $ids ) ), 0, self::LIMIT ) as $id ) {
			$reason = $this->skip_reason( get_post( $id ), $now );
			if ( '' !== $reason ) {
				$results[] = array(
					'id'     => $id,
					'status' => 'skipped',
					'reason' => $reason,
				);
				continue;
			}
			wp_publish_post( $id );
			$this->log_published();
			$results[] = array(
				'id'     => $id,
				'status' => 'published',
				'reason' => '',
			);
		}
		return $results;
	}

	/**
	 * Why a post can't be published now; empty when it can.
	 *
	 * @param WP_Post|null $post Post, if it exists.
	 * @param int          $now  Current time.
	 */
	private function skip_reason( ?WP_Post $post, int $now ): string {
		if ( ! $post ) {
			return 'not_found';
		}
		if ( 'future' !== $post->post_status ) {
			return 'not_future';
		}
		if ( ! in_array( $post->post_type, $this->public_types(), true ) ) {
			return 'not_public_type';
		}
		return $this->seconds_late( $post, $now ) > self::GRACE_SECONDS ? '' : 'not_missed';
	}

	/**
	 * Write one run-log row for a published post.
	 */
	private function log_published(): void {
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => self::HOOK,
				'owner'       => 'core',
				'started_at'  => gmdate( 'Y-m-d H:i:s' ),
				'duration_ms' => 0,
				'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
				'status'      => 'ok',
				'error'       => null,
				'context'     => self::CONTEXT,
			)
		);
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
	 * Seconds between the post's scheduled time (GMT) and now.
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
			'scheduled_gmt' => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $post->post_date_gmt . ' UTC' ) ),
			'seconds_late'  => $this->seconds_late( $post, $now ),
			'edit_link'     => (string) get_edit_post_link( $post, 'raw' ),
		);
	}
}
