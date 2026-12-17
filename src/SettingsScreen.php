<?php
/**
 * The Settings tab of the admin screens (SPEC §8 F8, §9 component 12 `AdminScreens`).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Settings\Settings;

/**
 * Tools → Cron Manager → Settings. Prints one field per `perfcron_settings` field from its schema,
 * the Send test email button under the alert fields, and the last delivery result of a real and
 * a test send. assets/settings.js saves through POST /settings and sends through POST /alerts/test.
 */
final class SettingsScreen {

	public const SCRIPT = 'perfcron-settings';

	// The last alert field; the test button follows it.
	private const LAST_ALERT_FIELD = 'alert_email';

	/**
	 * Create the tab.
	 *
	 * @param Settings     $settings The plugin's settings.
	 * @param StoppedAlert $alert    The cron-stopped alert, for the last delivery results.
	 */
	public function __construct( private Settings $settings, private StoppedAlert $alert ) {}

	/**
	 * What the script needs: the routes and translated text.
	 *
	 * @return array<string, mixed>
	 */
	public function screen_data(): array {
		return array(
			'settingsPath' => '/performant-cron/v1/settings',
			'testPath'     => '/performant-cron/v1/alerts/test',
			// What delivery() formats "Last test email" with, for settings.js after a send (#315).
			'dateFormat'   => get_option( 'date_format' ) . ' ' . get_option( 'time_format' ),
			'text'         => array(
				'saving'       => __( 'Saving…', 'performant-cron-manager' ),
				'saved'        => __( 'Settings saved.', 'performant-cron-manager' ),
				/* translators: %s: error message from the server. */
				'saveError'    => __( 'Could not save the settings: %s', 'performant-cron-manager' ),
				'sending'      => __( 'Sending a test email…', 'performant-cron-manager' ),
				/* translators: %s: email address. */
				'sent'         => __( 'Test email sent to %s. If it does not arrive, check the spam folder.', 'performant-cron-manager' ),
				/* translators: 1: email address, 2: the mail error, or "No error was reported." */
				'failed'       => __( 'The test email to %1$s could not be sent: %2$s Check the site\'s mail setup, for example with an SMTP plugin.', 'performant-cron-manager' ),
				'noError'      => __( 'No error was reported.', 'performant-cron-manager' ),
				/* translators: %s: error message from the server. */
				'requestError' => __( 'Could not send the test email: %s', 'performant-cron-manager' ),
				// The "Last test email" line after a send, as delivery() words it (#235).
				'lastTest'     => __( 'Last test email', 'performant-cron-manager' ),
				/* translators: 1: "Last alert email" or "Last test email", 2: date and time. */
				'sentAt'       => __( '%1$s: sent at %2$s.', 'performant-cron-manager' ),
				/* translators: 1: "Last alert email" or "Last test email", 2: date and time, 3: the mail error. */
				'notSentAt'    => __( '%1$s: not sent at %2$s. %3$s', 'performant-cron-manager' ),
			),
		);
	}

	/**
	 * Print the Settings tab.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$values     = $this->settings->all();
		$properties = $this->settings->schema()['properties'];
		?>
		<h2><?php esc_html_e( 'Settings', 'performant-cron-manager' ); ?></h2>
		<form id="perfcron-settings" class="perfcron-settings">
			<table class="form-table" role="presentation"><tbody>
			<?php
			foreach ( $properties as $key => $schema ) {
				$this->field( (string) $key, $schema, $values[ $key ] ?? null );
				if ( self::LAST_ALERT_FIELD === $key ) {
					$this->test_row();
				}
			}
			?>
			</tbody></table>
			<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save settings', 'performant-cron-manager' ); ?></button></p>
			<p id="perfcron-settings-state" class="perfcron-state" role="status" aria-live="polite"></p>
		</form>
		<noscript><p><?php esc_html_e( 'This screen needs JavaScript to save settings.', 'performant-cron-manager' ); ?></p></noscript>
		<?php
	}

	/**
	 * One settings row, its input chosen by the field's schema type.
	 *
	 * @param string               $key    Field key.
	 * @param array<string, mixed> $schema Field schema.
	 * @param mixed                $value  Current value.
	 */
	private function field( string $key, array $schema, $value ): void {
		$id    = 'perfcron-setting-' . str_replace( '_', '-', $key );
		$label = (string) ( $schema['description'] ?? $key );
		printf( '<tr><th scope="row"><label for="%1$s">%2$s</label></th><td>', esc_attr( $id ), esc_html( $label ) );
		if ( 'boolean' === ( $schema['type'] ?? '' ) ) {
			printf( '<input type="checkbox" id="%1$s" name="%2$s" value="1"%3$s />', esc_attr( $id ), esc_attr( $key ), checked( (bool) $value, true, false ) );
		} elseif ( 'integer' === ( $schema['type'] ?? '' ) ) {
			printf( '<input type="number" class="small-text" id="%1$s" name="%2$s" value="%3$d" min="%4$d" max="%5$d" />', esc_attr( $id ), esc_attr( $key ), (int) $value, (int) ( $schema['minimum'] ?? 0 ), (int) ( $schema['maximum'] ?? PHP_INT_MAX ) );
		} else {
			$type = 'email' === ( $schema['format'] ?? '' ) ? 'email' : 'text';
			printf( '<input type="%1$s" class="regular-text" id="%2$s" name="%3$s" value="%4$s" />', esc_attr( $type ), esc_attr( $id ), esc_attr( $key ), esc_attr( (string) $value ) );
		}
		echo '</td></tr>';
	}

	/**
	 * The test button, its live result, and the last real and test delivery results.
	 */
	private function test_row(): void {
		$last = $this->alert->state()['last'];
		?>
		<tr><th scope="row"><?php esc_html_e( 'Test email', 'performant-cron-manager' ); ?></th><td>
			<button type="button" id="perfcron-alert-test" class="button"><?php esc_html_e( 'Send test email', 'performant-cron-manager' ); ?></button>
			<p id="perfcron-alert-test-result" role="status" aria-live="polite"></p>
			<p class="description" id="perfcron-last-alert"><?php echo esc_html( $this->delivery( __( 'Last alert email', 'performant-cron-manager' ), $last['alert'] ?? null ) ); ?></p>
			<p class="description" id="perfcron-last-test"><?php echo esc_html( $this->delivery( __( 'Last test email', 'performant-cron-manager' ), $last['test'] ?? null ) ); ?></p>
		</td></tr>
		<?php
	}

	/**
	 * One line of the delivery log: when, and whether wp_mail took it.
	 *
	 * @param string                                           $what     Which email.
	 * @param array{time: int, sent: bool, error: string}|null $delivery The last result, if any.
	 */
	private function delivery( string $what, ?array $delivery ): string {
		if ( null === $delivery ) {
			/* translators: %s: "Last alert email" or "Last test email". */
			return sprintf( __( '%s: none sent yet.', 'performant-cron-manager' ), $what );
		}
		$when = (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $delivery['time'] );
		if ( $delivery['sent'] ) {
			/* translators: 1: "Last alert email" or "Last test email", 2: date and time. */
			return sprintf( __( '%1$s: sent at %2$s.', 'performant-cron-manager' ), $what, $when );
		}
		$error = '' !== $delivery['error'] ? $delivery['error'] : __( 'No error was reported.', 'performant-cron-manager' );
		/* translators: 1: "Last alert email" or "Last test email", 2: date and time, 3: the mail error. */
		return sprintf( __( '%1$s: not sent at %2$s. %3$s', 'performant-cron-manager' ), $what, $when, $error );
	}
}
