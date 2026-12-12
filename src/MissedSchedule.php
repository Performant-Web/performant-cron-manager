<?php
/**
 * F7 missed schedule: find `future` posts whose time has passed and publish them (SPEC §8 F7, §9 #9).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use WP_Post;
use WP_REST_Request;

/**
 * Finds missed posts of the current site and publishes them through `wp_publish_post`.
 */
final class MissedSchedule {

	/**
	 * A post is missed when it is more than this many seconds past its time (300 exactly is not).
	 */
	public const GRACE_SECONDS = 300;

	/**
	 * Most posts find() returns, and most ids one publish request takes.
	 */
	public const LIMIT = 100;

	/**
	 * Create the component.
	 *
	 * @param RunLog        $log   Run log.
	 * @param callable|null $clock Returns the current Unix time; defaults to time(). For tests.
	 */
	public function __construct( private RunLog $log, private $clock = null ) {}

	/**
	 * Add the routes to the REST base.
	 *
	 * @param Rest $rest REST base.
	 */
	public function add_to( Rest $rest ): void {
		$rest->route( '/missed', 'GET', 'manage_options', array( $this, 'find' ) );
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
	 * Missed posts of every public post type, oldest first.
	 *
	 * @return array<int, array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}>
	 */
	public function find(): array {
		$now   = $this->now();
		$posts = get_posts(
			array(
				'post_type'        => $this->public_types(),
				'post_status'      => 'future',
				'posts_per_page'   => self::LIMIT,
				'orderby'          => array(
					'post_date_gmt' => 'ASC',
					'ID'            => 'ASC',
				),
				'date_query'       => array(
					array(
						'column'    => 'post_date_gmt',
						'before'    => gmdate( 'Y-m-d H:i:s', $now - self::GRACE_SECONDS ),
						'inclusive' => false,
					),
				),
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);

		$items = array();
		foreach ( $posts as $post ) {
			$items[] = array(
				'id'            => $post->ID,
				'title'         => get_the_title( $post ),
				'post_type'     => $post->post_type,
				'scheduled_gmt' => gmdate( 'c', $this->scheduled_at( $post ) ),
				'seconds_late'  => $now - $this->scheduled_at( $post ),
				'edit_link'     => (string) get_edit_post_link( $post->ID, 'raw' ),
			);
		}
		return $items;
	}

	/**
	 * Publish each id that is still missed; skip the rest with a reason.
	 *
	 * @param int[] $ids Post ids.
	 * @return array<int, array{id: int, status: string, reason: string}> `status` is published or skipped.
	 */
	public function publish( array $ids ): array {
		$results = array();
		foreach ( array_slice( array_values( array_unique( array_map( 'intval', $ids ) ) ), 0, self::LIMIT ) as $id ) {
			$reason = $this->skip_reason( $id );
			if ( '' === $reason ) {
				$this->publish_one( $id );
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
	 * Why a post can't be published now, or '' when it can. Checked again at publish time:
	 * the post may have been published, edited or deleted since find().
	 *
	 * @param int $id Post id.
	 */
	private function skip_reason( int $id ): string {
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post ) {
			return 'not_found';
		}
		if ( 'future' !== $post->post_status ) {
			return 'not_scheduled';
		}
		if ( ! in_array( $post->post_type, $this->public_types(), true ) ) {
			return 'not_public_type';
		}
		return $this->now() - $this->scheduled_at( $post ) > self::GRACE_SECONDS ? '' : 'not_missed';
	}

	/**
	 * Publish through WordPress so the normal hooks fire, and log it.
	 *
	 * @param int $id Post id.
	 */
	private function publish_one( int $id ): void {
		$started = microtime( true );
		wp_publish_post( $id );
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => 'publish_future_post',
				'owner'       => 'core',
				'started_at'  => gmdate( 'Y-m-d H:i:s', $this->now() ),
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
				'status'      => 'ok',
				'context'     => 'missed_schedule',
			)
		);
	}

	/**
	 * Slugs of the public post types.
	 *
	 * @return string[]
	 */
	private function public_types(): array {
		return array_values( get_post_types( array( 'public' => true ) ) );
	}

	/**
	 * Scheduled time of a post as a Unix timestamp.
	 *
	 * @param WP_Post $post Post.
	 */
	private function scheduled_at( WP_Post $post ): int {
		return (int) strtotime( $post->post_date_gmt . ' UTC' );
	}

	/**
	 * Current Unix time.
	 */
	private function now(): int {
		return null === $this->clock ? time() : (int) call_user_func( $this->clock );
	}
}
