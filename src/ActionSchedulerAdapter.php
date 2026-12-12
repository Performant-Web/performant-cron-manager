<?php
/**
 * Action Scheduler, read through its own store API (SPEC §8 F5, §9 component 8).
 *
 * Detection, counts by status, the past-due count and the batched clean-up (#126).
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

	// Clean-up (SPEC §8 F5): only finished actions, never pending or in-progress.
	public const CLEANUP_STATUSES = array( 'complete', 'failed', 'canceled' );

	// SPEC §10: batches of 500, each ≤ 1 s.
	public const CLEANUP_BATCH = 500;

	// The lock Action Scheduler's queue runner takes while it dispatches and runs a batch.
	private const RUNNER_LOCK = 'async-request-runner';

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
	 * Whether a queue runner holds Action Scheduler's lock. Clean-up waits until it's released,
	 * so it never deletes while a runner is working through the queue.
	 */
	public function is_locked(): bool {
		return ActionScheduler::lock()->is_locked( self::RUNNER_LOCK );
	}

	/**
	 * Number of actions a clean-up would delete: $statuses, last changed before $cutoff.
	 *
	 * @param string[] $statuses Subset of CLEANUP_STATUSES.
	 * @param int      $cutoff   Unix time; older actions match.
	 */
	public function cleanup_count( array $statuses, int $cutoff ): int {
		return (int) ActionScheduler::store()->query_actions( $this->cleanup_query( $statuses, $cutoff, -1 ), 'count' );
	}

	/**
	 * Delete one batch of at most CLEANUP_BATCH matching actions through Action Scheduler's store,
	 * so its log rows go with each action. Never one unbounded query (SPEC §8 F5, §10).
	 *
	 * @param string[] $statuses Subset of CLEANUP_STATUSES.
	 * @param int      $cutoff   Unix time; older actions match.
	 * @return int Actions deleted.
	 */
	public function cleanup_batch( array $statuses, int $cutoff ): int {
		$store = ActionScheduler::store();
		$ids   = (array) $store->query_actions( $this->cleanup_query( $statuses, $cutoff, self::CLEANUP_BATCH ) );
		foreach ( $ids as $id ) {
			$store->delete_action( (string) $id );
		}
		return count( $ids );
	}

	/**
	 * The store query for clean-up. Age is the last change (last attempt), as Action Scheduler's
	 * own queue cleaner measures it. Pending and in-progress are dropped whatever the caller asks.
	 *
	 * @param string[] $statuses Statuses asked for.
	 * @param int      $cutoff   Unix time.
	 * @param int      $limit    Rows, or -1 for a count.
	 * @return array<string, mixed>
	 */
	private function cleanup_query( array $statuses, int $cutoff, int $limit ): array {
		$statuses = array_values( array_intersect( self::CLEANUP_STATUSES, $statuses ) );
		return array(
			'status'           => $statuses ? $statuses : array( 'none' ),
			'modified'         => as_get_datetime_object( $cutoff ),
			'modified_compare' => '<',
			'per_page'         => $limit,
			'orderby'          => 'none',
		);
	}

	/**
	 * Whether Action Scheduler has loaded: its class and its public API both exist.
	 */
	private static function is_present(): bool {
		return class_exists( ActionScheduler::class ) && function_exists( 'as_get_datetime_object' );
	}
}
