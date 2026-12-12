<?php
/**
 * The parts of Action Scheduler the plugin calls, for PHPStan (Action Scheduler isn't a
 * Composer dependency here: another plugin bundles it, and the adapter checks it's loaded).
 *
 * Signatures follow action-scheduler 3.x–4.x. Scanned, never loaded.
 *
 * @package Performant\CronManager
 */

// phpcs:ignoreFile -- Stubs, shaped like the Action Scheduler classes they stand for.

namespace {
	abstract class ActionScheduler_Store {
		/**
		 * @param array<string, mixed> $query      Query arguments.
		 * @param string               $query_type 'select' or 'count'.
		 * @return int[]|string|int
		 */
		abstract public function query_actions( $query = array(), $query_type = 'select' );

		/**
		 * @return array<string, int|string> Count of actions by status.
		 */
		abstract public function action_counts();

		/**
		 * @param string|int $action_id Action id.
		 */
		abstract public function delete_action( $action_id );
	}

	abstract class ActionScheduler_Lock {
		/**
		 * @param string $lock_type Lock type.
		 */
		public function is_locked( $lock_type ): bool {}
	}

	abstract class ActionScheduler {
		public static function store(): ActionScheduler_Store {}

		public static function lock(): ActionScheduler_Lock {}
	}

	/**
	 * @param mixed  $date_string A timestamp, date string or DateTime; null for now.
	 * @param string $timezone    Time zone name.
	 */
	function as_get_datetime_object( $date_string = null, $timezone = 'UTC' ): DateTime {}
}
