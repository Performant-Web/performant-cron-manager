<?php
/**
 * The admin screens (SPEC §9 component 12). One Tools submenu; screens are added as their flows ship.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Tools → Cron Manager. Two views, switched by `?view=` (tabs, no JavaScript needed): the Events
 * list (F2, the default) and the run Log (F6). Each table is filled by its script from the REST
 * route, so it has loading, empty and error states.
 */
final class AdminScreens {

	public const SLUG       = 'performant-cron-manager';
	public const SCRIPT     = 'perfcron-events';
	public const LOG_SCRIPT = 'perfcron-log';

	/**
	 * The Log view.
	 *
	 * @var LogScreen
	 */
	private LogScreen $log;

	/**
	 * The screen's hook suffix, set when the menu is added.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Create the screens.
	 */
	public function __construct() {
		$this->log = new LogScreen();
	}

	/**
	 * Register the WordPress hooks. Nothing else runs on other admin pages (SPEC §6.4).
	 */
	public function hook(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Add the Tools submenu for users who can manage options.
	 */
	public function add_menu(): void {
		$suffix            = add_management_page(
			__( 'Cron Manager', 'performant-cron-manager' ),
			__( 'Cron Manager', 'performant-cron-manager' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
		$this->hook_suffix = is_string( $suffix ) ? $suffix : '';
	}

	/**
	 * Load the screen's script and style on our screen only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}
		$base = plugins_url( 'assets/', PERFCRON_FILE );
		// One stylesheet for both views: the table, filter and pager rules are the same.
		wp_enqueue_style( self::SCRIPT, $base . 'events.css', array(), PERFCRON_VERSION );
		if ( 'log' === $this->view() ) {
			wp_enqueue_script( self::LOG_SCRIPT, $base . 'log.js', array( 'wp-api-fetch' ), PERFCRON_VERSION, true );
			wp_add_inline_script( self::LOG_SCRIPT, 'window.perfcronLog = ' . wp_json_encode( $this->log_data() ) . ';', 'before' );
			return;
		}
		wp_enqueue_script( self::SCRIPT, $base . 'events.js', array( 'wp-api-fetch' ), PERFCRON_VERSION, true );
		wp_add_inline_script( self::SCRIPT, 'window.perfcronEvents = ' . wp_json_encode( $this->screen_data() ) . ';', 'before' );
	}

	/**
	 * What the script needs: the route, translated labels and schedule names.
	 *
	 * @return array<string, mixed>
	 */
	public function screen_data(): array {
		$schedules = array();
		foreach ( wp_get_schedules() as $name => $schedule ) {
			$schedules[ $name ] = (string) $schedule['display'];
		}
		return array(
			'path'      => '/performant-cron/v1/events',
			'perPage'   => 50,
			'schedules' => $schedules,
			'statuses'  => $this->statuses(),
			'text'      => $this->text(),
		);
	}

	/**
	 * What the Log script needs (see LogScreen).
	 *
	 * @return array<string, mixed>
	 */
	public function log_data(): array {
		return $this->log->data();
	}

	/**
	 * The current view: "events" unless ?view=log. Reading it needs no nonce: it only picks what to show.
	 */
	private function view(): string {
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		return 'log' === $view ? 'log' : 'events';
	}

	/**
	 * Print the screen: the heading, the view tabs, then the current view.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$view = $this->view();
		?>
		<div class="wrap perfcron">
			<h1><?php esc_html_e( 'Cron Manager', 'performant-cron-manager' ); ?></h1>
			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Cron Manager sections', 'performant-cron-manager' ); ?>">
				<?php
				$this->tab( 'events', __( 'Events', 'performant-cron-manager' ), $view );
				$this->tab( 'log', __( 'Log', 'performant-cron-manager' ), $view );
				?>
			</nav>
			<?php 'log' === $view ? $this->log->render( $this ) : $this->render_events(); ?>
		</div>
		<?php
	}

	/**
	 * Print one tab link; the current one is marked for assistive technology as well as by colour.
	 *
	 * @param string $name    View name.
	 * @param string $label   Visible label.
	 * @param string $current Current view.
	 */
	private function tab( string $name, string $label, string $current ): void {
		$url = admin_url( 'tools.php?page=' . self::SLUG . ( 'events' === $name ? '' : '&view=' . $name ) );
		printf(
			'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
			esc_url( $url ),
			$name === $current ? ' nav-tab-active' : '',
			$name === $current ? ' aria-current="page"' : '',
			esc_html( $label )
		);
	}

	/**
	 * Print the Events view: filters, the table shell and a live region for its states.
	 */
	private function render_events(): void {
		$columns = array(
			__( 'Hook', 'performant-cron-manager' ),
			__( 'Owner', 'performant-cron-manager' ),
			__( 'Recurrence', 'performant-cron-manager' ),
			__( 'Next run', 'performant-cron-manager' ),
			__( 'Arguments', 'performant-cron-manager' ),
			__( 'Status', 'performant-cron-manager' ),
		);
		?>
			<h2><?php esc_html_e( 'Events', 'performant-cron-manager' ); ?></h2>
			<form id="perfcron-filters" class="perfcron-filters" role="search">
				<?php $this->select( 'perfcron-owner', 'owner', __( 'Owner', 'performant-cron-manager' ), $this->owners() ); ?>
				<?php $this->select( 'perfcron-status', 'status', __( 'Status', 'performant-cron-manager' ), $this->statuses() ); ?>
				<label for="perfcron-search"><?php esc_html_e( 'Search hooks', 'performant-cron-manager' ); ?></label>
				<input type="search" id="perfcron-search" name="search" />
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'performant-cron-manager' ); ?></button>
			</form>
			<p id="perfcron-events-state" class="perfcron-state" role="status" aria-live="polite"></p>
			<?php $this->table( 'perfcron-events', $columns ); ?>
			<nav id="perfcron-pager" class="perfcron-pager" aria-label="<?php esc_attr_e( 'Events pages', 'performant-cron-manager' ); ?>" hidden></nav>
			<noscript><p><?php esc_html_e( 'This screen needs JavaScript to list events.', 'performant-cron-manager' ); ?></p></noscript>
		<?php
	}

	/**
	 * Print an empty table with column headers; the script fills the body.
	 *
	 * @param string   $id      Table id.
	 * @param string[] $columns Column headers.
	 */
	public function table( string $id, array $columns ): void {
		printf( '<table id="%1$s" class="widefat striped %1$s"><thead><tr>', esc_attr( $id ) );
		foreach ( $columns as $column ) {
			printf( '<th scope="col">%s</th>', esc_html( $column ) );
		}
		echo '</tr></thead><tbody></tbody></table>';
	}

	/**
	 * Status labels, keyed as GET /events returns them.
	 *
	 * @return array<string, string>
	 */
	private function statuses(): array {
		return array(
			'scheduled' => __( 'Scheduled', 'performant-cron-manager' ),
			'overdue'   => __( 'Overdue', 'performant-cron-manager' ),
			'paused'    => __( 'Paused', 'performant-cron-manager' ),
			'orphaned'  => __( 'Orphaned', 'performant-cron-manager' ),
		);
	}

	/**
	 * Owner filter labels, keyed by the owner types GET /events accepts.
	 *
	 * @return array<string, string>
	 */
	private function owners(): array {
		return array(
			'plugin'    => __( 'Plugins', 'performant-cron-manager' ),
			'theme'     => __( 'Theme', 'performant-cron-manager' ),
			'mu-plugin' => __( 'Must-use plugins', 'performant-cron-manager' ),
			'core'      => __( 'WordPress core', 'performant-cron-manager' ),
			'unknown'   => __( 'Unknown', 'performant-cron-manager' ),
			'orphaned'  => __( 'Orphaned', 'performant-cron-manager' ),
		);
	}

	/**
	 * Sentences the script shows. %d and %s are filled in by the script.
	 *
	 * @return array<string, string>
	 */
	private function text(): array {
		return array(
			'loading'  => __( 'Loading events…', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'error'    => __( 'Could not load events: %s', 'performant-cron-manager' ),
			'retry'    => __( 'Try again', 'performant-cron-manager' ),
			'empty'    => __( 'No events are scheduled.', 'performant-cron-manager' ),
			'noMatch'  => __( 'No events match these filters.', 'performant-cron-manager' ),
			'oneEvent' => __( '1 event', 'performant-cron-manager' ),
			/* translators: %d: number of events, 2 or more. */
			'count'    => __( '%d events', 'performant-cron-manager' ),
			'once'     => __( 'Once', 'performant-cron-manager' ),
			/* translators: %d: number of seconds. */
			'every'    => __( 'Every %d seconds', 'performant-cron-manager' ),
			'noArgs'   => __( 'None', 'performant-cron-manager' ),
			'oneArg'   => __( '1 argument', 'performant-cron-manager' ),
			/* translators: %d: number of arguments, 2 or more. */
			'args'     => __( '%d arguments', 'performant-cron-manager' ),
			'previous' => __( 'Previous page', 'performant-cron-manager' ),
			'next'     => __( 'Next page', 'performant-cron-manager' ),
			/* translators: 1: current page, 2: number of pages. */
			'pageOf'   => __( 'Page %1$d of %2$d', 'performant-cron-manager' ),
		);
	}

	/**
	 * Print a labelled filter select with an "All" option.
	 *
	 * @param string                $id      Element id.
	 * @param string                $name    Query parameter.
	 * @param string                $label   Visible label.
	 * @param array<string, string> $options Value => label.
	 */
	public function select( string $id, string $name, string $label, array $options ): void {
		printf( '<label for="%1$s">%2$s</label><select id="%1$s" name="%3$s">', esc_attr( $id ), esc_html( $label ), esc_attr( $name ) );
		printf( '<option value="">%s</option>', esc_html__( 'All', 'performant-cron-manager' ) );
		foreach ( $options as $value => $text ) {
			printf( '<option value="%s">%s</option>', esc_attr( $value ), esc_html( $text ) );
		}
		echo '</select>';
	}
}
