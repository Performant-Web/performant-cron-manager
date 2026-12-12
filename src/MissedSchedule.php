<?php
/**
 * F7 missed schedule: find `future` posts whose publish time passed without cron publishing them, and publish them (SPEC §8 F7, §9 #9).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Closure;
use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Core\Rest\Rest;
use WP_Post;
use WP_REST_Request;

/**
 * Finds posts of every public type that are more than GRACE_SECONDS late, and publishes the ones it is
 * asked for through wp_publish_post(), so the normal hooks fire. Each publish is checked again first,
 * because the post may have been published or rescheduled since the list was shown.
 */
final class MissedSchedule {

	/** A post is missed only when it is more than this many seconds late; exactly this many is not yet missed. */
	public const GRACE_SECONDS = 300;

	/** Most posts find() returns, and most publish() takes in one request. */
	public const LIMIT = 100;

	/** The run-log context of a publish from this screen (SPEC §9 RunLog). */
	public const CONTEXT = 'missed_schedule';

	/**
	 * Create the component.
	 *
	 * @param RunLog       $log   Where each published post is logged.
	 * @param Closure|null $clock Returns the current time as a Unix timestamp; tests pin it. Null means time().
	 */
	public function __construct( private RunLog $log, private ?Closure $clock = null ) {}

	/**
	 * Register GET /missed and POST /missed/publish.
	 *
	 * @param Rest $rest REST base.
	 */
	public function add_to( Rest $rest ): void {
		$rest->route(
			'/missed',
			'GET',
			'manage_options',
			fn() => $this->find()
		);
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
	 * Missed posts of every public post type on this site, most late first, at most LIMIT.
	 *
	 * @return array<int, array{id: int, title: string, post_type: string, scheduled: string, seconds_late: int, edit_link: string}>
	 */
	public function find(): array {
		$ids = $this->missed_ids();
		if ( array() === $ids ) {
			return array(); // An empty post__in would match every post.
		}
		$posts = get_posts(
			array(
				'post__in'       => $ids,
				'orderby'        => 'post__in',
				'post_type'      => $this->public_types(),
				'post_status'    => 'future',
				'posts_per_page' => self::LIMIT,
				'no_found_rows'  => true,
			)
		);

		$items = array();
		foreach ( $posts as $post ) {
			$items[] = $this->describe( $post );
		}
		return $items;
	}

	/**
	 * IDs of the missed posts, most late first. A direct query: date_query converts GMT columns through the
	 * site timezone, which moved the cutoff on non-UTC sites.
	 *
	 * @return int[]
	 */
	private function missed_ids(): array {
		global $wpdb;
		$types        = $this->public_types();
		$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$sql          = "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'future' AND post_type IN ({$placeholders}) AND post_date_gmt < %s ORDER BY post_date_gmt ASC, ID ASC LIMIT %d"; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only.
		$args         = array_merge( $types, array( gmdate( 'Y-m-d H:i:s', $this->cutoff() ), self::LIMIT ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- placeholders only, prepared on this line.
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, $args ) ) );
	}

	/**
	 * Publish each post through wp_publish_post() after checking it is still missed. One result per id, in order.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int, array{id: int, status: string, reason: string|null}>
	 */
	public function publish( array $ids ): array {
		$run_id  = bin2hex( random_bytes( 8 ) );
		$results = array();
		foreach ( $ids as $id ) {
			$results[] = $this->publish_one( (int) $id, $run_id );
		}
		return $results;
	}

	/**
	 * Check one post, publish it, and log it.
	 *
	 * @param int    $id     Post ID.
	 * @param string $run_id Shared by every row of this publish request.
	 * @return array{id: int, status: string, reason: string|null}
	 */
	private function publish_one( int $id, string $run_id ): array {
		$skipped = fn( string $reason ) => array(
			'id'     => $id,
			'status' => 'skipped',
			'reason' => $reason,
		);

		$post = get_post( $id );
		if ( null === $post ) {
			return $skipped( 'not_found' );
		}
		if ( 'future' !== $post->post_status ) {
			return $skipped( 'not_scheduled' );
		}
		if ( ! in_array( $post->post_type, $this->public_types(), true ) ) {
			return $skipped( 'not_public' );
		}
		if ( $this->scheduled_at( $post ) >= $this->cutoff() ) {
			return $skipped( 'not_missed' );
		}

		$started = microtime( true );
		wp_publish_post( $post );
		if ( 'publish' !== get_post_status( $id ) ) {
			return $skipped( 'publish_failed' );
		}

		$this->log->record(
			array(
				'run_id'      => $run_id,
				'hook'        => 'publish_future_post',
				'owner'       => 'core',
				'started_at'  => gmdate( 'Y-m-d H:i:s', (int) $started ),
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
				'status'      => 'ok',
				'context'     => self::CONTEXT,
			)
		);
		return array(
			'id'     => $id,
			'status' => 'published',
			'reason' => null,
		);
	}

	/**
	 * One item for the screen and the REST response.
	 *
	 * @param WP_Post $post A missed post.
	 * @return array{id: int, title: string, post_type: string, scheduled: string, seconds_late: int, edit_link: string}
	 */
	private function describe( WP_Post $post ): array {
		$scheduled = $this->scheduled_at( $post );
		return array(
			'id'           => (int) $post->ID,
			'title'        => get_the_title( $post ),
			'post_type'    => $post->post_type,
			'scheduled'    => gmdate( 'Y-m-d\TH:i:s\Z', $scheduled ),
			'seconds_late' => $this->now() - $scheduled,
			'edit_link'    => (string) get_edit_post_link( $post->ID, 'raw' ),
		);
	}

	/**
	 * Publish time of a post, as a Unix timestamp.
	 *
	 * @param WP_Post $post Post.
	 */
	private function scheduled_at( WP_Post $post ): int {
		return (int) strtotime( $post->post_date_gmt . ' +0000' );
	}

	/**
	 * A post scheduled before this is missed.
	 */
	private function cutoff(): int {
		return $this->now() - self::GRACE_SECONDS;
	}

	/**
	 * The current time, from the injected clock when there is one.
	 */
	private function now(): int {
		return null === $this->clock ? time() : (int) ( $this->clock )();
	}

	/**
	 * Names of the public post types.
	 *
	 * @return string[]
	 */
	private function public_types(): array {
		return array_keys( get_post_types( array( 'public' => true ) ) );
	}
}
