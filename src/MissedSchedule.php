<?php
/**
 * F7 missed schedule (SPEC §8 F7, §9 component 9): posts still "scheduled" long after their time, found and published.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use WP_Post;
use WP_REST_Request;

/**
 * GET /missed and POST /missed/publish. A post is missed when its status is future and its date is more than LATE_AFTER seconds past.
 */
final class MissedSchedule {

	// A cron run that is five minutes late is a problem; a post due one second ago is not.
	public const LATE_AFTER = 300;
	public const LIMIT      = 100;

	private const LOG_HOOK    = 'publish_future_post';
	private const LOG_OWNER   = 'core';
	private const LOG_CONTEXT = 'missed_schedule';

	/**
	 * Create the service.
	 *
	 * @param RunLog $log Where each published post is recorded.
	 */
	public function __construct( private RunLog $log ) {}

	/**
	 * Register the two routes.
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
	 * Missed posts of every public type, oldest first, at most LIMIT.
	 *
	 * @param int|null $now Unix time. Null means now; tests pass a fixed one so the 300-second edge is exact.
	 * @return array<int, array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}>
	 */
	public function find( ?int $now = null ): array {
		$now   = $now ?? time();
		$posts = get_posts(
			array(
				'post_type'              => $this->public_types(),
				'post_status'            => 'future',
				'posts_per_page'         => self::LIMIT,
				'orderby'                => 'date',
				'order'                  => 'ASC',
				'date_query'             => array(
					array(
						'column'    => 'post_date_gmt',
						'before'    => gmdate( 'Y-m-d H:i:s', $now - self::LATE_AFTER ),
						'inclusive' => false,
					),
				),
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		return array_map( fn( WP_Post $post ) => $this->describe( $post, $now ), $posts );
	}

	/**
	 * Publish each id that is still a missed scheduled post, through wp_publish_post so the normal hooks fire.
	 * Every id is checked again first: it may have been published, edited or moved meanwhile.
	 *
	 * @param int[]    $ids Post IDs.
	 * @param int|null $now Unix time. Null means now.
	 * @return array<int, array{id: int, status: string, reason: string|null}> Reasons: not_found, not_scheduled, not_public, not_late, publish_failed.
	 */
	public function publish( array $ids, ?int $now = null ): array {
		$now     = $now ?? time();
		$results = array();
		foreach ( $ids as $id ) {
			$results[] = $this->publish_one( (int) $id, $now );
		}
		return $results;
	}

	/**
	 * Check one id, publish it, and log it.
	 *
	 * @param int $id  Post ID.
	 * @param int $now Unix time.
	 * @return array{id: int, status: string, reason: string|null}
	 */
	private function publish_one( int $id, int $now ): array {
		$post   = get_post( $id );
		$reason = $this->skip_reason( $post, $now );
		if ( null !== $reason || null === $post ) {
			return $this->skipped( $id, $reason ?? 'not_found' );
		}

		$started = microtime( true );
		wp_publish_post( $post );
		if ( 'publish' !== get_post_status( $id ) ) {
			return $this->skipped( $id, 'publish_failed' );
		}
		$this->log_publish( $started );
		return array(
			'id'     => $id,
			'status' => 'published',
			'reason' => null,
		);
	}

	/**
	 * Why a post can't be published now, or null when it is a missed scheduled post.
	 *
	 * @param WP_Post|null $post Post, or null when the ID is unknown.
	 * @param int          $now  Unix time.
	 */
	private function skip_reason( ?WP_Post $post, int $now ): ?string {
		if ( null === $post ) {
			return 'not_found';
		}
		if ( 'future' !== $post->post_status ) {
			return 'not_scheduled';
		}
		if ( ! in_array( $post->post_type, $this->public_types(), true ) ) {
			return 'not_public';
		}
		if ( $now - $this->scheduled_timestamp( $post ) <= self::LATE_AFTER ) {
			return 'not_late';
		}
		return null;
	}

	/**
	 * One skipped result.
	 *
	 * @param int    $id     Post ID.
	 * @param string $reason Why it was skipped.
	 * @return array{id: int, status: string, reason: string}
	 */
	private function skipped( int $id, string $reason ): array {
		return array(
			'id'     => $id,
			'status' => 'skipped',
			'reason' => $reason,
		);
	}

	/**
	 * Write the run-log row for one published post. The log has no post column, so the row says what happened, not which post.
	 *
	 * @param float $started Start time from microtime(true).
	 */
	private function log_publish( float $started ): void {
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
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
	}

	/**
	 * Shape one missed post for the list.
	 *
	 * @param WP_Post $post Post.
	 * @param int     $now  Unix time.
	 * @return array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}
	 */
	private function describe( WP_Post $post, int $now ): array {
		$scheduled = $this->scheduled_timestamp( $post );
		return array(
			'id'            => $post->ID,
			'title'         => get_the_title( $post ),
			'post_type'     => $post->post_type,
			'scheduled_gmt' => gmdate( 'Y-m-d\TH:i:s\Z', $scheduled ),
			'seconds_late'  => $now - $scheduled,
			'edit_link'     => (string) get_edit_post_link( $post->ID, 'raw' ),
		);
	}

	/**
	 * The scheduled time as a Unix timestamp, from the GMT column.
	 *
	 * @param WP_Post $post Post.
	 */
	private function scheduled_timestamp( WP_Post $post ): int {
		return (int) strtotime( $post->post_date_gmt . ' UTC' );
	}

	/**
	 * Names of the public post types, on this site.
	 *
	 * @return string[]
	 */
	private function public_types(): array {
		return array_values( get_post_types( array( 'public' => true ) ) );
	}
}
