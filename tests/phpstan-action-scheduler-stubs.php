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

		/**
		 * @param int|string $action_id Action id.
		 */
		abstract public function fetch_action( $action_id ): ActionScheduler_Action;

		/**
		 * @param string|int $action_id Action id.
		 */
		abstract public function delete_action( $action_id );
	}

	interface ActionScheduler_Schedule {
		public function get_date(): ?DateTime;
	}

	class ActionScheduler_Action {
		public function get_hook(): string {}
		/** @return array<mixed> */
		public function get_args(): array {}
		public function get_schedule(): ActionScheduler_Schedule {}
		public function get_group(): string {}
	}

	class ActionScheduler_LogEntry {
		public function get_date(): DateTime {}
		public function get_message(): string {}
	}

	abstract class ActionScheduler_Logger {
		/**
		 * @param int|string $action_id Action id.
		 * @return ActionScheduler_LogEntry[]
		 */
		abstract public function get_logs( $action_id );
	}

	abstract class ActionScheduler_Lock {
		/**
		 * @param string $lock_type Lock type.
		 */
		public function is_locked( $lock_type ): bool {}
	}

	abstract class ActionScheduler {
		public static function store(): ActionScheduler_Store {}
		public static function logger(): ActionScheduler_Logger {}

		public static function lock(): ActionScheduler_Lock {}
	}

	/**
	 * @param mixed  $date_string A timestamp, date string or DateTime; null for now.
	 * @param string $timezone    Time zone name.
	 */
	function as_get_datetime_object( $date_string = null, $timezone = 'UTC' ): DateTime {}
}
