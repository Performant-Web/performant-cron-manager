<?php
/**
 * WP-CLI commands: `wp performant-cron status` and `wp performant-cron events` (SPEC §9 #14).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Diagnosis\Diagnosis;

/**
 * Thin: parses and checks the options, then prints. Only register() and the two commands touch WP-CLI,
 * so the rest runs under PHPUnit without it.
 */
final class Cli {

	public const EVENT_FIELDS         = array( 'key', 'hook', 'owner', 'owner_type', 'status', 'schedule', 'interval', 'next_run', 'next_run_local', 'next_run_relative', 'args' );
	public const EVENT_DEFAULT_FIELDS = array( 'hook', 'owner', 'status', 'next_run_local', 'next_run_relative', 'schedule' );

	private const STATUS_FORMATS = array( 'table', 'csv', 'json', 'yaml' );
	private const EVENT_FORMATS  = array( 'table', 'csv', 'json', 'yaml', 'count' );

	/**
	 * Create the commands.
	 *
	 * @param EventTable $events Event list.
	 */
	public function __construct( private EventTable $events ) {}

	/**
	 * Register the commands with WP-CLI. Called only when WP-CLI is running.
	 */
	public function register(): void {
		\WP_CLI::add_command(
			'performant-cron status',
			array( $this, 'status' ),
			array(
				'shortdesc' => 'Show whether cron is running, when it last ran, and how many events are overdue.',
				'longdesc'  => "## EXAMPLES\n\n    wp performant-cron status\n    wp performant-cron status --format=json\n\nExit status: 0 when cron is running or only a warning applies; 1 when a check says cron has stopped.",
				'synopsis'  => array( self::format_synopsis( self::STATUS_FORMATS, 'table' ) ),
			)
		);
		\WP_CLI::add_command(
			'performant-cron events',
			array( $this, 'events' ),
			array(
				'shortdesc' => 'List WP-Cron events with their owner and status.',
				'longdesc'  => "## EXAMPLES\n\n    wp performant-cron events\n    wp performant-cron events --status=overdue --fields=hook,owner,next_run_relative\n    wp performant-cron events --owner=plugin --search=woocommerce --format=json\n    wp performant-cron events --status=overdue --format=count\n\nStatus: scheduled, overdue, paused (paused in Cron Manager), orphaned (no callback). Owner: plugin, theme, mu-plugin, core, unknown, orphaned.\nFields: " . implode( ', ', self::EVENT_FIELDS ) . '.',
				'synopsis'  => array(
					array(
						'type'        => 'assoc',
						'name'        => 'status',
						'optional'    => true,
						'description' => 'Only events with this status: ' . implode( ', ', EventTable::STATUSES ) . '.',
					),
					array(
						'type'        => 'assoc',
						'name'        => 'owner',
						'optional'    => true,
						'description' => 'Only events handled by this owner type: ' . implode( ', ', EventTable::OWNERS ) . '.',
					),
					array(
						'type'        => 'assoc',
						'name'        => 'search',
						'optional'    => true,
						'description' => 'Only events whose hook name contains this text (any case).',
					),
					array(
						'type'        => 'assoc',
						'name'        => 'fields',
						'optional'    => true,
						'default'     => implode( ',', self::EVENT_DEFAULT_FIELDS ),
						'description' => 'Comma-separated columns, in the order given.',
					),
					self::format_synopsis( self::EVENT_FORMATS, 'table' ),
				),
			)
		);
	}

	/**
	 * `wp performant-cron status`.
	 *
	 * @param array<int, string>   $args  Positional arguments (none).
	 * @param array<string, mixed> $assoc Options.
	 */
	public function status( array $args, array $assoc ): void {
		unset( $args );
		$options = self::status_options( $assoc );
		if ( is_string( $options ) ) {
			\WP_CLI::error( $options );
		}

		// No loopback spawn test here: it makes an HTTP request, and `status` should answer at once.
		$report = ( new StatusReport( $this->events, Diagnosis::for_site( false ), time() ) )->build();
		\WP_CLI\Utils\format_items( $options['format'], $report['rows'], array( 'item', 'value' ) );

		$code = StatusReport::exit_code( $report['status'] );
		if ( $code > 0 ) {
			\WP_CLI::halt( $code );
		}
	}

	/**
	 * `wp performant-cron events`.
	 *
	 * @param array<int, string>   $args  Positional arguments (none).
	 * @param array<string, mixed> $assoc Options.
	 */
	public function events( array $args, array $assoc ): void {
		unset( $args );
		$options = self::event_options( $assoc );
		if ( is_string( $options ) ) {
			\WP_CLI::error( $options );
		}

		$now     = time();
		$matches = $this->events->matching( $options['status'], $options['owner'], $options['search'], $now );
		if ( ! $matches ) {
			// A warning goes to stderr, so json, csv and count output stay clean on stdout.
			\WP_CLI::warning( 'No events match.' );
		}
		\WP_CLI\Utils\format_items( $options['format'], $this->event_rows( $matches, $now, $options['fields'] ), $options['fields'] );
	}

