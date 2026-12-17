<?php
/**
 * The Add event form on the Events tab (SPEC §8 F10, §9 component 12, a part of `AdminScreens`).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * An "Add event" button beside the Events heading opens the form above the table, closed by
 * default so the list stays the screen's main answer. assets/add-event.js shows the button, sends
 * POST /events/add and fills the Recurrence select from screen_data(). Without JavaScript the
 * button and form stay hidden: the list needs JavaScript too.
 */
final class AddEventForm {

	public const SCRIPT = 'perfcron-add-event';

	/**
	 * What the script needs: the route, the schedules in order, the site timezone and the text.
	 *
	 * @return array<string, mixed>
	 */
	public function screen_data(): array {
		return array(
			'path'           => '/performant-cron/v1/events/add',
			'timezone'       => wp_timezone_string(),
			'schedules'      => $this->schedules(),
			'diagnosticsUrl' => AdminScreens::diagnostics_url(),
			'text'           => array(
				'firstRunHelp'    => $this->first_run_help(),
				'adding'          => __( 'Adding…', 'performant-cron-manager' ),
				/* translators: %s: the event's hook name. */
				'added'           => _x( 'Added %s.', 'event hook', 'performant-cron-manager' ),
				'addAnyway'       => __( 'Add anyway', 'performant-cron-manager' ),
				/* translators: %s: error message from the server. */
				'error'           => __( "Couldn't add the event: %s", 'performant-cron-manager' ),
				'retry'           => __( 'Try again', 'performant-cron-manager' ),
				'copyDiagnostics' => AdminScreens::diagnostics_text(),
			),
		);
	}

	/**
	 * The First run help, naming the site's timezone: the time typed is site time (F10).
	 */
	private function first_run_help(): string {
		/* translators: %s: the site's timezone, such as Europe/Berlin or +02:00. */
		return sprintf( __( 'Site time (%s). Leave empty to run at the next cron run.', 'performant-cron-manager' ), wp_timezone_string() );
	}

	/**
	 * "Once", then every registered schedule by interval, as WordPress labels it. A list, not a
	 * map, so the order survives JSON.
	 *
	 * @return array<int, array{name: string, label: string}>
	 */
	private function schedules(): array {
		$all = wp_get_schedules();
		uasort( $all, static fn( array $a, array $b ): int => (int) $a['interval'] <=> (int) $b['interval'] );
		$list = array(
			array(
				'name'  => '',
				'label' => __( 'Once', 'performant-cron-manager' ),
			),
		);
		foreach ( $all as $name => $schedule ) {
			$list[] = array(
				'name'  => (string) $name,
				'label' => (string) $schedule['display'],
			);
		}
		return $list;
	}

	/**
	 * Print the button that opens the form. It goes right after the Events heading.
	 */
	public function render_button(): void {
		printf(
			'<button type="button" id="perfcron-add-event-toggle" class="page-title-action" aria-expanded="false" aria-controls="perfcron-add-event" hidden>%s</button>',
			esc_html__( 'Add event', 'performant-cron-manager' )
		);
		echo '<p id="perfcron-add-event-result" class="perfcron-add-event-result"></p>';
	}

	/**
	 * Print the closed form. Each field has a real label and a slot for the route's message.
	 */
	public function render_form(): void {
		?>
		<form id="perfcron-add-event" class="perfcron-add-event" hidden novalidate>
			<?php
			$this->field( 'hook', __( 'Hook', 'performant-cron-manager' ), '<input type="text" id="perfcron-add-hook" name="hook" class="regular-text" required aria-required="true" autocomplete="off" spellcheck="false" />' );
			$this->field( 'args', __( 'Arguments', 'performant-cron-manager' ), '<textarea id="perfcron-add-args" name="args" class="large-text code" rows="2" placeholder="[]" spellcheck="false"></textarea>', __( 'A JSON array, for example [123, "abc"]. Leave empty for none.', 'performant-cron-manager' ) );
			$this->field( 'first-run', __( 'First run', 'performant-cron-manager' ), '<input type="datetime-local" id="perfcron-add-first-run" name="first_run" />', $this->first_run_help() );
			$this->field( 'schedule', __( 'Recurrence', 'performant-cron-manager' ), '<select id="perfcron-add-schedule" name="schedule"></select>' );
			?>
			<div id="perfcron-add-event-notice" class="perfcron-add-event-notice" role="alert"></div>
			<p class="perfcron-add-event-actions">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Add event', 'performant-cron-manager' ); ?></button>
				<button type="button" class="button perfcron-add-event-cancel"><?php esc_html_e( 'Cancel', 'performant-cron-manager' ); ?></button>
			</p>
		</form>
		<?php
	}

	/**
	 * One labelled field, its help and its error slot.
	 *
	 * @param string $id      Field id after `perfcron-add-`.
	 * @param string $label   Visible label.
	 * @param string $control The control's markup, all attributes literal.
	 * @param string $help    Help text, if any.
	 */
	private function field( string $id, string $label, string $control, string $help = '' ): void {
		$allowed = array(
			'input'    => array_fill_keys( array( 'type', 'id', 'name', 'class', 'required', 'aria-required', 'autocomplete', 'spellcheck' ), true ),
			'textarea' => array_fill_keys( array( 'id', 'name', 'class', 'rows', 'placeholder', 'spellcheck' ), true ),
			'select'   => array_fill_keys( array( 'id', 'name' ), true ),
		);
		printf( '<div class="perfcron-add-field"><label for="perfcron-add-%1$s">%2$s</label>', esc_attr( $id ), esc_html( $label ) );
		echo wp_kses( $control, $allowed );
		if ( '' !== $help ) {
			printf( '<p id="perfcron-add-%1$s-help" class="description">%2$s</p>', esc_attr( $id ), esc_html( $help ) );
		}
		printf( '<p id="perfcron-add-%s-error" class="perfcron-field-error" hidden></p></div>', esc_attr( $id ) );
	}
}
