<?php
/**
 * F6 tick recorder: inside cron requests and `wp cron event run`, record the tick and time every hook it runs (SPEC §8 F6, §9 #5).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Cli\ErrorCapture;
use Performant\CronManager\Core\Lifecycle\SiteSetup;
use Performant\CronManager\Core\RunLog\ErrorFormat;
use Performant\CronManager\Core\RunLog\RunLog;

/**
 * Does nothing outside cron requests and WP-CLI (SPEC §6.4). In a cron request, it stores the tick
 * time, puts a priority bookend around each due hook, and writes the rows in one go at shutdown,
 * then prunes the log. `wp cron event run` is recorded the same way, with context `cli`; only a
 * `--due-now` or `--all` run is a tick. A fatal error in a hook is attributed to the hook that was running.
 */
final class TickRecorder {

	public const LAST_TICK_OPTION = 'perfcron_last_tick';

	/**
	 * Hooks still running, innermost last: each is [hook, start time, RunActivity snapshot at the start].
	 *
	 * @var array<int, array{0: string, 1: float, 2: array<string, int>}>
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
	 * Where the hooks are running: `cron` (wp-cron.php) or `cli` (wp cron event run).
	 *
	 * @var string
	 */
	private string $context = 'cron';

	/**
	 * Whether this request is already being recorded, so a run is never recorded twice.
	 *
	 * @var bool
	 */
	private bool $recording = false;

	/**
	 * Under `wp cron event run`: keeps the error WP-CLI reports for an exception it caught.
	 *
	 * @var ErrorCapture|null
	 */
	private ?ErrorCapture $capture = null;

	/**
	 * Holds paused events' callbacks back during their run (SPEC §9 component 3).
	 *
	 * @var PauseGuard
	 */
	private PauseGuard $guard;

	/**
	 * Counts each run's HTTP requests, emails and queries (SPEC §8 F14).
	 *
	 * @var RunActivity
	 */
	private RunActivity $activity;

	/**
	 * Create a recorder.
	 *
	 * @param RunLog           $log      Where rows are written.
	 * @param OwnerResolver    $owners   Who owns each hook.
	 * @param PauseGuard|null  $guard    Pause guard (a new one by default).
	 * @param SiteSetup|null   $setup    Per-site setup for a site that missed activation (only the table when null).
	 * @param RunActivity|null $activity Activity counters (new ones by default).
	 */
	public function __construct( private RunLog $log, private OwnerResolver $owners, ?PauseGuard $guard = null, private ?SiteSetup $setup = null, ?RunActivity $activity = null ) {
		$this->run_id   = bin2hex( random_bytes( 8 ) );
		$this->guard    = $guard ?? new PauseGuard();
		$this->activity = $activity ?? new RunActivity();
	}

