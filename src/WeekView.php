<?php
/**
 * The coming week's events, by site-time day (SPEC §8 F13, §9 component 19).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Rest\Rest;
use Performant\CronManager\Core\RunLog\RunLog;

/**
 * Builds the "coming up" half of GET /week. Read-only; one cron-array read.
 *
 * @phpstan-type Line array{hook: string, owner: array{type: string, slug: string, label: string, also: list<string>}, recurrence: string, timestamp: int, paused: bool, overdue: bool}
 * @phpstan-type Group array{day: string, events: list<Line>, more: list<array{hook: string, count: int}>}
 */
final class WeekView {

	// Marker for the first group: events more than the grace past due.
	public const OVERDUE_DAY = 'overdue';

	private const DAYS         = 7;
	private const PER_HOOK_CAP = 50;
	private const TOTAL_CAP    = 500;

	/**
	 * Cron reader.
	 *
	 * @var CronReader
	 */
	private CronReader $reader;

	/**
	 * Owner resolver.
	 *
	 * @var OwnerResolver
	 */
	private OwnerResolver $owners;

	/**
	 * Run log; null when only the coming-week half is wanted.
	 *
	 * @var RunLog|null
	 */
	private ?RunLog $log;

	/**
	 * The site-time day last looked up: from, to (exclusive), Y-m-d.
	 *
	 * @var array{0: int, 1: int, 2: string}|null
	 */
	private ?array $day_span = null;

	/**
	 * Constructor.
	 *
	 * @param CronReader    $reader Cron reader.
	 * @param OwnerResolver $owners Owner resolver.
	 * @param RunLog|null   $log    Run log.
	 */
	public function __construct( CronReader $reader, OwnerResolver $owners, ?RunLog $log = null ) {
		$this->reader = $reader;
		$this->owners = $owners;
		$this->log    = $log;
	}

	/**
	 * Registers GET /week.
	 *
	 * @param Rest $rest REST base.
	 */
	public function add_to( Rest $rest ): void {
		$rest->route( '/week', 'GET', 'manage_options', fn() => $this->response( time() ) );
	}

	/**
	 * The route's body: both halves; a log problem costs only the right half.
	 *
	 * @param int $now Current Unix time.
	 * @return array{upcoming: list<Group>, failures: array<int, mixed>, log_error: array{code: string, message: string}|null}
	 */
	public function response( int $now ): array {
		$failures  = array();
		$log_error = null;
		if ( null !== $this->log && ! $this->log->table_exists() ) {
			$log_error = array(
				'code'    => 'perfcron_log_missing',
				'message' => __( 'Run log unavailable: table missing.', 'performant-cron-manager' ),
			);
		} elseif ( null !== $this->log ) {
			$found = $this->failures( $now );
			if ( null === $found ) {
				$log_error = array(
					'code'    => 'perfcron_log_unreadable',
					'message' => __( "Couldn't read the run log.", 'performant-cron-manager' ),
				);
			} else {
				$failures = $found;
			}
		}
		return array(
			'upcoming'  => $this->upcoming( $now ),
			'failures'  => $failures,
			'log_error' => $log_error,
		);
	}

