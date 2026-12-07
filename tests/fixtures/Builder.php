<?php
/**
 * Builds deterministic test data for Cron Manager (factory QUALITY.md §4): cron events and Action Scheduler rows.
 *
 * Every fixture hook starts with "fixture_" and every Action Scheduler group with "fixture-", so reset()
 * removes exactly what was built and nothing else.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests\Fixtures;

use ActionScheduler_IntervalSchedule;
use ActionScheduler_LoggerSchema;
use ActionScheduler_SimpleSchedule;
use ActionScheduler_StoreSchema;
use RuntimeException;

/**
 * Deterministic fixture builder. Timestamps are offsets from now, so "past due" stays past due.
 */
final class Builder {

	public const HOOK_PREFIX  = 'fixture_';
	public const GROUP_PREFIX = 'fixture-';

	private const BATCH = 1000;

	/**
	 * Cron hooks and their recurrence (false = single event). Names mimic common plugin jobs.
	 */
	private const CRON_HOOKS = array(
		'shop_sync_inventory'    => 'hourly',
		'shop_cleanup_sessions'  => 'twicedaily',
		'seo_rebuild_sitemap'    => 'daily',
		'backup_run_nightly'     => 'daily',
		'mailer_send_digest'     => 'weekly',
		'forms_purge_entries'    => 'daily',
		'cache_preload'          => 'hourly',
		'security_scan'          => 'twicedaily',
		'social_publish_post'    => false,
		'mailer_send_campaign'   => false,
		'importer_process_batch' => false,
		'orphan_from_deleted'    => 'daily',
	);

	/**
	 * Action Scheduler hooks: name => recurring interval in seconds (0 = single action).
	 */
	private const AS_HOOKS = array(
		'wc_cleanup_draft_orders'       => DAY_IN_SECONDS,
		'wc_admin_import_order'         => 0,
		'wc_product_lookup_update'      => 0,
		'wc_webhook_deliver'            => 0,
		'mailer_queue_send'             => 0,
		'subscriptions_renewal_payment' => 0,
		'analytics_aggregate_daily'     => DAY_IN_SECONDS,
		'feed_generate_product_feed'    => HOUR_IN_SECONDS,
	);

	private const AS_GROUPS = array( 'woocommerce-db-updates', 'wc-admin-data', 'mailer', 'subscriptions' );

	private const FAILURE_MESSAGES = array(
		'action failed via WP Cron: Fixture: request timed out after 30 seconds',
		'action failed via WP Cron: Fixture: Allowed memory size exhausted',
		'action failed via Async Request: Fixture: remote API returned 500',
		'action marked as failed after 300 seconds. Unknown error occurred.',
	);

	/**
	 * Seed for mt_rand, so every run builds the same data.
	 *
	 * @param int $seed Random seed.
	 */
	public function __construct( private int $seed = 42 ) {}

