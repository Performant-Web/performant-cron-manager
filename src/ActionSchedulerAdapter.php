<?php
/**
 * Action Scheduler, read through its own store API (SPEC §8 F5, §9 component 8).
 *
 * Detection, counts by status and the past-due count. The lists and the batched clean-up
 * come in later parts of #58.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use ActionScheduler;
use Closure;

/**
 * Reads Action Scheduler's queue when a plugin bundles it (WooCommerce and many others).
 */
final class ActionSchedulerAdapter {

	/**
	 * Every status Action Scheduler stores, in the order the screen shows them. Literals, not
	 * ActionScheduler_Store's constants, so reading them never needs Action Scheduler loaded.
	 */
	public const STATUSES = array( 'pending', 'in-progress', 'complete', 'failed', 'canceled' );

	// SPEC §8 F5: past due means pending and scheduled more than 10 minutes ago.
	public const PAST_DUE_AFTER = 600;

	/**
	 * Says whether Action Scheduler is loaded; replaceable in tests.
	 *
	 * @var Closure(): bool
	 */
	private Closure $detect;

	/**
	 * Create the adapter.
	 *
	 * @param (Closure(): bool)|null $detect Detection override (tests); null uses is_present().
	 */
	public function __construct( ?Closure $detect = null ) {
		$this->detect = $detect ?? static fn(): bool => self::is_present();
	}

	/**
	 * Whether Action Scheduler is loaded and its store is ready to query.
	 */
	public function is_available(): bool {
		return ( $this->detect )();
	}

	/**
	 * Number of actions in each status, with 0 for statuses that have none.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		// One GROUP BY query on the database store.
		$found  = ActionScheduler::store()->action_counts();
		$counts = array();
		foreach ( self::STATUSES as $status ) {
			$counts[ $status ] = (int) ( $found[ $status ] ?? 0 );
		}
		return $counts;
	}

	/**
	 * Number of pending actions scheduled more than PAST_DUE_AFTER seconds ago.
	 */
	public function past_due_count(): int {
		return (int) ActionScheduler::store()->query_actions(
			array(
				'status'       => 'pending',
				'date'         => as_get_datetime_object( time() - self::PAST_DUE_AFTER ),
				'date_compare' => '<',
				'per_page'     => -1,
			),
			'count'
		);
	}

	/**
	 * When the oldest past-due action was due (Unix time), or null when none is past due.
	 */
	public function oldest_past_due(): ?int {
		$store = ActionScheduler::store();
		$ids   = $store->query_actions(
			array(
				'status'       => 'pending',
				'date'         => as_get_datetime_object( time() - self::PAST_DUE_AFTER ),
				'date_compare' => '<',
				'orderby'      => 'date',
				'order'        => 'ASC',
				'per_page'     => 1,
			)
		);
		if ( ! is_array( $ids ) || array() === $ids ) {
			return null;
		}
		return $store->get_date( (int) reset( $ids ) )->getTimestamp();
	}

	/**
	 * Everything GET /as/summary returns. Counts are null when Action Scheduler isn't there,
	 * which is a normal state (the screen hides its tab), not an error.
	 *
	 * @return array{available: bool, counts: array<string, int>|null, past_due: int|null, past_due_after: int}
	 */
	public function summary(): array {
		$available = $this->is_available();
		return array(
			'available'      => $available,
			'counts'         => $available ? $this->counts() : null,
			'past_due'       => $available ? $this->past_due_count() : null,
			'past_due_after' => self::PAST_DUE_AFTER,
		);
	}

	/**
	 * Whether Action Scheduler has loaded: its class and its public API both exist.
	 */
	private static function is_present(): bool {
		return class_exists( ActionScheduler::class ) && function_exists( 'as_get_datetime_object' );
	}
}
