<?php
/**
 * Missed schedule: find `future` posts whose time has passed and publish them (SPEC §8 F7, §9 component 9).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;
use WP_Post;
use WP_REST_Request;

/**
 * WordPress publishes scheduled posts from a cron event; when cron is down they stay "scheduled".
 */
final class MissedSchedule {

	/** A post is missed only when it is more than this many seconds late. */
	public const GRACE = 300;

	/** The most posts find() returns and publish() accepts in one call. */
	public const LIMIT = 100;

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
	 * Missed posts of this site, oldest first.
	 *
	 * @param int|null $now Current Unix time; defaults to time().
	 * @return array<int, array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}>
	 */
	public function find( ?int $now = null ): array {
		global $wpdb;
		$now   = $now ?? time();
		$types = $this->public_types();
		if ( ! $types ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Placeholders are generated for the post type list.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'future' AND post_type IN ({$placeholders}) AND post_date_gmt < %s ORDER BY post_date_gmt ASC, ID ASC LIMIT %d",
				...array_merge( $types, array( gmdate( 'Y-m-d H:i:s', $now - self::GRACE ), self::LIMIT ) )
			)
		);
		// phpcs:enable

		$items = array();
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( $post instanceof WP_Post ) {
				$items[] = $this->present( $post, $now );
			}
		}
		return $items;
	}

	/**
	 * Publish posts, checking each one again first.
	 *
	 * @param array<int, int> $ids  Post IDs.
	 * @param int|null        $now  Current Unix time; defaults to time().
	 * @return array<int, array{id: int, status: string, reason: string}> status is published or skipped.
	 */
	public function publish( array $ids, ?int $now = null ): array {
		$now     = $now ?? time();
		$results = array();
		foreach ( array_slice( array_values( $ids ), 0, self::LIMIT ) as $id ) {
			$id     = (int) $id;
			$reason = $this->skip_reason( $id, $now );
			if ( '' !== $reason ) {
				$results[] = array(
					'id'     => $id,
					'status' => 'skipped',
					'reason' => $reason,
				);
				continue;
			}
			$started = microtime( true );
			wp_publish_post( $id );
			$published = 'publish' === get_post_status( $id );
			$this->log( $started, $published );
			$results[] = array(
				'id'     => $id,
				'status' => $published ? 'published' : 'skipped',
				'reason' => $published ? '' : 'publish_failed',
			);
		}
		return $results;
	}

	/**
	 * Why a post can't be published now, or '' when it can.
	 *
	 * @param int $id  Post ID.
	 * @param int $now Current Unix time.
	 */
	private function skip_reason( int $id, int $now ): string {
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
		return $this->seconds_late( $post, $now ) > self::GRACE ? '' : 'not_late';
	}

	/**
	 * Public post type names.
	 *
	 * @return string[]
	 */
	private function public_types(): array {
		return array_values( get_post_types( array( 'public' => true ) ) );
	}

	/**
	 * Seconds past the scheduled time.
	 *
	 * @param WP_Post $post Post.
	 * @param int     $now  Current Unix time.
	 */
	private function seconds_late( WP_Post $post, int $now ): int {
		return $now - (int) strtotime( $post->post_date_gmt . ' UTC' );
	}

	/**
	 * Shape one post for the screen.
	 *
	 * @param WP_Post $post Post.
	 * @param int     $now  Current Unix time.
	 * @return array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}
	 */
	private function present( WP_Post $post, int $now ): array {
		return array(
			'id'            => $post->ID,
			'title'         => get_the_title( $post ),
			'post_type'     => $post->post_type,
			'scheduled_gmt' => gmdate( 'c', (int) strtotime( $post->post_date_gmt . ' UTC' ) ),
			'seconds_late'  => $this->seconds_late( $post, $now ),
			'edit_link'     => (string) get_edit_post_link( $post->ID, 'raw' ),
		);
	}

	/**
	 * Record one published post in the run log.
	 *
	 * @param float $started   microtime( true ) before publishing.
	 * @param bool  $published Whether the post is now published.
	 */
	private function log( float $started, bool $published ): void {
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => 'publish_future_post',
				'owner'       => 'core',
				'started_at'  => gmdate( 'Y-m-d H:i:s', (int) $started ),
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
				'status'      => $published ? 'ok' : 'failed',
				'context'     => 'missed_schedule',
			)
		);
	}
}
