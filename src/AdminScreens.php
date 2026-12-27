<?php
/**
 * The admin screens (SPEC §9 component 12). One Tools submenu; screens are added as their flows ship.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Tools → Cron Manager, one tab per screen (plain links, `&tab=`): Overview (F1, OverviewScreen,
 * server-rendered, the default, with the missed-posts block, F7, MissedScreen), Events (F2), filled
 * by assets/events.js from GET /events, Week (F13, WeekScreen, assets/week.js from GET /week), Log (F6, LogScreen), only when Action Scheduler is
 * loaded, Action Scheduler (F5, ActionSchedulerScreen), Diagnosis (F4, DiagnosisScreen) and
 * Settings (F8, SettingsScreen, then the Schedules section, F10, SchedulesScreen). Only the open tab's scripts load; the list tabs load them on top
 * of assets/table.js, the helpers they share.
 */
final class AdminScreens {

	public const SLUG         = 'performant-cron-manager';
	public const SCRIPT       = 'perfcron-events';
	public const TABLE_SCRIPT = 'perfcron-table';

	/**
	 * The screen's hook suffix, set when the menu is added.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Create the screens.
	 *
	 * @param LogScreen             $log_screen      The Log tab.
	 * @param ActionSchedulerScreen $as_screen       The Action Scheduler tab.
	 * @param OverviewScreen        $overview        The Overview tab.
	 * @param SettingsScreen        $settings_screen The Settings tab.
	 * @param DiagnosisScreen       $diagnosis       The Diagnosis tab.
	 * @param MissedScreen          $missed_screen   The missed-posts block on the Overview tab.
	 * @param SchedulesScreen       $schedules       The Schedules section on the Settings tab.
	 */
	public function __construct( private LogScreen $log_screen, private ActionSchedulerScreen $as_screen, private OverviewScreen $overview, private SettingsScreen $settings_screen, private DiagnosisScreen $diagnosis, private MissedScreen $missed_screen, private SchedulesScreen $schedules ) {}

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
		wp_enqueue_style( self::SCRIPT, $base . 'events.css', array(), PERFCRON_VERSION );
		wp_register_script( self::TABLE_SCRIPT, $base . 'table.js', array( 'wp-api-fetch' ), PERFCRON_VERSION, true );
		if ( 'overview' === $this->current_tab() ) {
			// Server-rendered, apart from the missed-posts block (F7) and Repair's while the run log table is missing (OverviewScreen).
			wp_enqueue_script( MissedScreen::SCRIPT, $base . 'missed.js', array( self::TABLE_SCRIPT ), PERFCRON_VERSION, true );
			wp_add_inline_script( MissedScreen::SCRIPT, 'window.perfcronMissed = ' . wp_json_encode( $this->missed_screen->screen_data() ) . ';', 'before' );
			return;
		}
		$scripts = array(
			'events'    => array( self::SCRIPT, 'events.js', 'perfcronEvents', $this ),
			'week'      => array( WeekScreen::SCRIPT, 'week.js', 'perfcronWeek', new WeekScreen() ),
			'log'       => array( LogScreen::SCRIPT, 'log.js', 'perfcronLog', $this->log_screen ),
			'as'        => array( ActionSchedulerScreen::SCRIPT, 'as.js', 'perfcronAs', $this->as_screen ),
			'diagnosis' => array( DiagnosisScreen::SCRIPT, 'diagnosis.js', 'perfcronDiagnosis', $this->diagnosis ),
			'settings'  => array( SettingsScreen::SCRIPT, 'settings.js', 'perfcronSettings', $this->settings_screen ),
		);

