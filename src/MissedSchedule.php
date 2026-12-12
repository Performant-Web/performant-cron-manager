<?php
/**
 * F7 Missed schedule (SPEC §8 F7, §9 component 9): find scheduled posts whose time has passed, and publish them.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use WP_Post;
use WP_REST_Request;

/**
 * A post is missed when it is `future`, of a public post type, and its GMT date is more than 300 seconds past.
 */
final class MissedSchedule {

	public const GRACE_SECONDS = 300;
	public const LIMIT         = 100;

	/**
	 * Returns the current Unix time. Injectable so tests can pin the 300-second boundary.
	 *
	 * @var callable(): int
	 */
	private $clock;

	/**
	 * Create the component.
	 *
	 * @param RunLog        $log   Where each published post is recorded.
	 * @param callable|null $clock Returns the current Unix time; defaults to time().
	 */
	public function __construct( private RunLog $log, ?callable $clock = null ) {
		$this->clock = $clock ?? 'time';
	}

	/**
	 * Add GET /missed and POST /missed/publish to the REST base.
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
	 * Missed posts of this site, oldest first, at most 100.
	 *
	 * @return array<int, array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}>
	 */
	public function find(): array {
		$now   = $this->now();
		$posts = get_posts(
			array(
				'post_type'        => array_values( get_post_types( array( 'public' => true ) ) ),
				'post_status'      => 'future',
				'date_query'       => array(
					array(
						'column'    => 'post_date_gmt',
						'before'    => gmdate( 'Y-m-d H:i:s', $now - self::GRACE_SECONDS ),
						'inclusive' => false,
					),
				),
				// WP_Query can't order by post_date_gmt; local time orders the same except across a DST change.
				'orderby'          => array(
					'post_date' => 'ASC',
					'ID'        => 'ASC',
				),
				'posts_per_page'   => self::LIMIT,
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);

		return array_map( fn( WP_Post $post ) => $this->present( $post, $now ), $posts );
	}

	/**
	 * Publish each post that is still missed, through wp_publish_post() so the normal hooks fire.
	 *
	 * @param array<int|string, mixed> $ids Post IDs.
	 * @return array<int, array{id: int, result: string, reason: string}>
	 */
	public function publish( array $ids ): array {
		$results = array();
		foreach ( $ids as $id ) {
			$id     = (int) $id;
			$reason = $this->skip_reason( $id );
			if ( '' === $reason ) {
				$started = microtime( true );
				wp_publish_post( $id );
				$this->record( $started );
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
	 * Why a post can't be published now, or '' when it can. Checked again at publish time:
	 * the post may have been published, trashed or rescheduled since find() listed it.
	 *
	 * @param int $id Post ID.
	 */
	private function skip_reason( int $id ): string {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof WP_Post ) {
			return 'not_found';
		}
		if ( ! in_array( $post->post_type, get_post_types( array( 'public' => true ) ), true ) ) {
			return 'not_public';
		}
		if ( 'future' !== $post->post_status ) {
			return 'not_scheduled';
		}
		if ( $this->seconds_late( $post, $this->now() ) <= self::GRACE_SECONDS ) {
			return 'not_due';
		}
		return '';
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
			'title'         => $post->post_title,
			'post_type'     => $post->post_type,
			'scheduled_gmt' => gmdate( 'c', $this->scheduled( $post ) ),
			'seconds_late'  => $this->seconds_late( $post, $now ),
			'edit_link'     => (string) get_edit_post_link( $post->ID, 'raw' ),
		);
	}

	/**
	 * Scheduled time as a Unix timestamp.
	 *
	 * @param WP_Post $post Post.
	 */
	private function scheduled( WP_Post $post ): int {
		return (int) strtotime( $post->post_date_gmt . ' UTC' );
	}

	/**
	 * Seconds since the post should have been published.
	 *
	 * @param WP_Post $post Post.
	 * @param int     $now  Current time.
	 */
	private function seconds_late( WP_Post $post, int $now ): int {
		return $now - $this->scheduled( $post );
	}

	/**
	 * Current Unix time.
	 */
	private function now(): int {
		return (int) call_user_func( $this->clock );
	}

	/**
	 * Log one publish as a run of core's publish_future_post hook.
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
				'context'     => 'missed_schedule',
			)
		);
	}
}
