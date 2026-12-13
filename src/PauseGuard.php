<?php
/**
 * Cron-time half of pause (SPEC §9 component 3): holds a paused event's callbacks back for one run.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Called from TickRecorder's priority bookends, so a paused run is logged once, as "skipped".
 * It never touches the cron array: WordPress reschedules the event as usual, and deactivating
 * the plugin resumes everything because nothing holds the callbacks back any more.
 *
 * Callbacks at PHP_INT_MIN and PHP_INT_MAX stay: those are the bookends themselves, and a
 * callback at the same priority as the running one can't be removed for this run anyway.
 */
final class PauseGuard {

	/**
	 * One frame per bookended run, innermost last: [hook, held callbacks or null when not paused].
	 *
	 * @var array<int, array{0: string, 1: array<int, array{0: int, 1: array<string, mixed>}>|null}>
	 */
	private array $frames = array();

	/**
	 * Start of a run. When this event (hook + args) is paused and this is a cron request, take its
	 * callbacks off the hook until release(). Reads the option each time, so a resume mid-request counts.
	 *
	 * @param string       $hook Hook being fired.
	 * @param array<mixed> $args Arguments it was fired with.
	 * @return bool Whether the run is skipped.
	 */
	public function hold( string $hook, array $args ): bool {
		$paused = wp_doing_cron() && in_array( CronReader::pause_key( $hook, $args ), (array) get_option( EventActions::PAUSED_OPTION, array() ), true );
		$held   = $paused ? $this->take_callbacks( $hook ) : null;

		$this->frames[] = array( $hook, $held );
		return $paused;
	}

	/**
	 * End of a run: put back what hold() took.
	 *
	 * @param string $hook Hook that finished.
	 * @return bool Whether the run was skipped.
	 */
	public function release( string $hook ): bool {
		for ( $i = count( $this->frames ) - 1; $i >= 0; $i-- ) {
			if ( $this->frames[ $i ][0] !== $hook ) {
				continue;
			}
			$held = $this->frames[ $i ][1];
			array_splice( $this->frames, $i, 1 );
			foreach ( $held ?? array() as [ $priority, $callback ] ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Restoring the hook's own callbacks.
				add_action( $hook, $callback['function'], $priority, (int) $callback['accepted_args'] );
			}
			return null !== $held;
		}
		return false;
	}

	/**
	 * Remove every callback between the bookends and return them, in order.
	 *
	 * @param string $hook Hook name.
	 * @return array<int, array{0: int, 1: array<string, mixed>}>
	 */
	private function take_callbacks( string $hook ): array {
		global $wp_filter;
		$held = array();
		if ( ! isset( $wp_filter[ $hook ] ) ) {
			return $held;
		}
		foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
			if ( PHP_INT_MIN === $priority || PHP_INT_MAX === $priority ) {
				continue;
			}
			foreach ( $callbacks as $callback ) {
				$held[] = array( (int) $priority, $callback );
				remove_action( $hook, $callback['function'], $priority );
			}
		}
		return $held;
	}
}