		list( $handle, $file, $global, $screen ) = $scripts[ $this->current_tab() ];
		// Events and Diagnosis announce results through wp.a11y.speak(); Settings is a form, not a list,
		// and prints "Last test email" in site time through wp.date.
		$deps = array(
			self::SCRIPT            => array( self::TABLE_SCRIPT, 'wp-a11y' ),
			DiagnosisScreen::SCRIPT => array( self::TABLE_SCRIPT, 'wp-a11y' ),
			SettingsScreen::SCRIPT  => array( 'wp-api-fetch', 'wp-date' ),
			WeekScreen::SCRIPT      => array( self::TABLE_SCRIPT, 'wp-date' ),
		)[ $handle ] ?? array( self::TABLE_SCRIPT );
		wp_enqueue_script( $handle, $base . $file, $deps, PERFCRON_VERSION, true );
		wp_add_inline_script( $handle, 'window.' . $global . ' = ' . wp_json_encode( $screen->screen_data() ) . ';', 'before' );
		if ( self::SCRIPT === $handle ) {
			// The Add event form (F10, #339): its own script, so events.js doesn't grow.
			$add_event = new AddEventForm();
			wp_enqueue_script( AddEventForm::SCRIPT, $base . 'add-event.js', array( 'wp-api-fetch', 'wp-a11y' ), PERFCRON_VERSION, true );
			wp_add_inline_script( AddEventForm::SCRIPT, 'window.perfcronAddEvent = ' . wp_json_encode( $add_event->screen_data() ) . ';', 'before' );
		}
		if ( DiagnosisScreen::SCRIPT === $handle ) {
			// Copy diagnostics (#156): its messages are in the button's data-* attributes.
			wp_enqueue_script( CopyDiagnosticsSection::SCRIPT, $base . 'copy-diagnostics.js', array( 'wp-a11y' ), PERFCRON_VERSION, true );
		}
		if ( SettingsScreen::SCRIPT === $handle ) {
			// The Schedules section (F10): wp.i18n words a new row's interval with the language's plurals.
			wp_enqueue_script( SchedulesScreen::SCRIPT, $base . 'schedules.js', array( self::TABLE_SCRIPT, 'wp-a11y', 'wp-i18n' ), PERFCRON_VERSION, true );
			wp_set_script_translations( SchedulesScreen::SCRIPT, 'performant-cron-manager' );
			wp_add_inline_script( SchedulesScreen::SCRIPT, 'window.perfcronSchedules = ' . wp_json_encode( $this->schedules->screen_data() ) . ';', 'before' );
		}
	}

	/**
	 * The open tab: `overview` unless `&tab=` names another one.
	 */
	public function current_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which tab to show.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		return array_key_exists( $tab, $this->tabs() ) ? $tab : 'overview';
	}

	/**
	 * Tab key => label, in menu order.
	 *
	 * @return array<string, string>
	 */
	private function tabs(): array {
		$tabs = array(
			'overview' => __( 'Overview', 'performant-cron-manager' ),
			'events'   => __( 'Events', 'performant-cron-manager' ),
			'week'     => __( 'Week', 'performant-cron-manager' ),
			'log'      => __( 'Log', 'performant-cron-manager' ),
		);
		// Only when a plugin has loaded Action Scheduler (SPEC F5); a class check, no query.
		if ( $this->as_screen->is_available() ) {
			$tabs['as'] = __( 'Action Scheduler', 'performant-cron-manager' );
		}
		$tabs['diagnosis'] = __( 'Diagnosis', 'performant-cron-manager' );
		$tabs['settings']  = __( 'Settings', 'performant-cron-manager' );
		return $tabs;
	}

	/**
	 * The Copy diagnostics section on the Diagnosis tab (#156), which every error our screens show
	 * links to (#201): support context comes from the user, since nothing leaves the site.
	 */
	public static function diagnostics_url(): string {
		return admin_url( 'tools.php?page=' . self::SLUG . '&tab=diagnosis#perfcron-diagnostics' );
	}

	/**
	 * The "Copy diagnostics" link text, shared by the screens that link to the section.
	 */
	public static function diagnostics_text(): string {
		return __( 'Copy diagnostics', 'performant-cron-manager' );
	}

	/**
	 * A tab's URL; Overview is the screen without `&tab=`.
	 *
	 * @param string $tab Tab key.
	 */
	private function tab_url( string $tab ): string {
		$url = add_query_arg( 'page', self::SLUG, admin_url( 'tools.php' ) );
		return 'overview' === $tab ? $url : add_query_arg( 'tab', $tab, $url );
	}

	/**
	 * Print the tab links; the open one is marked for screen readers too.
	 */
	private function render_tabs(): void {
		$current = $this->current_tab();
		printf( '<nav class="nav-tab-wrapper" aria-label="%s">', esc_attr__( 'Cron Manager screens', 'performant-cron-manager' ) );
		foreach ( $this->tabs() as $tab => $label ) {
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( $this->tab_url( $tab ) ),
				$tab === $current ? ' nav-tab-active' : '',
				$tab === $current ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * What the script needs: the routes, translated labels and schedule names. `diagnosisUrl` is
	 * the Diagnosis tab, which Run now's fallback message links to; `diagnosticsUrl` is the Copy
	 * diagnostics section, which the list's error state links to.
	 *
	 * @return array<string, mixed>
	 */
	public function screen_data(): array {
		$schedules = array();
		foreach ( wp_get_schedules() as $name => $schedule ) {
			$schedules[ $name ] = (string) $schedule['display'];
		}
		return array(
			'path'           => '/performant-cron/v1/events',
			'runPath'        => '/performant-cron/v1/events/run',
			'deletePath'     => '/performant-cron/v1/events/delete',
			'deleteManyPath' => '/performant-cron/v1/events/delete-many',
			'pausePath'      => '/performant-cron/v1/events/pause',
			'editPath'       => '/performant-cron/v1/events/edit',
			// Edit's "Next run" is site time (F2, #170): a zone name or a manual ±HH:MM offset.
			'timezone'       => wp_timezone_string(),
			'overdueGrace'   => CronReader::overdue_grace(),
			'diagnosisUrl'   => $this->tab_url( 'diagnosis' ),
			'diagnosticsUrl' => self::diagnostics_url(),
			'perPage'        => 50,
			'schedules'      => $schedules,
			'statuses'       => $this->statuses(),
			'text'           => array_merge( $this->text(), $this->run_text(), $this->remove_text(), $this->delete_text(), $this->pause_text(), $this->edit_text() ),
		);
	}

	/**
	 * Print the screen: the heading, the tabs, then the open tab.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap perfcron">';
		printf( '<h1>%s</h1>', esc_html__( 'Cron Manager', 'performant-cron-manager' ) );
		$this->render_tabs();
		$tab = $this->current_tab();
		if ( 'overview' === $tab ) {
			$this->overview->render( $this->missed_screen );
		} elseif ( 'week' === $tab ) {
			( new WeekScreen() )->render();
		} elseif ( 'log' === $tab ) {
			$this->log_screen->render();
		} elseif ( 'as' === $tab ) {
			$this->as_screen->render();
		} elseif ( 'diagnosis' === $tab ) {
			$this->diagnosis->render();
		} elseif ( 'settings' === $tab ) {
			$this->settings_screen->render();
			$this->schedules->render();
		} else {
			$this->render_events();
		}
		echo '</div>';
	}

	/**
	 * Print the Events tab: the Add event button and form (F10), filters, the table shell and a
	 * live region for its states.
	 */
	private function render_events(): void {
		$columns = array(
			__( 'Hook', 'performant-cron-manager' ),
			__( 'Owner', 'performant-cron-manager' ),
			__( 'Recurrence', 'performant-cron-manager' ),
			__( 'Next run', 'performant-cron-manager' ),
			__( 'Arguments', 'performant-cron-manager' ),
			__( 'Status', 'performant-cron-manager' ),
			__( 'Last run', 'performant-cron-manager' ),
			__( 'Actions', 'performant-cron-manager' ),
		);

		$add_event = new AddEventForm();
		?>
			<h2 class="wp-heading-inline"><?php esc_html_e( 'Events', 'performant-cron-manager' ); ?></h2>
			<?php $add_event->render_button(); ?>
			<?php $add_event->render_form(); ?>
			<form id="perfcron-filters" class="perfcron-filters" role="search">
				<?php self::select( 'perfcron-owner', 'owner', __( 'Owner', 'performant-cron-manager' ), $this->owners() ); ?>
				<?php self::select( 'perfcron-status', 'status', __( 'Status', 'performant-cron-manager' ), $this->statuses() ); ?>
				<label for="perfcron-search"><?php esc_html_e( 'Search hooks', 'performant-cron-manager' ); ?></label>
				<input type="search" id="perfcron-search" name="search" />
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'performant-cron-manager' ); ?></button>
				<a id="perfcron-events-export" class="button" href="<?php echo esc_url( CsvExport::events_url() ); ?>"><?php esc_html_e( 'Export CSV', 'performant-cron-manager' ); ?></a>
			</form>
			<p id="perfcron-events-state" class="perfcron-state" role="status" aria-live="polite"></p>
			<?php $this->render_bulk_actions(); ?>
			<table id="perfcron-events" class="widefat striped perfcron-table perfcron-events">
				<?php // Focus lands here when Delete empties the page (#176). ?>
				<caption class="screen-reader-text" tabindex="-1"><?php esc_html_e( 'Scheduled events', 'performant-cron-manager' ); ?></caption>
				<thead><tr>
					<td class="check-column"><input type="checkbox" id="perfcron-select-all" aria-label="<?php esc_attr_e( 'Select all on this page', 'performant-cron-manager' ); ?>" /></td>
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
	 * The bulk action select and Apply above the table, as WordPress's list tables have them (F10, #340).
	 */
	private function render_bulk_actions(): void {
		?>
			<div class="tablenav top perfcron-bulk">
				<label for="perfcron-bulk-action" class="screen-reader-text"><?php esc_html_e( 'Select bulk action', 'performant-cron-manager' ); ?></label>
				<select id="perfcron-bulk-action">
					<option value=""><?php esc_html_e( 'Bulk actions', 'performant-cron-manager' ); ?></option>
					<option value="delete"><?php esc_html_e( 'Delete', 'performant-cron-manager' ); ?></option>
				</select>
				<button type="button" id="perfcron-bulk-apply" class="button action"><?php esc_html_e( 'Apply', 'performant-cron-manager' ); ?></button>
				<?php // Announced with wp.a11y.speak(): a second role="status" here would compete with the list's state. ?>
				<span id="perfcron-bulk-message"></span>
			</div>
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
			'orphaned'  => __( 'Handler not seen', 'performant-cron-manager' ),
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
			'orphaned'  => __( 'Handler not seen', 'performant-cron-manager' ),
		);
	}

	/**
	 * Sentences the script shows. %d and %s are filled in by the script.
	 *
	 * @return array<string, string>
	 */
	private function text(): array {
		return array(
			'loading'         => __( 'Loading events…', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'error'           => __( 'Could not load events: %s', 'performant-cron-manager' ),
			'retry'           => __( 'Try again', 'performant-cron-manager' ),
			'copyDiagnostics' => self::diagnostics_text(),
			'empty'           => __( 'No events are scheduled.', 'performant-cron-manager' ),
			'noMatch'         => __( 'No events match these filters.', 'performant-cron-manager' ),
			'one'             => __( '1 event', 'performant-cron-manager' ),
			/* translators: %s: number of events, 2 or more, already formatted. */
			'count'           => __( '%s events', 'performant-cron-manager' ),
			'once'            => __( 'Once', 'performant-cron-manager' ),
			/* translators: %d: number of seconds. */
			'every'           => __( 'Every %d seconds', 'performant-cron-manager' ),
			'noArgs'          => __( 'None', 'performant-cron-manager' ),
			/* translators: %s: other owners of the hook, such as "Plugin: WooCommerce". */
			'also'            => __( 'Also: %s', 'performant-cron-manager' ),
			'oneArg'          => __( '1 argument', 'performant-cron-manager' ),
			/* translators: %d: number of arguments, 2 or more. */
			'args'            => __( '%d arguments', 'performant-cron-manager' ),
			'previous'        => __( 'Previous page', 'performant-cron-manager' ),
			'next'            => __( 'Next page', 'performant-cron-manager' ),
			/* translators: 1: current page, 2: number of pages. */
			'pageOf'          => __( 'Page %1$d of %2$d', 'performant-cron-manager' ),
			// The Last run column (#234), as on the Log tab.
			'lastRunFailed'   => __( 'Failed', 'performant-cron-manager' ),
			'lastRunOk'       => __( 'Succeeded', 'performant-cron-manager' ),
			'lastRunSkipped'  => __( 'Skipped (paused)', 'performant-cron-manager' ),
			'lastNoHandler'   => __( 'No handler', 'performant-cron-manager' ),
			'lastRunNone'     => __( 'No run logged', 'performant-cron-manager' ),
		);
	}

	/**
	 * Run now's sentences (F3). Status messages from the route come translated already.
	 *
	 * @return array<string, string>
	 */
	private function run_text(): array {
		return array(
			'runNow'    => __( 'Run now', 'performant-cron-manager' ),
			'running'   => __( 'Running…', 'performant-cron-manager' ),
			/* translators: %s: seconds the run took, already formatted, such as 0.25. */
			'ranIn'     => __( 'Ran in %s s.', 'performant-cron-manager' ),
			/* translators: 1: hook name, 2: "Ran in 0.2 s." */
			'ranGone'   => __( '%1$s: %2$s It ran once and is no longer scheduled.', 'performant-cron-manager' ),
			/* translators: %s: the error, with file:line. */
			'failed'    => __( 'Failed: %s', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'runError'  => __( "Couldn't run the event: %s.", 'performant-cron-manager' ),
			'confirm'   => __( 'This event belongs to WordPress core. Run it now anyway?', 'performant-cron-manager' ),
			'cancel'    => __( 'Cancel', 'performant-cron-manager' ),
			// The word in the route's fallback message that links to the Diagnosis tab.
			'diagnosis' => __( 'Diagnosis', 'performant-cron-manager' ),
		);
	}

	/**
	 * The orphaned event's Remove confirmation (F2). "Orphaned" only means no callback was added
	 * in this request, so the text says so: a cron-only handler looks the same (#37).
	 *
	 * @return array<string, string>
	 */
	private function remove_text(): array {
		return array(
			'remove'        => __( 'Remove', 'performant-cron-manager' ),
			'removeTitle'   => __( 'Remove this event?', 'performant-cron-manager' ),
			'removeWhy'     => __( "It shows as orphaned because no callback is registered for this hook on this screen's request. A plugin that adds its callback only while cron runs looks the same here, so remove the event only if you know what scheduled it is gone.", 'performant-cron-manager' ),
			'removeLists'   => __( 'This removes exactly this event:', 'performant-cron-manager' ),
			'everyRun'      => __( 'It repeats, so all its future runs are removed too.', 'performant-cron-manager' ),
			'removeConfirm' => __( 'Remove event', 'performant-cron-manager' ),
			'removing'      => __( 'Removing…', 'performant-cron-manager' ),
			/* translators: %s: the event's hook name. */
			'removed'       => _x( 'Removed %s.', 'event hook', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'removeError'   => __( "Couldn't remove the event: %s", 'performant-cron-manager' ),
			'hook'          => __( 'Hook', 'performant-cron-manager' ),
			'arguments'     => __( 'Arguments', 'performant-cron-manager' ),
			'nextRun'       => __( 'Next run', 'performant-cron-manager' ),
			'recurrence'    => __( 'Recurrence', 'performant-cron-manager' ),
		);
	}

	/**
	 * Delete's confirmation (#176), for events that still have a handler. Shares Remove's list.
	 *
	 * @return array<string, string>
	 */
	private function delete_text(): array {
		return array(
			'delete'         => __( 'Delete', 'performant-cron-manager' ),
			'deleteTitle'    => __( 'Delete this event?', 'performant-cron-manager' ),
			'deleteLists'    => __( 'This deletes exactly this event:', 'performant-cron-manager' ),
			/* translators: %s: who scheduled the event, such as "Plugin: WooCommerce". */
			'mayReschedule'  => __( '%s may schedule this event again the next time it loads.', 'performant-cron-manager' ),
			'coreOwned'      => __( 'This event belongs to WordPress core.', 'performant-cron-manager' ),
			'deleteConfirm'  => __( 'Delete event', 'performant-cron-manager' ),
			/* translators: %s: the event's hook name. */
			'deleted'        => __( 'Deleted %s.', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'deleteError'    => __( "Couldn't delete the event: %s.", 'performant-cron-manager' ),
			// Bulk delete (F10, #340).
			/* translators: %s: the event's hook name. */
			'selectRow'      => __( 'Select %s', 'performant-cron-manager' ),
			'selectSome'     => __( 'Select one or more events.', 'performant-cron-manager' ),
			'selectAction'   => __( 'Choose a bulk action.', 'performant-cron-manager' ),
			/* translators: %d: number of events. */
			'bulkTitle'      => __( 'Delete %d events?', 'performant-cron-manager' ),
			'bulkLists'      => __( 'This deletes exactly these events:', 'performant-cron-manager' ),
			/* translators: %d: number of events. */
			'bulkCore'       => __( '%d of these events belong to WordPress core.', 'performant-cron-manager' ),
			'bulkConfirm'    => __( 'Delete events', 'performant-cron-manager' ),
			'bulkDeletedOne' => __( 'Deleted 1 event.', 'performant-cron-manager' ),
			/* translators: %d: number of events. */
			'bulkDeleted'    => __( 'Deleted %d events.', 'performant-cron-manager' ),
		);
	}

	/**
	 * Pause / Resume's sentences (#169).
	 *
	 * @return array<string, string>
	 */
	private function pause_text(): array {
		return array(
			'pause'       => __( 'Pause', 'performant-cron-manager' ),
			'resume'      => __( 'Resume', 'performant-cron-manager' ),
			/* translators: %s: the event's hook name. */
			'paused'      => __( 'Paused %s.', 'performant-cron-manager' ),
			/* translators: %s: the event's hook name. */
			'resumed'     => __( 'Resumed %s.', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'pauseError'  => __( "Couldn't pause the event: %s", 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'resumeError' => __( "Couldn't resume the event: %s", 'performant-cron-manager' ),
		);
	}

	/**
	 * Edit's dialog (#170): the next run and the recurrence only, never the hook or args.
	 *
	 * @return array<string, string>
	 */
	private function edit_text(): array {
		return array(
			'edit'         => __( 'Edit', 'performant-cron-manager' ),
			/* translators: %s: the event's hook name. */
			'editTitle'    => __( 'Edit the schedule of %s', 'performant-cron-manager' ),
			/* translators: %s: the site's timezone, such as Europe/Berlin or +02:00. */
			'siteTime'     => __( 'Site time (%s).', 'performant-cron-manager' ),
			'nonRepeating' => __( 'Non-repeating', 'performant-cron-manager' ),
			'save'         => __( 'Save', 'performant-cron-manager' ),
			'saveAnyway'   => __( 'Save anyway', 'performant-cron-manager' ),
			'noTime'       => __( 'Enter the date and time of the next run.', 'performant-cron-manager' ),
			/* translators: %s: the event's hook name. */
			'saved'        => __( 'Saved %s.', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'editError'    => __( "Couldn't save the event: %s.", 'performant-cron-manager' ),
		);
	}

	/**
	 * Print a labelled filter select with an "All" option. Shared with LogScreen.
	 *
	 * @param string                $id      Element id.
	 * @param string                $name    Query parameter.
	 * @param string                $label   Visible label.
	 * @param array<string, string> $options Value => label.
	 */
	public static function select( string $id, string $name, string $label, array $options ): void {
		printf( '<label for="%1$s">%2$s</label><select id="%1$s" name="%3$s">', esc_attr( $id ), esc_html( $label ), esc_attr( $name ) );
		printf( '<option value="">%s</option>', esc_html__( 'All', 'performant-cron-manager' ) );
		foreach ( $options as $value => $text ) {
			printf( '<option value="%s">%s</option>', esc_attr( $value ), esc_html( $text ) );
		}
		echo '</select>';
	}
}
