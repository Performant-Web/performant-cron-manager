<?php
/**
 * F7 missed schedule: find scheduled posts that WordPress didn't publish, and publish them (SPEC §8 F7, §9 component 9).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use WP_Post;
use WP_Query;
use WP_REST_Request;

/**
 * A post is missed when it is still `future`, of a public post type, more than GRACE seconds after its time.
 * Publishing goes through wp_publish_post(), so every normal publish hook fires.
 */
final class MissedSchedule {

	public const GRACE   = 300;
	public const LIMIT   = 100;
	private const HOOK   = 'publish_future_post';
	private const CTX    = 'missed_schedule';
	private const GMT_DB = 'Y-m-d H:i:s';

	/**
	 * Returns the current Unix time; a parameter so tests can fix it.
	 *
	 * @var callable(): int
	 */
	private $clock;

	/**
	 * Create the component.
	 *
	 * @param RunLog                 $log   Where each publish is recorded.
	 * @param (callable(): int)|null $clock Current time; time() when null.
	 */
	public function __construct( private RunLog $log, ?callable $clock = null ) {
		$this->clock = $clock ?? 'time';
	}

	/**
	 * Register GET /missed and POST /missed/publish.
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
		$now   = $this->now();
		$query = new WP_Query(
			array(
				'post_type'              => $this->public_types(),
				'post_status'            => 'future',
				'date_query'             => array(
					array(
						'column'    => 'post_date_gmt',
						'before'    => gmdate( self::GMT_DB, $now - self::GRACE ),
						'inclusive' => false,
					),
				),
				// WP_Query can't order by post_date_gmt; post_date matches it unless the timezone changed since scheduling.
				'orderby'                => array(
					'date' => 'ASC',
					'ID'   => 'ASC',
				),
				'posts_per_page'         => self::LIMIT,
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'suppress_filters'       => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		$items = array();
		foreach ( (array) $query->posts as $post ) {
			if ( $post instanceof WP_Post ) {
				$items[] = $this->present( $post, $now );
			}
		}
		return $items;
	}

	/**
	 * Publish each post that is still missed; skip the others with a reason.
	 * Reasons: not_found, not_public, not_scheduled (no longer `future`), not_due (not yet GRACE seconds late).
	 *
	 * @param array<int|string, mixed> $ids Post IDs.
	 * @return array<int, array{id: int, result: string, reason: string}>
	 */
	public function publish( array $ids ): array {
		$results = array();
		foreach ( $ids as $id ) {
			$id     = (int) $id;
			$reason = $this->why_not_missed( $id );
			if ( '' === $reason ) {
				$reason = $this->publish_one( $id );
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
	 * Why a post isn't missed (any more), or '' when it is. Checked again just before publishing:
	 * the post may have been published, rescheduled or changed since the list was shown.
	 *
	 * @param int $id Post ID.
	 */
	private function why_not_missed( int $id ): string {
		clean_post_cache( $id );
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post ) {
			return 'not_found';
		}
		if ( ! in_array( $post->post_type, $this->public_types(), true ) ) {
			return 'not_public';
		}
		if ( 'future' !== $post->post_status ) {
			return 'not_scheduled';
		}
		if ( $this->seconds_late( $post, $this->now() ) <= self::GRACE ) {
			return 'not_due';
		}
		return '';
	}

	/**
	 * Publish one missed post and log it. Returns '' on success, or the reason it didn't publish.
	 *
	 * @param int $id Post ID.
	 */
	private function publish_one( int $id ): string {
		$started = microtime( true );
		wp_publish_post( $id );
		clean_post_cache( $id );
		// A publish hook can stop or undo it; only a post that ended up published counts.
		if ( 'publish' !== get_post_status( $id ) ) {
			return 'not_published';
		}
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => self::HOOK,
				'owner'       => 'core',
				'started_at'  => gmdate( self::GMT_DB, (int) $started ),
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
				'status'      => 'ok',
				'context'     => self::CTX,
			)
		);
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
			'title'         => get_the_title( $post ),
			'post_type'     => $post->post_type,
			'scheduled_gmt' => gmdate( 'c', $this->scheduled_at( $post ) ),
			'seconds_late'  => $this->seconds_late( $post, $now ),
			'edit_link'     => (string) get_edit_post_link( $post->ID, 'raw' ),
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
	 * The post's scheduled time as a Unix timestamp (post_date_gmt is UTC).
	 *
	 * @param WP_Post $post Post.
	 */
	private function scheduled_at( WP_Post $post ): int {
		return (int) strtotime( $post->post_date_gmt . ' UTC' );
	}

	/**
	 * Seconds since the post's scheduled time.
	 *
	 * @param WP_Post $post Post.
	 * @param int     $now  Current time.
	 */
	private function seconds_late( WP_Post $post, int $now ): int {
		return $now - $this->scheduled_at( $post );
	}

	/**
	 * Current Unix time.
	 */
	private function now(): int {
		return (int) call_user_func( $this->clock );
	}
}
