<?php
/**
 * Missed schedule: find and publish `future` posts whose time has passed (SPEC §8 F7, §9 component 9).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use WP_Post;
use WP_REST_Request;

/**
 * Finds missed posts of every public post type and publishes them through wp_publish_post().
 */
final class MissedSchedule {

	public const GRACE_SECONDS = 300;
	public const MAX_ITEMS     = 100;
	private const CONTEXT      = 'missed_schedule';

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
			fn( WP_REST_Request $request ) => $this->publish( array_map( 'intval', (array) $request->get_param( 'ids' ) ) ),
			array(
				'ids' => array(
					'type'     => 'array',
					'required' => true,
					'minItems' => 1,
					'maxItems' => self::MAX_ITEMS,
					'items'    => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			)
		);
	}

	/**
	 * Missed posts of the current site, oldest first, at most 100.
	 *
	 * @param int $now Current time (tests pass a fixed one); 0 for time().
	 * @return array<int, array{id: int, title: string, post_type: string, scheduled_at: string, seconds_late: int, edit_link: string}>
	 */
	public function find( int $now = 0 ): array {
		$now   = $now ? $now : time();
		$posts = get_posts(
			array(
				'post_type'        => $this->public_types(),
				'post_status'      => 'future',
				'numberposts'      => self::MAX_ITEMS,
				'orderby'          => 'post_date_gmt',
				'order'            => 'ASC',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'date_query'       => array(
					array(
						'column' => 'post_date_gmt',
						'before' => gmdate( 'Y-m-d H:i:s', $now - self::GRACE_SECONDS ),
					),
				),
			)
		);

		$items = array();
		foreach ( $posts as $post ) {
			$scheduled = $this->scheduled_at( $post );
			$items[]   = array(
				'id'           => $post->ID,
				'title'        => get_the_title( $post ),
				'post_type'    => $post->post_type,
				'scheduled_at' => gmdate( 'c', $scheduled ),
				'seconds_late' => $now - $scheduled,
				'edit_link'    => (string) get_edit_post_link( $post->ID, 'raw' ),
			);
		}
		return $items;
	}

	/**
	 * Publish each post that is still missed; skip (with a reason) any that is not.
	 *
	 * @param int[] $ids Post ids.
	 * @param int   $now Current time (tests pass a fixed one); 0 for time().
	 * @return array<int, array{id: int, status: string, reason: string}>
	 */
	public function publish( array $ids, int $now = 0 ): array {
		$now     = $now ? $now : time();
		$results = array();
		foreach ( $ids as $id ) {
			$id      = (int) $id;
			$reason  = $this->skip_reason( get_post( $id ), $now );
			$started = microtime( true );
			if ( '' === $reason ) {
				wp_publish_post( $id );
			}
			if ( '' === $reason && 'publish' !== get_post_status( $id ) ) {
				$reason = __( 'WordPress could not publish the post.', 'performant-cron-manager' );
			}
			if ( '' !== $reason ) {
				$results[] = array(
					'id'     => $id,
					'status' => 'skipped',
					'reason' => $reason,
				);
				continue;
			}
			$this->record( $started );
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
	 * @param WP_Post|null $post Post.
	 * @param int          $now  Current time.
	 */
	private function skip_reason( ?WP_Post $post, int $now ): string {
		if ( ! $post ) {
			return __( 'The post no longer exists.', 'performant-cron-manager' );
		}
		if ( 'future' !== $post->post_status ) {
			return __( 'The post is no longer scheduled.', 'performant-cron-manager' );
		}
		if ( ! in_array( $post->post_type, $this->public_types(), true ) ) {
			return __( 'The post type is not public.', 'performant-cron-manager' );
		}
		if ( $now - $this->scheduled_at( $post ) <= self::GRACE_SECONDS ) {
			return __( 'The post is not late any more.', 'performant-cron-manager' );
		}
		return '';
	}

	/**
	 * Write one run-log row for a published post.
	 *
	 * @param float $started Start time.
	 */
	private function record( float $started ): void {
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => 'publish_future_post',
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
	 * Scheduled time as a Unix timestamp.
	 *
	 * @param WP_Post $post Post.
	 */
	private function scheduled_at( WP_Post $post ): int {
		return (int) strtotime( $post->post_date_gmt . ' UTC' );
	}

	/**
	 * Names of every public post type.
	 *
	 * @return string[]
	 */
	private function public_types(): array {
		return array_values( get_post_types( array( 'public' => true ) ) );
	}
}
