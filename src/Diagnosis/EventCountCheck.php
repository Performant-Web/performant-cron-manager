<?php
/**
 * Event count anomaly check (SPEC §8 F4): thousands of single events from one hook.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

use Performant\CronManager\OwnerResolver;

/**
 * A plugin that schedules a single event on every page load without checking for one fills the cron
 * array, which every request loads. Only a warning: cron still runs, just slower.
 */
final class EventCountCheck implements Check {

	// Mike on #7: 1,000 single events with the same hook.
	private const THRESHOLD = 1000;

	/**
	 * Create the check.
	 *
	 * @param array<int, array<string, mixed>> $events Events as CronReader::events() returns them.
	 * @param OwnerResolver                    $owners Owner lookup, to name who schedules them.
	 */
	public function __construct( private array $events, private OwnerResolver $owners ) {}

	/**
	 * Run the check.
	 */
	public function run(): Result {
		$label = __( 'Number of single events per hook', 'performant-cron-manager' );
		$hooks = $this->flooded_hooks();
		if ( ! $hooks ) {
			return Result::pass( 'event_count', $label, array( 'threshold' => self::THRESHOLD ) );
		}

		$named = array();
		foreach ( $hooks as $hook ) {
			/* translators: 1: hook name, 2: number of events, 3: owner such as "Plugin: Akismet". */
			$named[] = sprintf( __( '%1$s (%2$s events, %3$s)', 'performant-cron-manager' ), $hook['hook'], number_format_i18n( $hook['count'] ), $hook['owner'] );
		}
		return Result::warn(
			'event_count',
			$label,
			sprintf(
				/* translators: 1: a number such as 1,000, 2: list of hooks with their counts and owners. */
				__( 'Some hooks have %1$s or more single (one-off) events waiting, which usually means a plugin schedules a new one on every page load: %2$s. A large cron list slows down every cron run.', 'performant-cron-manager' ),
				number_format_i18n( self::THRESHOLD ),
				implode( '; ', $named )
			),
			__( 'Update the plugin or theme named here, and tell its author if that doesn\'t help. Once it stops, the extra events can be deleted.', 'performant-cron-manager' ),
			array(
				'threshold' => self::THRESHOLD,
				'hooks'     => $hooks,
			)
		);
	}

	/**
	 * Hooks with at least THRESHOLD single events, most first.
	 *
	 * @return array<int, array{hook: string, owner: string, count: int}>
	 */
	private function flooded_hooks(): array {
		$counts = array();
		foreach ( $this->events as $event ) {
			if ( false === ( $event['schedule'] ?? false ) ) {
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
				'owner' => $this->owners->resolve( (string) $hook )['label'],
				'count' => $count,
			);
		}
		return $hooks;
	}
}
