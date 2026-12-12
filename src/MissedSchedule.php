<?php
/**
 * F7 missed schedule: find and publish missed `future` posts (SPEC §8 F7, §9 component 9).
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
 * A post is missed when it is still `future`, of a public post type, more than 5 minutes after its
 * publish date: core's publish_future_post event didn't run. Publishing goes through
 * wp_publish_post(), so the normal hooks fire, and each one is logged.
 */
final class MissedSchedule {

	public const GRACE_SECONDS = 300;
	public const LIMIT         = 100;
	private const CONTEXT      = 'missed_schedule';

	/**
	 * Returns the current Unix time; replaceable so tests can pin the boundary.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Create the component.
	 *
	 * @param RunLog       $log   Where each published post is recorded.
	 * @param Closure|null $clock Current Unix time (default: time()).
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
	 * Missed posts of the current site, oldest first, at most LIMIT.
	 *
	 * @return array<int, array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}>
	 */
	public function find(): array {
		global $wpdb;
		$types = $this->public_types();
		$now   = ( $this->clock )();
		// One indexed query (type_status_date) instead of WP_Query: it orders by the GMT date, which WP_Query can't.
		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders holds one %s per type.
		$sql = $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'future' AND post_type IN ($placeholders) AND post_date_gmt > '0000-00-00 00:00:00' AND post_date_gmt < %s ORDER BY post_date_gmt ASC, ID ASC LIMIT %d", array_merge( $types, array( $this->cutoff( $now ), self::LIMIT ) ) );
		$ids = array_map( 'intval', (array) $wpdb->get_col( (string) $sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above; the list must be fresh.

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
	 * Publish each post that is still missed; skip the rest with a reason. Each id is handled once.
	 *
	 * @param array<int|string, mixed> $ids Post ids.
	 * @return array<int, array{id: int, status: string, reason: string}>
	 */
	public function publish( array $ids ): array {
		$results = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			// Checked again here: the post may have been published, edited or rescheduled since find().
			$reason = $this->why_not_missed( $id );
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
	 * Why a post isn't a missed post right now, or '' when it is.
	 *
	 * @param int $id Post id.
	 */
	private function why_not_missed( int $id ): string {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof WP_Post ) {
			return 'not_found';
		}
		if ( 'future' !== $post->post_status ) {
			return 'not_future';
		}
		if ( ! in_array( $post->post_type, $this->public_types(), true ) ) {
			return 'not_public';
		}
		if ( '0000-00-00 00:00:00' === $post->post_date_gmt || $post->post_date_gmt >= $this->cutoff( ( $this->clock )() ) ) {
			return 'not_due';
		}
		return '';
	}

	/**
	 * Publish one post through core and log it. Returns '' on success.
	 *
	 * @param int $id Post id.
	 */
	private function publish_one( int $id ): string {
		$started = microtime( true );
		wp_publish_post( $id );
		if ( 'publish' !== get_post_status( $id ) ) {
			// A transition_post_status callback changed it back, or the update failed.
			return 'publish_failed';
		}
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
		return '';
	}

	/**
	 * Shape one missed post for the screen.
	 *
	 * @param WP_Post $post Post.
	 * @param int     $now  Current time.
	 * @return array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}
	 */
	private function present( WP_Post $post, int $now ): array {
		$scheduled = (int) strtotime( $post->post_date_gmt . ' UTC' );
		return array(
			'id'            => $post->ID,
			'title'         => $post->post_title,
			'post_type'     => $post->post_type,
			'scheduled_gmt' => gmdate( 'c', $scheduled ),
			'seconds_late'  => $now - $scheduled,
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
	 * Posts dated before this GMT time are missed (exactly GRACE_SECONDS late is not).
	 *
	 * @param int $now Current time.
	 */
	private function cutoff( int $now ): string {
		return gmdate( 'Y-m-d H:i:s', $now - self::GRACE_SECONDS );
	}
}