	/**
	 * Checked `status` options, or the message to show for the first bad one.
	 *
	 * @param array<string, mixed> $assoc Options as typed.
	 * @return array{format: string}|string
	 */
	public static function status_options( array $assoc ): array|string {
		$format = self::format_of( $assoc );
		$error  = self::unknown_value( 'format', $format, self::STATUS_FORMATS );
		return null === $error ? array( 'format' => $format ) : $error;
	}

	/**
	 * Checked `events` options, or the message to show for the first bad one. Empty filters mean no filter.
	 *
	 * @param array<string, mixed> $assoc Options as typed.
	 * @return array{status: string, owner: string, search: string, fields: string[], format: string}|string
	 */
	public static function event_options( array $assoc ): array|string {
		$status = (string) ( $assoc['status'] ?? '' );
		$owner  = (string) ( $assoc['owner'] ?? '' );
		$format = self::format_of( $assoc );
		$fields = (string) ( $assoc['fields'] ?? '' );
		// "hook,," is "hook"; nothing at all means the defaults.
		$names = array_values( array_filter( array_map( 'trim', explode( ',', $fields ) ), static fn( string $name ): bool => '' !== $name ) );
		if ( array() === $names ) {
			$names = self::EVENT_DEFAULT_FIELDS;
		}

		$error = self::unknown_value( 'status', $status, EventTable::STATUSES )
			?? self::unknown_value( 'owner', $owner, EventTable::OWNERS )
			?? self::unknown_value( 'format', $format, self::EVENT_FORMATS )
			?? self::unknown_fields( $names );
		if ( null !== $error ) {
			return $error;
		}

		return array(
			'status' => $status,
			'owner'  => $owner,
			'search' => (string) ( $assoc['search'] ?? '' ),
			'fields' => $names,
			'format' => $format,
		);
	}

	/**
	 * One row per event with only the requested fields, in the requested order.
	 *
	 * @param array<int, array<string, mixed>> $matches Events from EventTable::matching().
	 * @param int                              $now     Current time.
	 * @param string[]                         $fields  Columns.
	 * @return array<int, array<string, int|float|string>>
	 */
	public function event_rows( array $matches, int $now, array $fields ): array {
		$rows = array();
		foreach ( $matches as $event ) {
			$shown = $this->events->present( $event, $now );
			$full  = array(
				'key'               => (string) $shown['key'],
				'hook'              => (string) $shown['hook'],
				'owner'             => (string) $shown['owner']['label'],
				'owner_type'        => (string) $shown['owner']['type'],
				'status'            => (string) $shown['status'],
				'schedule'          => false === $shown['schedule'] ? '' : (string) $shown['schedule'],
				'interval'          => null === $shown['interval'] ? '' : (int) $shown['interval'],
				'next_run'          => (int) $shown['next_run'],
				'next_run_local'    => (string) $shown['next_run_local'],
				'next_run_relative' => (string) $shown['next_run_relative'],
				'args'              => (string) wp_json_encode( $shown['args'] ),
			);
			$row   = array();
			foreach ( $fields as $field ) {
				$row[ $field ] = $full[ $field ];
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * The format option, 'table' when empty.
	 *
	 * @param array<string, mixed> $assoc Options.
	 */
	private static function format_of( array $assoc ): string {
		$format = (string) ( $assoc['format'] ?? '' );
		return '' === $format ? 'table' : $format;
	}

	/**
	 * A synopsis entry for --format.
	 *
	 * @param string[] $formats  Formats offered.
	 * @param string   $fallback Format used when none is given.
	 * @return array<string, mixed>
	 */
	private static function format_synopsis( array $formats, string $fallback ): array {
		return array(
			'type'        => 'assoc',
			'name'        => 'format',
			'optional'    => true,
			'default'     => $fallback,
			'options'     => $formats,
			'description' => 'Output format: ' . implode( ', ', $formats ) . '.',
		);
	}

	/**
	 * The message for a value that isn't allowed, or null when it is (or is empty: no filter).
	 *
	 * @param string   $name    Option name, for the message.
	 * @param string   $value   Value typed.
	 * @param string[] $allowed Allowed values.
	 */
	private static function unknown_value( string $name, string $value, array $allowed ): ?string {
		if ( '' === $value || in_array( $value, $allowed, true ) ) {
			return null;
		}
		return sprintf( "Unknown %s '%s'. Use one of: %s.", $name, $value, implode( ', ', $allowed ) );
	}

	/**
	 * The message for the first field name that isn't a column, or null when all are.
	 *
	 * @param string[] $names Field names asked for.
	 */
	private static function unknown_fields( array $names ): ?string {
		foreach ( $names as $name ) {
			$error = self::unknown_value( 'field', $name, self::EVENT_FIELDS );
			if ( null !== $error ) {
				return $error;
			}
		}
		return null;
	}
}
