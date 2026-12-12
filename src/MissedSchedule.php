<?php
/**
 * F7 missed schedule: find posts whose publish time passed without cron publishing them, and publish them (SPEC §8 F7, §9 #9).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Closure;
use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use WP_Post;
use WP_Query;
use WP_REST_Request;

/**
 * Finds and publishes missed `future` posts of every public post type. Each publish goes through
 * wp_publish_post(), so the normal hooks fire, and is logged.
 */
final class MissedSchedule {

	// A post is missed when its publish time is more than this many seconds past (SPEC §8 F7).
	private const LATE_AFTER_SECONDS = 300;
	private const LIMIT              = 100;
	private const CONTEXT            = 'missed_schedule';

	/**
	 * Create the finder.
	 *
	 * @param RunLog       $log   Where each publish is recorded.
	 * @param Closure|null $clock Returns the current time (tests fix it); null uses time().
	 */
	public function __construct( private RunLog $log, private ?Closure $clock = null ) {}

	/**
	 * Add GET /missed and POST /missed/publish (manage_options, nonce, validated ids).
	 *
	 * @param Rest $rest REST base.
	 */
	public function add_to( Rest $rest ): void {
		$rest->route( '/missed', 'GET', 'manage_options', array( $this, 'find' ) );
		$rest->route(
			'/missed/publish',
			'POST',
			'manage_options',
			fn( WP_REST_Request $request ) => $this->publish( $request->get_param( 'ids' ) ),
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
	 * Missed posts of every public type, oldest first, at most 100.
	 *
	 * @return array<int, array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}>
	 */
	public function find(): array {
		$query = new WP_Query(
			array(
				'post_type'              => $this->public_types(),
				'post_status'            => 'future',
				'date_query'             => array(
					array(
						'column'    => 'post_date_gmt',
						'before'    => gmdate( 'Y-m-d H:i:s', $this->cutoff() ),
						'inclusive' => false,
					),
				),
				'orderby'                => 'post_date_gmt',
				'order'                  => 'ASC',
				'posts_per_page'         => self::LIMIT,
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		$items = array();
		foreach ( (array) $query->posts as $post ) {
			if ( $post instanceof WP_Post ) {
				$items[] = $this->describe( $post );
			}
		}
		return $items;
	}

	/**
	 * Publish each id through wp_publish_post(), after checking again that it is still a missed future post.
	 *
	 * @param int[] $ids Post ids.
	 * @return array<int, array{id: int, status: string, reason: string|null}> One result per id, in order.
	 */
	public function publish( array $ids ): array {
		$results = array();
		foreach ( $ids as $id ) {
			$id     = (int) $id;
			$reason = $this->skip_reason( $id );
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
					'reason' => 'publish_failed',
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
	 * Why this id must not be published now, or null when it is a missed post we may publish.
	 *
	 * @param int $id Post id.
	 */
	private function skip_reason( int $id ): ?string {
		$post = get_post( $id );
		if ( ! $post ) {
			return 'not_found';
		}
		if ( 'future' !== $post->post_status ) {
			return 'not_scheduled';
		}
		if ( ! in_array( $post->post_type, $this->public_types(), true ) ) {
			return 'not_public';
		}
		if ( ! current_user_can( 'publish_post', $id ) ) {
			return 'not_allowed';
		}
		if ( (int) get_post_time( 'U', true, $post ) > $this->cutoff() ) {
			return 'not_missed';
		}
		return null;
	}

	/**
	 * One row for the screen and the API.
	 *
	 * @param WP_Post $post A future post.
	 * @return array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}
	 */
	private function describe( WP_Post $post ): array {
		$scheduled = (int) get_post_time( 'U', true, $post );
		return array(
			'id'            => $post->ID,
			'title'         => '' !== $post->post_title ? $post->post_title : __( '(no title)', 'performant-cron-manager' ),
			'post_type'     => $post->post_type,
			'scheduled_gmt' => gmdate( 'Y-m-d\TH:i:s\Z', $scheduled ),
			'seconds_late'  => $this->now() - $scheduled,
			'edit_link'     => (string) get_edit_post_link( $post->ID, 'raw' ),
		);
	}

	/**
	 * Write the publish to the run log. Logged as core: WordPress publishes scheduled posts itself.
	 *
	 * @param float $started microtime() when the publish started.
	 */
	private function log_publish( float $started ): void {
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => 'publish_future_post',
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
	 * Names of the public post types.
	 *
	 * @return string[]
	 */
	private function public_types(): array {
		return array_values( get_post_types( array( 'public' => true ) ) );
	}

	/**
	 * Posts published before this GMT timestamp are missed.
	 */
	private function cutoff(): int {
		return $this->now() - self::LATE_AFTER_SECONDS;
	}

	/**
	 * Current Unix time.
	 */
	private function now(): int {
		return null === $this->clock ? time() : (int) ( $this->clock )();
	}
}
