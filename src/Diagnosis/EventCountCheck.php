<?php
/**
 * Event count anomaly check (SPEC §8 F4): thousands of single events from one hook.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

use Performant\CronManager\OwnerResolver;

/**
 * A hook with 1,000 or more single (non-recurring) events usually means a plugin schedules
 * events faster than they run, or never cleans them up. It bloats the cron option.
 */
final class EventCountCheck implements Check {

	private const THRESHOLD = 1000;

	/**
	 * Create the check.
	 *
	 * @param array<int, array<string, mixed>> $events Events from CronReader::events().
	 * @param OwnerResolver                    $owners Names the owner of each hook found.
	 */
	public function __construct( private array $events, private OwnerResolver $owners ) {}

	/**
	 * Run the check.
	 */
	public function run(): Result {
		$label = __( 'Number of single events per hook', 'performant-cron-manager' );
		$hooks = $this->crowded_hooks();
		if ( ! $hooks ) {
			return Result::pass( 'event_count', $label, array( 'threshold' => self::THRESHOLD ) );
		}

		$names = array_map(
			/* translators: 1: hook name, 2: number of events, 3: owner such as "Plugin: WooCommerce". */
			static fn( array $hook ): string => sprintf( __( '%1$s (%2$s events; %3$s)', 'performant-cron-manager' ), $hook['hook'], number_format_i18n( $hook['count'] ), $hook['owner'] ),
			$hooks
		);
		return Result::warn(
			'event_count',
			$label,
			sprintf(
				/* translators: 1: threshold such as "1,000", 2: list of hooks with their counts and owners. */
				__( 'These hooks have %1$s or more single events scheduled, which usually means a plugin schedules them faster than they run or never cleans them up: %2$s.', 'performant-cron-manager' ),
				number_format_i18n( self::THRESHOLD ),
				implode( ', ', $names )
			),
			__( 'Update the plugin that owns the hook, or report this to its author: it should schedule an event only when none is waiting, or use a recurring event.', 'performant-cron-manager' ),
			array(
				'threshold' => self::THRESHOLD,
				'hooks'     => $hooks,
			)
		);
	}

	/**
	 * Hooks with at least THRESHOLD single events, most first.
	 *
	 * @return array<int, array{hook: string, count: int, owner: string}>
	 */
	private function crowded_hooks(): array {
		$counts = array();
		foreach ( $this->events as $event ) {
			if ( empty( $event['schedule'] ) ) {
				$hook            = (string) $event['hook'];
				$counts[ $hook ] = ( $counts[ $hook ] ?? 0 ) + 1;
			}
		}
		arsort( $counts );

		$hooks = array();
		foreach ( $counts as $hook => $count ) {
			if ( $count < self::THRESHOLD ) {
				break;
			}
			$hooks[] = array(
				'hook'  => (string) $hook,
				'count' => $count,
				'owner' => $this->owners->resolve( (string) $hook )['label'],
			);
		}
		return $hooks;
	}
}
