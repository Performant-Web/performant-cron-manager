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
		 * @param int $action_id Action id.
		 * @return DateTime When the action is scheduled to run.
		 */
		abstract public function get_date( $action_id );
	}

	abstract class ActionScheduler {
		public static function store(): ActionScheduler_Store {}
	}

	/**
	 * @param mixed  $date_string A timestamp, date string or DateTime; null for now.
	 * @param string $timezone    Time zone name.
	 */
	function as_get_datetime_object( $date_string = null, $timezone = 'UTC' ): DateTime {}
}
