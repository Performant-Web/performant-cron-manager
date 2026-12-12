<?php
/**
 * F7 missed schedule: find `future` posts whose time has passed, and publish them (SPEC §8 F7, §9 component 9).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Closure;
use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use WP_Post;
use WP_REST_Request;

/**
 * A post is missed when it is `future`, of a public post type, and its GMT date is more than
 * GRACE seconds ago. Publishing goes through wp_publish_post() so the usual hooks fire.
 */
final class MissedSchedule {

	public const GRACE = 300;
	public const LIMIT = 100;

	// The cron hook core would have run for the post, and who owns it, for the run log.
	private const HOOK    = 'publish_future_post';
	private const OWNER   = 'core';
	private const CONTEXT = 'missed_schedule';

	/**
	 * Returns the current Unix time.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Create the component.
	 *
	 * @param RunLog                $log   Where each published post is recorded.
	 * @param (Closure(): int)|null $clock Current time; tests pass a fixed one.
	 */
	public function __construct( private RunLog $log, ?Closure $clock = null ) {
		$this->clock = $clock ?? static fn(): int => time();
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
		global $wpdb;
		$types = $this->public_types();
		$now   = ( $this->clock )();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WP_Query can't order by post_date_gmt; one indexed query, not cached on purpose.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %s per post type.
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'future' AND post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") AND post_date_gmt > '0000-00-00 00:00:00' AND post_date_gmt < %s ORDER BY post_date_gmt ASC, ID ASC LIMIT %d",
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
	 * @param array<mixed> $ids Post ids.
	 * @return array<int, array{id: int, status: string, reason: string}>
	 */
	public function publish( array $ids ): array {
		$results = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			$post   = get_post( $id );
			$reason = $post instanceof WP_Post ? $this->not_missed_reason( $post ) : 'not_found';
			if ( '' === $reason && $post instanceof WP_Post ) {
				$reason = $this->publish_one( $post );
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
	 * Why a post is not (or no longer) missed: '' when it is.
	 *
	 * @param WP_Post $post Post.
	 */
	private function not_missed_reason( WP_Post $post ): string {
		if ( 'future' !== $post->post_status ) {
			return 'not_future';
		}
		if ( ! in_array( $post->post_type, $this->public_types(), true ) ) {
			return 'not_public';
		}
		if ( $this->seconds_late( $post, ( $this->clock )() ) <= self::GRACE ) {
			return 'not_due';
		}
		return '';
	}

	/**
	 * Publish one post and log it. '' on success.
	 *
	 * @param WP_Post $post A missed post.
	 */
	private function publish_one( WP_Post $post ): string {
		$started = microtime( true );
		wp_publish_post( $post );
		if ( 'publish' !== get_post_status( $post->ID ) ) {
			// A transition_post_status callback can move it elsewhere; that's not ours to undo.
			return 'not_published';
		}
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => self::HOOK,
				'owner'       => self::OWNER,
				'started_at'  => gmdate( 'Y-m-d H:i:s', (int) $started ),
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
				'status'      => 'ok',
				'error'       => null,
				'context'     => self::CONTEXT,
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
			'title'         => $post->post_title,
			'post_type'     => $post->post_type,
			'scheduled_gmt' => gmdate( 'c', $this->scheduled( $post ) ),
			'seconds_late'  => $this->seconds_late( $post, $now ),
			'edit_link'     => (string) get_edit_post_link( $post->ID, 'raw' ),
		);
	}

	/**
	 * Seconds between the post's scheduled time and $now.
	 *
	 * @param WP_Post $post Post.
	 * @param int     $now  Current time.
	 */
	private function seconds_late( WP_Post $post, int $now ): int {
		return $now - $this->scheduled( $post );
	}

	/**
	 * The scheduled time as a Unix timestamp (post_date_gmt is UTC).
	 *
	 * @param WP_Post $post Post.
	 */
	private function scheduled( WP_Post $post ): int {
		return (int) strtotime( $post->post_date_gmt . ' UTC' );
	}

	/**
	 * Public post type names.
	 *
	 * @return string[]
	 */
	private function public_types(): array {
		return array_values( get_post_types( array( 'public' => true ) ) );
	}
}
