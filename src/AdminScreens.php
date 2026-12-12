<?php
/**
 * The admin screens (SPEC §9 component 12). One Tools submenu; screens are added as their flows ship.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Tools → Cron Manager: one submenu, two views switched by tabs. Events (F2) is the default; Log (F6)
 * is ?view=log. Each table is filled by its script from its GET route, so it has loading, empty and error states.
 */
final class AdminScreens {

	public const SLUG   = 'performant-cron-manager';
	public const SCRIPT = 'perfcron-events';

	/**
	 * The screen's hook suffix, set when the menu is added.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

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
		// One stylesheet for both views: the tables, filters and pager look the same.
		wp_enqueue_style( self::SCRIPT, $base . 'events.css', array(), PERFCRON_VERSION );
		if ( 'log' === $this->view() ) {
			wp_enqueue_script( LogScreen::SCRIPT, $base . 'log.js', array( 'wp-api-fetch' ), PERFCRON_VERSION, true );
			wp_add_inline_script( LogScreen::SCRIPT, 'window.perfcronLog = ' . wp_json_encode( LogScreen::screen_data() ) . ';', 'before' );
			return;
		}
		wp_enqueue_script( self::SCRIPT, $base . 'events.js', array( 'wp-api-fetch' ), PERFCRON_VERSION, true );
		wp_add_inline_script( self::SCRIPT, 'window.perfcronEvents = ' . wp_json_encode( $this->screen_data() ) . ';', 'before' );
	}

	/**
	 * Which view the request asks for: 'log' or 'events' (the default). Read-only, so no nonce.
	 */
	public function view(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only view switch; checked below.
		$raw = wp_unslash( $_GET['view'] ?? '' );
		return is_string( $raw ) && 'log' === sanitize_key( $raw ) ? 'log' : 'events';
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
	 * Print the Events screen: filters, the table shell and a live region for its states.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$view = $this->view();
		?>
		<div class="wrap perfcron">
			<h1><?php esc_html_e( 'Cron Manager', 'performant-cron-manager' ); ?></h1>
			<?php $this->tabs( $view ); ?>
			<?php
			if ( 'log' === $view ) {
				LogScreen::render();
			} else {
				$this->render_events();
			}
			?>
		</div>
		<?php
	}

	/**
	 * The view tabs. The active one carries aria-current, so the current view is announced.
	 *
	 * @param string $view The view being shown.
	 */
	private function tabs( string $view ): void {
		$tabs = array(
			'events' => __( 'Events', 'performant-cron-manager' ),
			'log'    => __( 'Log', 'performant-cron-manager' ),
		);
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Cron Manager views', 'performant-cron-manager' ) . '">';
		foreach ( $tabs as $name => $label ) {
			$current = $name === $view;
			printf(
				'<a href="%s" class="nav-tab%s"%s>%s</a>',
				esc_url(
					add_query_arg(
						array(
							'page' => self::SLUG,
							'view' => $name,
						),
						admin_url( 'tools.php' )
					)
				),
				$current ? ' nav-tab-active' : '',
				$current ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * The Events view (F2): filters, the table shell and a live region for its states.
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
			<form id="perfcron-filters" class="perfcron-filters" role="search">
				<?php $this->select( 'perfcron-owner', 'owner', __( 'Owner', 'performant-cron-manager' ), $this->owners() ); ?>
				<?php $this->select( 'perfcron-status', 'status', __( 'Status', 'performant-cron-manager' ), $this->statuses() ); ?>
				<label for="perfcron-search"><?php esc_html_e( 'Search hooks', 'performant-cron-manager' ); ?></label>
				<input type="search" id="perfcron-search" name="search" />
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'performant-cron-manager' ); ?></button>
			</form>
			<p id="perfcron-events-state" class="perfcron-state" role="status" aria-live="polite"></p>
			<table id="perfcron-events" class="widefat striped perfcron-events">
				<thead><tr>
				<?php foreach ( $columns as $column ) : ?>
					<th scope="col"><?php echo esc_html( $column ); ?></th>
				<?php endforeach; ?>
				</tr></thead>
				<tbody></tbody>
			</table>
			<nav id="perfcron-pager" class="perfcron-pager" aria-label="<?php esc_attr_e( 'Events pages', 'performant-cron-manager' ); ?>" hidden></nav>
			<noscript><p><?php esc_html_e( 'This screen needs JavaScript to list events.', 'performant-cron-manager' ); ?></p></noscript>
		<?php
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
	private function select( string $id, string $name, string $label, array $options ): void {
		printf( '<label for="%1$s">%2$s</label><select id="%1$s" name="%3$s">', esc_attr( $id ), esc_html( $label ), esc_attr( $name ) );
		printf( '<option value="">%s</option>', esc_html__( 'All', 'performant-cron-manager' ) );
		foreach ( $options as $value => $text ) {
			printf( '<option value="%s">%s</option>', esc_attr( $value ), esc_html( $text ) );
		}
		echo '</select>';
	}
}
