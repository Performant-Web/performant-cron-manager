<?php
/**
 * Action Scheduler, read through its own store API (SPEC §8 F5, §9 component 8).
 *
 * Detection, counts by status, the past-due count, the past-due and failed lists (#124)
 * and the batched clean-up (#126).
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

	// List paging, the same convention as GET /log.
	public const PER_PAGE     = 50;
	public const MAX_PER_PAGE = 100;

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
	 * Pending actions scheduled more than PAST_DUE_AFTER seconds ago, oldest first.
	 *
	 * @param array<string, mixed> $args Optional `group`, `hook` (exact), `page`, `per_page`.
	 * @return array{rows: list<array{id: int, hook: string, group: string, args: array<mixed>, scheduled: int|null}>, total: int}
	 */
	public function past_due( array $args = array() ): array {
		$query = array(
			'status'       => 'pending',
			'date'         => as_get_datetime_object( time() - self::PAST_DUE_AFTER ),
			'date_compare' => '<',
			'orderby'      => 'date',
			'order'        => 'ASC',
		);
		return $this->page_of( $query, $args, false );
	}

	/**
	 * Failed actions, newest scheduled first, each with its last log message (null if none).
	 *
	 * @param array<string, mixed> $args Optional `group`, `hook` (exact), `page`, `per_page`.
	 * @return array{rows: list<array{id: int, hook: string, group: string, args: array<mixed>, scheduled: int|null, last_log?: string|null}>, total: int}
	 */
	public function failed( array $args = array() ): array {
		$query = array(
			'status'  => 'failed',
			'orderby' => 'date',
			'order'   => 'DESC',
		);
		return $this->page_of( $query, $args, true );
	}

	/**
	 * Paging arguments made safe: page at least 1, per_page 1–MAX_PER_PAGE (PER_PAGE when unset
	 * or below 1), and string filters.
	 *
	 * @param array<string, mixed> $args Raw arguments.
	 * @return array{group: string, hook: string, page: int, per_page: int}
	 */
	public static function list_args( array $args ): array {
		$per_page = (int) ( $args['per_page'] ?? self::PER_PAGE );
		return array(
			'group'    => (string) ( $args['group'] ?? '' ),
			'hook'     => (string) ( $args['hook'] ?? '' ),
			'page'     => max( 1, (int) ( $args['page'] ?? 1 ) ),
			'per_page' => $per_page < 1 ? self::PER_PAGE : min( self::MAX_PER_PAGE, $per_page ),
		);
	}

	/**
	 * One page of a store query and its total. Filters go into the store query, never PHP.
	 *
	 * @param array<string, mixed> $query    Status, date and order arguments.
	 * @param array<string, mixed> $args     Filters and paging, as list_args() takes them.
	 * @param bool                 $with_log Add each row's last log message.
	 * @return array{rows: list<array{id: int, hook: string, group: string, args: array<mixed>, scheduled: int|null, last_log?: string|null}>, total: int}
	 */
	private function page_of( array $query, array $args, bool $with_log ): array {
		$args   = self::list_args( $args );
		$store  = ActionScheduler::store();
		$query += array(
			'group'    => $args['group'],
			'hook'     => $args['hook'],
			'per_page' => $args['per_page'],
			'offset'   => ( $args['page'] - 1 ) * $args['per_page'],
		);

		$rows = array();
		foreach ( (array) $store->query_actions( $query ) as $id ) {
			$rows[] = $this->row( (int) $id, $with_log );
		}
		return array(
			'rows'  => $rows,
			'total' => (int) $store->query_actions( $query, 'count' ),
		);
	}

	/**
	 * One action as a list row. One fetch_action() query: Action Scheduler has no batch fetch.
	 *
	 * @param int  $id       Action id.
	 * @param bool $with_log Add `last_log` (one more query).
	 * @return array{id: int, hook: string, group: string, args: array<mixed>, scheduled: int|null, last_log?: string|null}
	 */
	private function row( int $id, bool $with_log ): array {
		$action = ActionScheduler::store()->fetch_action( $id );
		$date   = $action->get_schedule()->get_date();
		$row    = array(
			'id'        => $id,
			'hook'      => (string) $action->get_hook(),
			'group'     => (string) $action->get_group(),
			'args'      => (array) $action->get_args(),
			'scheduled' => $date ? $date->getTimestamp() : null,
		);
		if ( $with_log ) {
			$row['last_log'] = self::last_log( $id );
		}
		return $row;
	}

	/**
	 * The message of an action's most recent log entry, or null when it has none. The store
	 * returns entries unordered, so the latest date wins and, on a tie, the later entry.
	 *
	 * @param int $id Action id.
	 */
	private static function last_log( int $id ): ?string {
		$last = null;
		foreach ( ActionScheduler::logger()->get_logs( $id ) as $entry ) {
			if ( null === $last || $entry->get_date() >= $last->get_date() ) {
				$last = $entry;
			}
		}
		return $last ? (string) $last->get_message() : null;
	}

	/**
	 * Number of failed actions whose last attempt was at or after $since (the overview's "last 24 h").
	 * Action Scheduler's store calls the last attempt `modified`; it ignores keys it doesn't know.
	 *
	 * @param int $since Unix time.
	 */
	public function failed_since( int $since ): int {
		return (int) ActionScheduler::store()->query_actions(
			array(
				'status'           => 'failed',
				'modified'         => as_get_datetime_object( $since ),
				'modified_compare' => '>=',
				'per_page'         => -1,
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
