<?php
/**
 * F6 tick recorder: inside cron requests, record the tick and time every due hook (SPEC §8 F6, §9 #5).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\RunLog\RunLog;

/**
 * Does nothing outside cron requests (SPEC §6.4). In one, it stores the tick time, puts a priority
 * bookend around each due hook, and writes the rows in one go at shutdown, then prunes the log.
 * A fatal error in a hook is attributed to the hook that was running.
 */
final class TickRecorder {

	public const LAST_TICK_OPTION = 'perfcron_last_tick';

	/**
	 * Error types that end the request.
	 *
	 * @var int[]
	 */
	private const FATAL_TYPES = array( E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE, E_RECOVERABLE_ERROR );

	/**
	 * Hooks still running, innermost last: each is [hook, start time].
	 *
	 * @var array<int, array{0: string, 1: float}>
	 */
	private array $running = array();

	/**
	 * Finished runs waiting for shutdown.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $rows = array();

	/**
	 * Owner of each watched hook, resolved before our bookends were added to it.
	 *
	 * @var array<string, array{type: string, slug: string, label: string}>
	 */
	private array $owner_of = array();

	/**
	 * One id for every row of this cron request.
	 *
	 * @var string
	 */
	private string $run_id;

	/**
	 * Holds paused events' callbacks back during their run (SPEC §9 component 3).
	 *
	 * @var PauseGuard
	 */
	private PauseGuard $guard;

	/**
	 * Create a recorder.
	 *
	 * @param RunLog          $log    Where rows are written.
	 * @param OwnerResolver   $owners Who owns each hook.
	 * @param PauseGuard|null $guard  Pause guard (a new one by default).
	 */
	public function __construct( private RunLog $log, private OwnerResolver $owners, ?PauseGuard $guard = null ) {
		$this->run_id = bin2hex( random_bytes( 8 ) );
		$this->guard  = $guard ?? new PauseGuard();
	}

	/**
	 * Start recording if this is a cron request; otherwise register nothing.
	 */
	public function hook(): void {
		if ( ! wp_doing_cron() ) {
			return;
		}
		$this->record_tick();
		$this->maybe_upgrade_table();
		// wp-cron.php runs the due events after wp-load.php has finished, so wp_loaded is early enough.
		add_action( 'wp_loaded', array( $this, 'watch_due_hooks' ), PHP_INT_MAX );
		register_shutdown_function( array( $this, 'flush' ) );
	}

	/**
	 * Store the time of this tick (autoloaded: F8 reads it on admin loads without a query).
	 */
	public function record_tick(): void {
		update_option( self::LAST_TICK_OPTION, time(), true );
	}

	/**
	 * Create the table if it is missing or older than this version (P7). One option read per cron request.
	 */
	public function maybe_upgrade_table(): void {
		if ( get_option( 'perfcron_db_version' ) !== PERFCRON_DB_VERSION ) {
			$this->log->create_table();
		}
	}

	/**
	 * Bookend every hook that is due now.
	 */
	public function watch_due_hooks(): void {
		$hooks = array();
		foreach ( wp_get_ready_cron_jobs() as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				$hooks[ (string) $hook ] = true;
			}
		}
		$this->watch( array_keys( $hooks ) );
	}

	/**
	 * Put a start and an end callback around each hook. The owner is resolved first: the resolver
	 * lists every callback on the hook, and our bookends would otherwise make this plugin its owner.
	 *
	 * @param string[] $hooks Hook names.
	 */
	public function watch( array $hooks ): void {
		foreach ( $hooks as $hook ) {
			$this->owner_of[ $hook ] ??= $this->owners->resolve( $hook );
			// Every argument: the pause key is the hook plus the exact args (CronReader::pause_key()).
			add_action( $hook, array( $this, 'start' ), PHP_INT_MIN, PHP_INT_MAX );
			add_action( $hook, array( $this, 'finish' ), PHP_INT_MAX, 0 );
		}
	}

	/**
	 * First callback on a watched hook. A paused event's callbacks are held back until finish().
	 *
	 * @param mixed ...$args Arguments the hook was fired with.
	 */
	public function start( ...$args ): void {
		$hook = (string) current_filter();
		$this->guard->hold( $hook, $args );
		$this->running[] = array( $hook, microtime( true ) );
	}

	/**
	 * Last callback on a watched hook: the run succeeded, or was skipped because it is paused.
	 */
	public function finish(): void {
		$hook    = (string) current_filter();
		$skipped = $this->guard->release( $hook );
		for ( $i = count( $this->running ) - 1; $i >= 0; $i-- ) {
			if ( $this->running[ $i ][0] === $hook ) {
				$this->add_row( $hook, $this->running[ $i ][1], $skipped ? 'skipped' : 'ok', $skipped ? __( 'Paused: its callbacks did not run.', 'performant-cron-manager' ) : null );
				array_splice( $this->running, $i, 1 );
				return;
			}
		}
	}

	/**
	 * Shutdown handler: log hooks that never finished, write every row, then prune.
	 */
	public function flush(): void {
		$this->write( error_get_last() );
	}

	/**
	 * Write the collected rows. Separate from flush() so the fatal path can be tested.
	 *
	 * @param array{type: int, message: string, file: string, line: int}|null $last_error error_get_last() at shutdown.
	 */
	public function write( ?array $last_error ): void {
		$error = __( 'The request ended before this hook finished (exit, die or a timeout).', 'performant-cron-manager' );
		if ( null !== $last_error && in_array( $last_error['type'], self::FATAL_TYPES, true ) ) {
			$error = sprintf( '%s (%s:%d)', $last_error['message'], basename( $last_error['file'] ), $last_error['line'] );
		}
		// The innermost hook gets the fatal; any outer hook was interrupted by it.
		foreach ( array_reverse( $this->running ) as $frame ) {
			$this->add_row( $frame[0], $frame[1], 'failed', $error );
		}
		$this->running = array();

		if ( ! $this->rows ) {
			return;
		}
		$written = 0;
		foreach ( $this->rows as $row ) {
			$written += $this->log->record( $row ) ? 1 : 0;
		}
		$this->rows = array();
		if ( $written ) {
			$this->log->prune();
		}
	}

	/**
	 * Queue one row, and tell listeners about a failure.
	 *
	 * @param string      $hook    Hook name.
	 * @param float       $started Start time.
	 * @param string      $status  ok, skipped or failed.
	 * @param string|null $error   Error message.
	 */
	private function add_row( string $hook, float $started, string $status, ?string $error ): void {
		$owner = $this->owner_of[ $hook ] ?? $this->owners->resolve( $hook );
		$row   = array(
			'run_id'      => $this->run_id,
			'hook'        => substr( $hook, 0, 191 ),
			'owner'       => substr( '' !== $owner['slug'] ? $owner['slug'] : $owner['type'], 0, 191 ),
			'started_at'  => gmdate( 'Y-m-d H:i:s', (int) $started ),
			'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
			'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
			'status'      => $status,
			'error'       => $error,
			'context'     => 'cron',
		);

		$this->rows[] = $row;
		if ( 'failed' === $status ) {
			/**
			 * Fires when a cron hook fails, for custom alerting (SPEC §9).
			 *
			 * @param array<string, mixed> $row The run log row.
			 */
			do_action( 'perfcron_event_failed', $row );
		}
	}
}
