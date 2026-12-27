<?php
/**
 * Event count anomaly check (SPEC §8 F4).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

use Performant\CronManager\OwnerResolver;

/**
 * Thousands of one-off events from one hook clog the cron array: every cron run and every page that
 * checks the schedule reads it whole. Warning only, at 1,000 or more (#7, Mike's 12-11 decision 3):
 * cron still runs. Read-only: clean-up is the Events tab's.
 */
final class EventCountCheck implements Check {

	private const THRESHOLD = 1000;
	private const MAX_HOOKS = 5;

	/**
	 * Create the check.
	 *
	 * @param array<int, array<string, mixed>> $events Events as CronReader::events() returns them.
	 * @param OwnerResolver                    $owners Owner resolver (it caches per hook).
	 */
	public function __construct( private array $events, private OwnerResolver $owners ) {}

	/**
	 * Run the check.
	 */
	public function run(): Result {
		$label = __( 'Number of one-off events per hook', 'performant-cron-manager' );
		$hooks = $this->flagged();
		if ( array() === $hooks ) {
			return Result::pass( 'event_count', $label, array( 'hooks' => array() ) );
		}

		$top   = $hooks[0];
		$owner = $this->owners->resolve( $top['hook'] );
		return Result::warn(
			'event_count',
			$label,
			$this->cause( $top['hook'], $top['count'], $owner ),
			$this->fix( $owner ),
			array( 'hooks' => $hooks )
		);
	}

	/**
	 * The fix for the largest hook.
	 *
	 * @param array{type: string, slug: string, label: string} $owner Its owner.
	 */
	private function fix( array $owner ): string {
		if ( 'orphaned' === $owner['type'] ) {
			return __( 'If no plugin still uses these events, remove them from the Events tab.', 'performant-cron-manager' );
		}
		return sprintf(
			/* translators: %s: owner, such as "Plugin: WooCommerce". */
			__( 'Update or contact %s; if it is no longer used, deactivate it and remove its events from the Events tab.', 'performant-cron-manager' ),
			$owner['label']
		);
	}

	/**
	 * Hooks with THRESHOLD or more single events, largest first, at most MAX_HOOKS.
	 *
	 * @return array<int, array{hook: string, count: int, owner: string}>
	 */
	private function flagged(): array {
		$counts = array();
		foreach ( $this->events as $event ) {
			if ( empty( $event['schedule'] ) && isset( $event['hook'] ) ) {
				$hook            = (string) $event['hook'];
				$counts[ $hook ] = ( $counts[ $hook ] ?? 0 ) + 1;
			}
		}
		$counts = array_filter( $counts, static fn( int $count ): bool => $count >= self::THRESHOLD );
		arsort( $counts );

		$hooks = array();
		foreach ( array_slice( $counts, 0, self::MAX_HOOKS, true ) as $hook => $count ) {
			$hooks[] = array(
				'hook'  => (string) $hook,
				'count' => $count,
				'owner' => $this->owners->resolve( (string) $hook )['label'],
			);
		}
		return $hooks;
	}

	/**
	 * The plain cause for the largest hook.
	 *
	 * @param string                                           $hook  Hook name.
	 * @param int                                              $count Single events of it.
	 * @param array{type: string, slug: string, label: string} $owner Its owner.
	 */
	private function cause( string $hook, int $count, array $owner ): string {
		if ( 'orphaned' === $owner['type'] ) {
			return sprintf(
				/* translators: 1: number of events, 2: hook name. */
				__( '%1$s one-off %2$s events have no handler seen on this request: often the plugin that scheduled them is gone, but one that adds its handler only on admin or cron requests looks the same. That many slows down every cron run and every page that checks the schedule.', 'performant-cron-manager' ),
				number_format_i18n( $count ),
				$hook
			);
		}
		return sprintf(
			/* translators: 1: owner, such as "Plugin: WooCommerce", 2: number of events, 3: hook name. */
			__( '%1$s has scheduled %2$s one-off %3$s events. That many slows down every cron run and every page that checks the schedule.', 'performant-cron-manager' ),
			$owner['label'],
			number_format_i18n( $count ),
			$hook
		);
	}
}
