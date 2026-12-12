<?php
/**
 * F7 missed schedule: find future posts whose publish time passed without cron running, and publish them (SPEC §8 F7, §9 component 9).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use WP_Post;
use WP_REST_Request;

/**
 * Lists `future` posts of public post types that are more than five minutes late, and publishes the ones asked for
 * through wp_publish_post, so the normal hooks fire. Every publish is logged; nothing is published by a GET.
 */
final class MissedSchedule {

	public const GRACE_SECONDS = 300;
	public const MAX_RESULTS   = 100;
	public const CONTEXT       = 'missed_schedule';
	private const HOOK         = 'publish_future_post';

	/**
	 * Create the component.
	 *
	 * @param RunLog   $log Where each publish is recorded.
	 * @param int|null $now Current time; null means time(). Tests pass a fixed time so the boundary is exact.
	 */
	public function __construct( private RunLog $log, private ?int $now = null ) {}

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
			fn( WP_REST_Request $request ) => $this->publish( array_map( 'intval', (array) $request->get_param( 'ids' ) ) ),
			array(
				'ids' => array(
					'type'     => 'array',
					'required' => true,
					'minItems' => 1,
					'maxItems' => self::MAX_RESULTS,
					'items'    => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			)
		);
	}

	/**
	 * Missed posts of every public post type, oldest first, at most MAX_RESULTS.
	 *
	 * @return array<int, array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}>
	 */
	public function find(): array {
		$posts = get_posts(
			array(
				'post_type'              => $this->public_types(),
				'post_status'            => 'future',
				'posts_per_page'         => self::MAX_RESULTS,
				'orderby'                => 'date',
				'order'                  => 'ASC',
				'date_query'             => array(
					array(
						'column'    => 'post_date_gmt',
						'before'    => gmdate( 'Y-m-d H:i:s', $this->current_time() - self::GRACE_SECONDS ),
						'inclusive' => false,
					),
				),
				'ignore_sticky_posts'    => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		return array_map( fn( WP_Post $post ) => $this->present( $post ), $posts );
	}

	/**
	 * Publish each id that is still a missed future post of a public type. Each id gets one result, in order.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int, array{id: int, status: string, reason: string|null}>
	 */
	public function publish( array $ids ): array {
		$results = array();
		foreach ( $ids as $id ) {
			$id     = (int) $id;
			$reason = $this->why_not_missed( $id );
			if ( null !== $reason ) {
				$results[] = array(
					'id'     => $id,
					'status' => 'skipped',
					'reason' => $reason,
				);
				continue;
			}

			$started = microtime( true );
			wp_publish_post( $id );
			if ( 'publish' !== get_post_status( $id ) ) {
				$results[] = array(
					'id'     => $id,
					'status' => 'skipped',
					'reason' => __( 'WordPress did not publish it.', 'performant-cron-manager' ),
				);
				continue;
			}
			$this->log_publish( $started );
			$results[] = array(
				'id'     => $id,
				'status' => 'published',
				'reason' => null,
			);
		}
		return $results;
	}

	/**
	 * Why a post is not (any longer) a missed post, or null when it is one.
	 *
	 * @param int $id Post ID.
	 */
	private function why_not_missed( int $id ): ?string {
		$post = get_post( $id );
		if ( ! $post ) {
			return __( 'The post no longer exists.', 'performant-cron-manager' );
		}
		if ( 'future' !== $post->post_status ) {
			/* translators: %s: the post's current status, such as "publish". */
			return sprintf( __( 'It is no longer scheduled (status: %s).', 'performant-cron-manager' ), $post->post_status );
		}
		if ( ! in_array( $post->post_type, $this->public_types(), true ) ) {
			return __( 'Its post type is not public.', 'performant-cron-manager' );
		}
		if ( $this->scheduled_time( $post ) >= $this->current_time() - self::GRACE_SECONDS ) {
			return __( 'It is not late enough to count as missed.', 'performant-cron-manager' );
		}
		return null;
	}

	/**
	 * Fill one item for the screen and the API.
	 *
	 * @param WP_Post $post A future post.
	 * @return array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}
	 */
	private function present( WP_Post $post ): array {
		$scheduled = $this->scheduled_time( $post );
		return array(
			'id'            => $post->ID,
			'title'         => get_the_title( $post ),
			'post_type'     => $post->post_type,
			'scheduled_gmt' => gmdate( DATE_ATOM, $scheduled ),
			'seconds_late'  => $this->current_time() - $scheduled,
			'edit_link'     => (string) get_edit_post_link( $post->ID, 'raw' ),
		);
	}

	/**
	 * Write the run-log row for one publish. The log has no post column, so the post is named in the results only.
	 *
	 * @param float $started Start time, from microtime().
	 */
	private function log_publish( float $started ): void {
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
	}

	/**
	 * The GMT timestamp a post was scheduled for.
	 *
	 * @param WP_Post $post Post.
	 */
	private function scheduled_time( WP_Post $post ): int {
		return (int) get_post_time( 'U', true, $post );
	}

	/**
	 * Names of every public post type.
	 *
	 * @return string[]
	 */
	private function public_types(): array {
		return array_values( get_post_types( array( 'public' => true ) ) );
	}

	/**
	 * The current time, or the fixed one a test passed in.
	 */
	private function current_time(): int {
		return $this->now ?? time();
	}
}