	/**
	 * Start recording if this is a cron request; under WP-CLI, wait for `wp cron event run`; otherwise register nothing.
	 */
	public function hook(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			// WP-CLI 3 defines DOING_CRON before WordPress loads for `cron event run` (older versions only as each
			// event runs), so wp_doing_cron() can't tell a server cron from a hook run by hand: the command's options can.
			\WP_CLI::add_hook( 'before_invoke:cron event run', array( $this, 'record_cli_run' ) );
			return;
		}
		if ( ! wp_doing_cron() ) {
			return;
		}
		$this->start_recording( true );
		// wp-cron.php runs the due events after wp-load.php has finished, so wp_loaded is early enough.
		add_action( 'wp_loaded', array( $this, 'watch_due_hooks' ), PHP_INT_MAX );
	}

	/**
	 * WP-CLI hook before `wp cron event run`: read its hooks and flags (the runner's arguments
	 * start with the command path, `cron event run`).
	 */
	public function record_cli_run(): void {
		$runner = \WP_CLI::get_runner();
		$this->start_cli_run( array_slice( $runner->arguments, 3 ), $runner->assoc_args, new ErrorCapture() );
	}

	/**
	 * Record a `wp cron event run` like a cron request, with context `cli`. A `--due-now` or
	 * `--all` run is the cron system running, so it is a tick; running named hooks by hand is not.
	 * `--network` runs each site in turn and is not recorded.
	 *
	 * @param string[]             $hooks   Hooks named on the command line.
	 * @param array<string, mixed> $flags   The command's options.
	 * @param ErrorCapture|null    $capture Wraps WP-CLI's logger for the run.
	 */
	public function start_cli_run( array $hooks, array $flags, ?ErrorCapture $capture = null ): void {
		if ( $this->recording || ! empty( $flags['network'] ) ) {
			return;
		}
		$due_now       = ! empty( $flags['due-now'] );
		$all           = ! empty( $flags['all'] );
		$this->context = 'cli';
		$this->start_recording( ! $hooks && ( $due_now || $all ) );
		// WP-CLI turns a hook's \Exception into WP_CLI::error() and exits, so error_get_last() is empty at shutdown.
		$this->capture = $capture;
		$this->capture?->install( fn(): bool => array() !== $this->running, fn() => $this->flush() );

		// The hooks it will run: the due ones for --due-now (only those named, if any), all for --all, else the named ones.
		$watch = ( $due_now || $all ) ? $this->scheduled_hooks( $due_now ) : array_map( 'strval', $hooks );
		if ( $due_now && $hooks ) {
			$watch = array_intersect( $watch, $hooks );
		}
		$exclude = explode( ',', (string) ( $flags['exclude'] ?? '' ) );
		$this->watch( array_values( array_diff( $watch, $exclude ) ) );
	}

	/**
	 * Begin recording this request: the tick if it is one, the table check, and the shutdown write.
	 *
	 * @param bool $tick Whether this run is a cron tick.
	 */
	private function start_recording( bool $tick ): void {
		$this->recording = true;
		// Only here, so the HTTP and mail listeners exist on no other load (SPEC §6.4).
		$this->activity->listen();
		if ( $tick ) {
			$this->record_tick();
		}
		$this->maybe_upgrade_table();
		register_shutdown_function( array( $this, 'flush' ) );
	}

	/**
	 * Store the time of this tick (autoloaded: F8 reads it on admin loads without a query).
	 */
	public function record_tick(): void {
		$now = time();
		update_option( self::LAST_TICK_OPTION, $now, true );

		/**
		 * Fires when a cron tick has been recorded (StoppedAlert ends an outage here).
		 *
		 * @param int $now Time of the tick.
		 */
		do_action( 'perfcron_tick_recorded', $now );
	}

	/**
	 * Create the table if it is missing or older than this version (P7), with our events when this site
	 * missed activation (a large network, #173). One option read per cron request.
	 */
	public function maybe_upgrade_table(): void {
		if ( get_option( 'perfcron_db_version' ) === PERFCRON_DB_VERSION ) {
			return;
		}
		if ( $this->setup ) {
			$this->setup->run();
			return;
		}
		$this->log->create_table();
	}

	/**
	 * Bookend every hook that is due now.
	 */
	public function watch_due_hooks(): void {
		$this->watch( $this->scheduled_hooks( true ) );
	}

	/**
	 * Distinct hooks in the cron array.
	 *
	 * @param bool $due_only Only the hooks that are due now.
	 * @return string[]
	 */
	private function scheduled_hooks( bool $due_only ): array {
		$hooks = array();
		foreach ( $due_only ? wp_get_ready_cron_jobs() : (array) _get_cron_array() as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				$hooks[ (string) $hook ] = true;
			}
		}
		return array_keys( $hooks );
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
		$this->close_emptied();
		$hook = (string) current_filter();
		$this->guard->hold( $hook, $args );
		// Last, so the hook's counts leave out the pause check (SPEC §8 F14).
		$this->running[] = array( $hook, microtime( true ), $this->activity->snapshot() );
	}

	/**
	 * Last callback on a watched hook: the run succeeded, was skipped because it is paused, or had no handler.
	 */
	public function finish(): void {
		$hook    = (string) current_filter();
		$skipped = $this->guard->release( $hook );
		for ( $i = count( $this->running ) - 1; $i >= 0; $i-- ) {
			if ( $this->running[ $i ][0] === $hook ) {
				if ( $skipped ) {
					$this->add_row( $this->running[ $i ], 'skipped', __( 'Paused: its callbacks did not run.', 'performant-cron-manager' ) );
				} elseif ( $this->has_no_handler( $hook ) ) {
					$this->add_row( $this->running[ $i ], 'no_handler', self::no_handler_error() );
				} else {
					$this->add_row( $this->running[ $i ], 'ok', null );
				}
				array_splice( $this->running, $i, 1 );
				return;
			}
		}
	}

	/**
	 * Whether nothing but our bookends ran on the hook (SPEC §8 F2, F6). The owner was resolved during
	 * this cron request, so a callback added only in cron counts; one added after watch() counts too.
	 *
	 * @param string $hook Hook that finished.
	 */
	private function has_no_handler( string $hook ): bool {
		if ( 'orphaned' !== ( $this->owner_of[ $hook ]['type'] ?? '' ) ) {
			return false;
		}
		$callbacks = isset( $GLOBALS['wp_filter'][ $hook ] ) ? $GLOBALS['wp_filter'][ $hook ]->callbacks : array();
		// Our start and finish are the only two left when nothing else was added.
		return array_sum( array_map( 'count', $callbacks ) ) <= 2;
	}

	/**
	 * The error stored with a no_handler row; SafeRunner uses it too.
	 */
	public static function no_handler_error(): string {
		return __( 'Nothing handles this event: no plugin or theme added a callback.', 'performant-cron-manager' );
	}

	/**
	 * Log as skipped each running hook whose finish() bookend is gone: something emptied it mid-run, as
	 * WP Crontrol's pause does with remove_all_actions() (#172). Its callbacks didn't run; not a failure.
	 */
	private function close_emptied(): void {
		foreach ( $this->running as $i => $frame ) {
			$hook = $frame[0];
			if ( false === has_action( $hook, array( $this, 'finish' ) ) ) {
				$this->guard->release( $hook );
				$this->add_row( $frame, 'skipped', __( 'Paused by another plugin, such as WP Crontrol: its callbacks were removed before they ran.', 'performant-cron-manager' ) );
				unset( $this->running[ $i ] );
			}
		}
		$this->running = array_values( $this->running );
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
		$error  = __( 'The request ended before this hook finished (exit, die or a timeout).', 'performant-cron-manager' );
		$caught = $this->capture?->restore();
		if ( ErrorFormat::is_fatal( $last_error ) ) {
			$error = ErrorFormat::from_last_error( $last_error );
		} elseif ( null !== $caught ) {
			$error = $caught;
		}
		$this->close_emptied();
		// The innermost hook gets the fatal; any outer hook was interrupted by it.
		foreach ( array_reverse( $this->running ) as $frame ) {
			$this->add_row( $frame, 'failed', $error );
		}
		$this->running = array();

		if ( ! $this->rows ) {
			return;
		}
		$written    = $this->log->record_many( $this->rows );
		$this->rows = array();
		if ( $written ) {
			$this->log->prune();
		}
	}

	/**
	 * Queue one row with the run's activity counts, and tell listeners about a failure.
	 *
	 * @param array{0: string, 1: float, 2: array<string, int>} $frame  The run: hook, start time, activity snapshot.
	 * @param string                                            $status ok, no_handler, skipped or failed.
	 * @param string|null                                       $error  Error message.
	 */
	private function add_row( array $frame, string $status, ?string $error ): void {
		[ $hook, $started, $snapshot ] = $frame;
		// First, before the owner lookup can run a query of ours.
		$activity = $this->activity->since( $snapshot );
		$owner    = $this->owner_of[ $hook ] ?? $this->owners->resolve( $hook );
		$row      = array(
			'run_id'      => $this->run_id,
			'hook'        => substr( $hook, 0, 191 ),
			'owner'       => OwnerResolver::stored( $owner ),
			'started_at'  => gmdate( 'Y-m-d H:i:s', (int) $started ),
			'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
			'peak_mem_kb' => (int) ( memory_get_peak_usage() / 1024 ),
			'status'      => $status,
			'error'       => $error,
			'context'     => $this->context,
		) + $activity;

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