	/**
	 * Add $count fixture cron events. Returns the number of fixture events now in the cron array.
	 *
	 * @param int $count Number of events.
	 */
	public function cron_events( int $count ): int {
		mt_srand( $this->seed ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- deterministic fixtures.
		$cron      = $this->cron_without_fixtures();
		$schedules = wp_get_schedules();
		$hooks     = array_keys( self::CRON_HOOKS );
		$now       = time();

		for ( $i = 0; $i < $count; $i++ ) {
			$name       = $hooks[ $i % count( $hooks ) ];
			$recurrence = self::CRON_HOOKS[ $name ];
			$args       = $this->cron_args( $i );
			// About one in ten is past due (up to two hours late); the rest spread over the next week.
			$offset    = mt_rand( 1, 10 ) === 1 ? -mt_rand( 60, 2 * HOUR_IN_SECONDS ) : mt_rand( 60, WEEK_IN_SECONDS ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand
			$timestamp = $now + $offset;
			$key       = md5( serialize( $args ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- WordPress keys cron events this way.
			while ( isset( $cron[ $timestamp ][ self::HOOK_PREFIX . $name ][ $key ] ) ) {
				++$timestamp; // Same hook, args and second would overwrite an event; move it along.
			}

			$event = array(
				'schedule' => $recurrence,
				'args'     => $args,
			);
			if ( false !== $recurrence ) {
				$event['interval'] = $schedules[ $recurrence ]['interval'];
			}
			$cron[ $timestamp ][ self::HOOK_PREFIX . $name ][ $key ] = $event;
		}

		ksort( $cron );
		_set_cron_array( $cron );
		return $this->count_cron_events();
	}

	/**
	 * Add $count fixture Action Scheduler actions (with groups and log entries). Returns the number of fixture actions.
	 *
	 * @param int $count Number of actions.
	 * @throws RuntimeException When Action Scheduler or its tables are missing.
	 */
	public function action_scheduler_rows( int $count ): int {
		$this->require_action_scheduler();
		mt_srand( $this->seed + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- deterministic fixtures.

		$groups = $this->ensure_groups();
		$hooks  = array_keys( self::AS_HOOKS );
		$now    = time();

		for ( $done = 0; $done < $count; $done += self::BATCH ) {
			$rows = array();
			$end  = min( $count, $done + self::BATCH );
			for ( $i = $done; $i < $end; $i++ ) {
				$name   = $hooks[ $i % count( $hooks ) ];
				$rows[] = $this->action_row( self::HOOK_PREFIX . $name, self::AS_HOOKS[ $name ], $i, $groups, $now );
			}
			$this->insert_actions( $rows );
		}

		$this->insert_logs();
		return $this->count_action_scheduler_rows();
	}

	/**
	 * Remove every fixture cron event and Action Scheduler row (and nothing else).
	 */
	public function reset(): void {
		global $wpdb;
		_set_cron_array( $this->cron_without_fixtures() );

		if ( ! $this->has_action_scheduler_tables() ) {
			return;
		}
		$like = $wpdb->esc_like( self::HOOK_PREFIX ) . '%';
		$wpdb->query( $wpdb->prepare( "DELETE l FROM {$wpdb->prefix}actionscheduler_logs l JOIN {$wpdb->prefix}actionscheduler_actions a ON a.action_id = l.action_id WHERE a.hook LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE hook LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_groups WHERE slug LIKE %s", $wpdb->esc_like( self::GROUP_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name.
	}

	/**
	 * Number of fixture events in the cron array.
	 */
	public function count_cron_events(): int {
		$count = 0;
		foreach ( _get_cron_array() as $hooks ) {
			foreach ( $hooks as $hook => $events ) {
				if ( str_starts_with( (string) $hook, self::HOOK_PREFIX ) ) {
					$count += count( $events );
				}
			}
		}
		return $count;
	}

	/**
	 * Number of fixture Action Scheduler actions.
	 */
	public function count_action_scheduler_rows(): int {
		global $wpdb;
		if ( ! $this->has_action_scheduler_tables() ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE hook LIKE %s", $wpdb->esc_like( self::HOOK_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name.
	}

	/**
	 * The cron array with every fixture event removed.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function cron_without_fixtures(): array {
		$cron = array();
		foreach ( _get_cron_array() as $timestamp => $hooks ) {
			foreach ( $hooks as $hook => $events ) {
				if ( ! str_starts_with( (string) $hook, self::HOOK_PREFIX ) ) {
					$cron[ $timestamp ][ $hook ] = $events;
				}
			}
		}
		return $cron;
	}

	/**
	 * Args in the three shapes the events screen and delete-with-args must handle (SPEC P12).
	 *
	 * @param int $i Event index.
	 * @return array<mixed>
	 */
	private function cron_args( int $i ): array {
		switch ( $i % 3 ) {
			case 0:
				return array();
			case 1:
				return array( $i, 'site-' . ( $i % 7 ) );
			default:
				return array(
					array(
						'id'      => $i,
						'options' => array(
							'retry' => 0 === $i % 2,
							'tags'  => array( 'a', 'b' ),
						),
					),
				);
		}
	}

	/**
	 * One actionscheduler_actions row. Status mix: mostly completed history (the usual table bloat),
	 * a pending queue with some past due, failures, cancellations and a few stuck in progress.
	 *
	 * @param string          $hook     Hook name.
	 * @param int             $interval Recurring interval in seconds, 0 for single.
	 * @param int             $i        Row index.
	 * @param array<int, int> $groups   Group ids.
	 * @param int             $now      Current time.
	 * @return array<int, int|string|null>
	 */
	private function action_row( string $hook, int $interval, int $i, array $groups, int $now ): array {
		// phpcs:disable WordPress.WP.AlternativeFunctions.rand_mt_rand
		$roll = mt_rand( 1, 1000 );
		if ( $roll <= 750 ) {
			$status = 'complete';
			$time   = $now - mt_rand( HOUR_IN_SECONDS, 90 * DAY_IN_SECONDS );
		} elseif ( $roll <= 900 ) {
			$status = 'pending';
			$time   = mt_rand( 1, 5 ) === 1 ? $now - mt_rand( 600, 3 * DAY_IN_SECONDS ) : $now + mt_rand( 60, 30 * DAY_IN_SECONDS );
		} elseif ( $roll <= 975 ) {
			$status = 'failed';
			$time   = $now - mt_rand( HOUR_IN_SECONDS, 30 * DAY_IN_SECONDS );
		} elseif ( $roll <= 995 ) {
			$status = 'canceled';
			$time   = $now - mt_rand( HOUR_IN_SECONDS, 60 * DAY_IN_SECONDS );
		} else {
			$status = 'in-progress';
			$time   = $now - mt_rand( 60, HOUR_IN_SECONDS );
		}
		$attempted = in_array( $status, array( 'complete', 'failed', 'in-progress' ), true );
		$group_id  = mt_rand( 0, count( $groups ) );
		// phpcs:enable WordPress.WP.AlternativeFunctions.rand_mt_rand

		$date     = as_get_datetime_object( $time );
		$schedule = $interval > 0 ? new ActionScheduler_IntervalSchedule( $date, $interval ) : new ActionScheduler_SimpleSchedule( $date );
		$gmt      = gmdate( 'Y-m-d H:i:s', $time );
		$attempt  = $attempted ? gmdate( 'Y-m-d H:i:s', $time + 1 + ( $i % 120 ) ) : '0000-00-00 00:00:00';

		return array(
			$hook,
			$status,
			$gmt,
			$gmt,
			10,
			(string) wp_json_encode( array( 'id' => $i ) ),
			serialize( $schedule ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Action Scheduler stores schedules serialized.
			$group_id > 0 ? $groups[ $group_id - 1 ] : 0,
			$attempted ? 1 : 0,
			$attempt,
			$attempt,
		);
	}

	/**
	 * Insert a batch of action rows in one query.
	 *
	 * @param array<int, array<int, int|string|null>> $rows Rows from action_row().
	 */
	private function insert_actions( array $rows ): void {
		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $rows ), '(%s, %s, %s, %s, %d, %s, %s, %d, %d, %s, %s)' ) );
		$values       = array_merge( ...$rows );
		$sql          = "INSERT INTO {$wpdb->prefix}actionscheduler_actions (hook, status, scheduled_date_gmt, scheduled_date_local, priority, args, schedule, group_id, attempts, last_attempt_gmt, last_attempt_local) VALUES {$placeholders}";
		$wpdb->query( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
	}

	/**
	 * Log entries like Action Scheduler writes them: "action created" for every action,
	 * then a completion or failure line.
	 */
	private function insert_logs(): void {
		global $wpdb;
		$actions = "{$wpdb->prefix}actionscheduler_actions";
		$logs    = "{$wpdb->prefix}actionscheduler_logs";
		$like    = $wpdb->esc_like( self::HOOK_PREFIX ) . '%';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$logs} (action_id, message, log_date_gmt, log_date_local) SELECT action_id, 'action created', scheduled_date_gmt, scheduled_date_local FROM {$actions} WHERE hook LIKE %s", $like ) );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$logs} (action_id, message, log_date_gmt, log_date_local) SELECT action_id, 'action complete via WP Cron', last_attempt_gmt, last_attempt_local FROM {$actions} WHERE hook LIKE %s AND status = 'complete'", $like ) );
		foreach ( self::FAILURE_MESSAGES as $n => $message ) {
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$logs} (action_id, message, log_date_gmt, log_date_local) SELECT action_id, %s, last_attempt_gmt, last_attempt_local FROM {$actions} WHERE hook LIKE %s AND status = 'failed' AND MOD(action_id, %d) = %d", $message, $like, count( self::FAILURE_MESSAGES ), $n ) );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Create the fixture groups if needed; returns their ids.
	 *
	 * @return array<int, int>
	 */
	private function ensure_groups(): array {
		global $wpdb;
		$ids = array();
		foreach ( self::AS_GROUPS as $slug ) {
			$slug = self::GROUP_PREFIX . $slug;
			$id   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT group_id FROM {$wpdb->prefix}actionscheduler_groups WHERE slug = %s", $slug ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name.
			if ( 0 === $id ) {
				$wpdb->insert( "{$wpdb->prefix}actionscheduler_groups", array( 'slug' => $slug ) );
				$id = (int) $wpdb->insert_id;
			}
			$ids[] = $id;
		}
		return $ids;
	}

	/**
	 * Fail clearly when Action Scheduler isn't there.
	 *
	 * @throws RuntimeException When Action Scheduler or its tables are missing.
	 */
	private function require_action_scheduler(): void {
		// On a fresh site Action Scheduler creates its tables lazily; create them the way it does.
		if ( class_exists( ActionScheduler_StoreSchema::class ) && ! $this->has_action_scheduler_tables() ) {
			( new ActionScheduler_StoreSchema() )->register_tables( true );
			( new ActionScheduler_LoggerSchema() )->register_tables( true );
		}
		if ( ! class_exists( ActionScheduler_SimpleSchedule::class ) ) {
			throw new RuntimeException( esc_html( 'Action Scheduler is not active (active plugins: ' . implode( ', ', (array) get_option( 'active_plugins', array() ) ) . '). It is installed by .wp-env.json; restart wp-env.' ) );
		}
		if ( ! $this->has_action_scheduler_tables() ) {
			global $wpdb;
			throw new RuntimeException( esc_html( sprintf( 'Action Scheduler table %s is missing and could not be created. Last database error: %s', $wpdb->prefix . 'actionscheduler_actions', $wpdb->last_error ) ) );
		}
	}

	/**
	 * Whether the Action Scheduler tables exist.
	 */
	private function has_action_scheduler_tables(): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'actionscheduler_actions';
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}