	/**
	 * Failed runs of the last seven site-time days (today and the six before), newest day first.
	 * Null when the log can't be read.
	 *
	 * @param int $now Current Unix time.
	 * @return list<array{day: string, hooks: list<array{hook: string, owner: string, count: int, last_error: string, last_at: int}>}>|null
	 */
	public function failures( int $now ): ?array {
		if ( null === $this->log ) {
			return array();
		}
		$zone   = wp_timezone();
		$day    = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $zone )->setTime( 0, 0 );
		$starts = array();
		$names  = array();
		for ( $i = self::DAYS - 1; $i >= 0; $i-- ) {
			$date     = $day->modify( "-$i day" );
			$starts[] = $date->getTimestamp();
			$names[]  = $date->format( 'Y-m-d' );
		}
		$rows = $this->log->failures_by_day( $starts, $now + 1 );
		if ( null === $rows ) {
			return null;
		}
		$labels = $this->owners->stored_labels( array_column( $rows, 'owner' ) );
		$groups = array();
		foreach ( $rows as $row ) {
			$groups[ $row['day'] ][] = array(
				'hook'       => $row['hook'],
				'owner'      => $labels[ $row['owner'] ] ?? $row['owner'],
				'count'      => $row['count'],
				'last_error' => (string) strtok( trim( $row['error'] ) . "\n", "\r\n" ),
				'last_at'    => $row['last_at'],
			);
		}
		krsort( $groups );
		$result = array();
		foreach ( $groups as $index => $hooks ) {
			$result[] = array(
				'day'   => $names[ $index ],
				'hooks' => $hooks,
			);
		}
		return $result;
	}

	/**
	 * The next seven days, one group per site-time day, "overdue" group first.
	 *
	 * @param int $now Current Unix time.
	 * @return list<Group>
	 */
	public function upcoming( int $now ): array {
		$end      = $now + self::DAYS * DAY_IN_SECONDS;
		$grace    = CronReader::overdue_grace();
		$names    = wp_get_schedules();
		$groups   = array();
		$kept     = array();
		$per_hook = array();
		$lines    = array();
		$extra    = array(); // Occurrences counted, not built: day => hook => count.
		foreach ( $this->reader->described( $this->owners, $now ) as $event ) {
			$recurrence  = $this->recurrence( $event['schedule'], $names );
			$occurrences = $this->occurrences( $event, $now, $end, $grace );
			foreach ( $occurrences as $occurrence ) {
				$lines[] = array(
					'day'  => $occurrence['overdue'] ? self::OVERDUE_DAY : $this->day( max( $occurrence['timestamp'], $now ) ),
					'line' => array(
						'hook'       => $event['hook'],
						'owner'      => $event['owner'],
						'recurrence' => $recurrence,
						'timestamp'  => $occurrence['timestamp'],
						'paused'     => $event['paused'],
						'overdue'    => $occurrence['overdue'],
					),
				);
			}
			foreach ( $this->uncounted( $event, $now, $end, count( $occurrences ) ) as $day => $count ) {
				$extra[ $day ][ $event['hook'] ] = ( $extra[ $day ][ $event['hook'] ] ?? 0 ) + $count;
			}
		}

		$times = array();
		$hooks = array();
		foreach ( $lines as $item ) {
			$times[] = $item['line']['timestamp'];
			$hooks[] = $item['line']['hook'];
		}
		array_multisort( $times, SORT_ASC, SORT_NUMERIC, $hooks, SORT_ASC, SORT_STRING, $lines );
		foreach ( $lines as $item ) {
			$hook = $item['line']['hook'];
			$day  = $item['day'];
			if ( count( $kept ) >= self::TOTAL_CAP || ( $per_hook[ $hook ] ?? 0 ) >= self::PER_HOOK_CAP ) {
				$extra[ $day ][ $hook ] = ( $extra[ $day ][ $hook ] ?? 0 ) + 1;
				continue;
			}
			$per_hook[ $hook ]          = ( $per_hook[ $hook ] ?? 0 ) + 1;
			$kept[]                     = $item;
			$groups[ $day ]['events'][] = $item['line'];
		}
		foreach ( array_keys( $extra ) as $day ) {
			$groups[ $day ]['events'] = $groups[ $day ]['events'] ?? array();
		}

		return $this->finish( $groups, $extra );
	}

	/**
	 * Orders the groups (overdue first, then by date) and adds each group's "more" list.
	 *
	 * @param array<string, array{events: list<Line>}> $groups Lines by day.
	 * @param array<string, array<string, int>>        $extra   Left-out counts by day and hook.
	 * @return list<Group>
	 */
	private function finish( array $groups, array $extra ): array {
		uksort(
			$groups,
			static fn( string $a, string $b ) => array( self::OVERDUE_DAY === $a ? 0 : 1, $a ) <=> array( self::OVERDUE_DAY === $b ? 0 : 1, $b )
		);
		$result = array();
		foreach ( $groups as $day => $group ) {
			$more = array();
			foreach ( $extra[ $day ] ?? array() as $hook => $count ) {
				$more[] = array(
					'hook'  => (string) $hook,
					'count' => $count,
				);
			}
			usort( $more, static fn( array $a, array $b ) => strcmp( $a['hook'], $b['hook'] ) );
			$result[] = array(
				'day'    => (string) $day,
				'events' => $group['events'],
				'more'   => $more,
			);
		}
		return $result;
	}

	/**
	 * The first occurrences of one event that are in the window, at most 50 (more can't survive the per-hook cap).
	 *
	 * @param array{timestamp: int, interval: int|null, schedule: string|false, status: string} $event Event.
	 * @param int                                                                               $now   Now.
	 * @param int                                                                               $end   End of the window.
	 * @param int                                                                               $grace Overdue grace.
	 * @return list<array{timestamp: int, overdue: bool}>
	 */
	private function occurrences( array $event, int $now, int $end, int $grace ): array {
		$first = $event['timestamp'];
		$list  = array();
		if ( $first < $now && ( 'overdue' === $event['status'] || $first >= $now - $grace ) ) {
			$list[] = array(
				'timestamp' => $first,
				'overdue'   => 'overdue' === $event['status'],
			);
		}
		$interval = $this->interval( $event );
		$t        = $this->first_in_window( $first, $interval, $now );
		$count    = count( $list );
		while ( null !== $t && $t < $end && $count < self::PER_HOOK_CAP ) {
			++$count;
			$list[] = array(
				'timestamp' => $t,
				'overdue'   => false,
			);
			$t     += $interval;
			if ( 0 === $interval ) {
				break;
			}
		}
		return $list;
	}

	/**
	 * Occurrences past the ones occurrences() built, counted per site-time day by arithmetic.
	 *
	 * @param array{timestamp: int, interval: int|null, schedule: string|false, status: string} $event Event.
	 * @param int                                                                               $now   Now.
	 * @param int                                                                               $end   End of the window.
	 * @param int                                                                               $built How many occurrences() built.
	 * @return array<string, int> Day => count.
	 */
	private function uncounted( array $event, int $now, int $end, int $built ): array {
		$interval = $this->interval( $event );
		if ( 0 === $interval ) {
			return array();
		}
		if ( $built < self::PER_HOOK_CAP ) {
			return array();
		}
		$last  = $this->first_in_window( $event['timestamp'], $interval, $now );
		$first = $event['timestamp'] < $now && ( 'overdue' === $event['status'] || $event['timestamp'] >= $now - CronReader::overdue_grace() ) ? 1 : 0;
		$from  = (int) $last + ( self::PER_HOOK_CAP - $first ) * $interval;
		$out   = array();
		$zone  = wp_timezone();
		$date  = new \DateTimeImmutable( '@' . $from );
		$date  = $date->setTimezone( $zone )->setTime( 0, 0 );
		while ( $date->getTimestamp() < $end ) {
			$next  = $date->modify( '+1 day' );
			$lo    = max( $date->getTimestamp(), $from );
			$hi    = min( $next->getTimestamp(), $end );
			$count = $hi > $lo ? (int) ( ceil( ( $hi - $event['timestamp'] ) / $interval ) - ceil( ( $lo - $event['timestamp'] ) / $interval ) ) : 0;
			if ( $count > 0 ) {
				$out[ $date->format( 'Y-m-d' ) ] = $count;
			}
			$date = $next;
		}
		return $out;
	}

	/**
	 * Repeat interval in seconds; 0 for an event that doesn't repeat.
	 *
	 * @param array{interval: int|null, schedule: string|false} $event Event.
	 */
	private function interval( array $event ): int {
		return false !== $event['schedule'] && null !== $event['interval'] && $event['interval'] > 0 ? $event['interval'] : 0;
	}

	/**
	 * First occurrence at or after now, or null when a one-off event is already past.
	 *
	 * @param int $first       The stored timestamp.
	 * @param int $interval Interval, 0 for none.
	 * @param int $now           Now.
	 */
	private function first_in_window( int $first, int $interval, int $now ): ?int {
		if ( $first >= $now ) {
			return $first;
		}
		return 0 === $interval ? null : $first + (int) ceil( ( $now - $first ) / $interval ) * $interval;
	}

	/**
	 * Site-time date of a timestamp.
	 *
	 * @param int $timestamp Unix time.
	 */
	private function day( int $timestamp ): string {
		// Occurrences are many and fall in few days: keep the last day's span instead of formatting each one.
		if ( null !== $this->day_span && $timestamp >= $this->day_span[0] && $timestamp < $this->day_span[1] ) {
			return $this->day_span[2];
		}
		$date           = ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( wp_timezone() );
		$start          = $date->setTime( 0, 0 );
		$this->day_span = array( $start->getTimestamp(), $start->modify( '+1 day' )->getTimestamp(), $start->format( 'Y-m-d' ) );
		return $this->day_span[2];
	}

	/**
	 * The schedule's display name, or "Non-repeating".
	 *
	 * @param string|false             $schedule Schedule name.
	 * @param array<int|string, mixed> $names       wp_get_schedules().
	 */
	private function recurrence( string|false $schedule, array $names ): string {
		if ( false === $schedule ) {
			return __( 'Non-repeating', 'performant-cron-manager' );
		}
		$display = is_array( $names[ $schedule ] ?? null ) ? ( $names[ $schedule ]['display'] ?? '' ) : '';
		return is_string( $display ) && '' !== $display ? $display : $schedule;
	}
}
