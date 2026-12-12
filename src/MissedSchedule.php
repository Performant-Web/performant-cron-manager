<?php
/**
 * Missed schedule: find `future` posts whose time has passed and publish them (SPEC §8 F7, §9 component 9).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\Core\Rest\Rest;
use WP_REST_Request;

/**
 * Finds and publishes missed posts of the current site (on multisite, WP_Query is per site).
 */
final class MissedSchedule {

	public const GRACE_SECONDS = 300;
	public const MAX_ITEMS     = 100;
	public const CONTEXT       = 'missed_schedule';
	private const HOOK         = 'publish_future_post';

	/**
	 * Create the component.
	 *
	 * @param RunLog   $log   Where each published post is recorded.
	 * @param int|null $clock Fixed "now" (Unix time) for tests; null means time().
	 */
	public function __construct( private RunLog $log, private ?int $clock = null ) {}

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
					'maxItems' => self::MAX_ITEMS,
					'items'    => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			)
		);
	}

	/**
	 * Missed posts, oldest first, at most MAX_ITEMS.
	 *
	 * @return array<int, array{id: int, title: string, post_type: string, scheduled_gmt: string, seconds_late: int, edit_link: string}>
	 */
	public function find(): array {
		$now = $this->now();
		// WP_Query can't order by post_date_gmt, and local time repeats an hour at a DST change.
		$order = static fn() => "{$GLOBALS['wpdb']->posts}.post_date_gmt ASC, {$GLOBALS['wpdb']->posts}.ID ASC";
		add_filter( 'posts_orderby', $order );
		$posts = get_posts(
			array(
				'post_type'        => $this->public_types(),
				'post_status'      => 'future',
				'posts_per_page'   => self::MAX_ITEMS,
				'date_query'       => array(
					array(
						'column' => 'post_date_gmt',
						'before' => gmdate( 'Y-m-d H:i:s', $now - self::GRACE_SECONDS ),
					),
				),
				'no_found_rows'    => true,
				'suppress_filters' => false,
			)
		);
		remove_filter( 'posts_orderby', $order );

		$items = array();
		foreach ( $posts as $post ) {
			$scheduled = $this->scheduled_at( $post );
			$items[]   = array(
				'id'            => $post->ID,
				'title'         => get_the_title( $post ),
				'post_type'     => $post->post_type,
				'scheduled_gmt' => gmdate( 'c', $scheduled ),
				'seconds_late'  => $now - $scheduled,
				'edit_link'     => (string) get_edit_post_link( $post->ID, 'raw' ),
			);
		}
		return $items;
	}

	/**
	 * Publish each id through wp_publish_post() after checking it is still a missed post.
	 *
	 * @param array<int, int> $ids Post ids.
	 * @return array<int, array{id: int, status: string, reason: string}> status is `published` or `skipped`.
	 */
	public function publish( array $ids ): array {
		$results = array();
		foreach ( array_values( array_unique( array_map( 'intval', $ids ) ) ) as $id ) {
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
	 * Why a post can't be published now; empty when it can.
	 *
	 * @param int $id Post id.
	 */
	private function skip_reason( int $id ): string {
		$post = get_post( $id );
		if ( ! $post ) {
			return 'not_found';
		}
		if ( ! in_array( $post->post_type, $this->public_types(), true ) ) {
			return 'not_public_type';
		}
		if ( 'future' !== $post->post_status ) {
			return 'not_future';
		}
		return $this->now() - $this->scheduled_at( $post ) > self::GRACE_SECONDS ? '' : 'not_missed';
	}

	/**
	 * Publish one post and log it.
	 *
	 * @param int $id Post id.
	 */
	private function publish_one( int $id ): void {
		$started = microtime( true );
		wp_publish_post( $id );
		$this->log->record(
			array(
				'run_id'      => bin2hex( random_bytes( 8 ) ),
				'hook'        => self::HOOK,
				'owner'       => 'core',
				'started_at'  => gmdate( 'Y-m-d H:i:s', (int) $started ),
				'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
				'status'      => 'ok',
				'context'     => self::CONTEXT,
			)
		);
	}

	/**
	 * Names of the public post types.
	 *
	 * @return array<int, string>
	 */
	private function public_types(): array {
		return array_values( get_post_types( array( 'public' => true ) ) );
	}

	/**
	 * Scheduled time as a Unix timestamp.
	 *
	 * @param \WP_Post $post Post.
	 */
	private function scheduled_at( \WP_Post $post ): int {
		return (int) strtotime( $post->post_date_gmt . ' UTC' );
	}

	/**
	 * Current Unix time.
	 */
	private function now(): int {
		return $this->clock ?? time();
	}
}
