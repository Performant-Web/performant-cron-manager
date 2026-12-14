<?php
/**
 * The Copy diagnostics section of the Diagnosis tab (SPEC §9 component 16, #156).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Prints the Diagnostics block in a read-only textarea, so it can be selected and copied without
 * JavaScript, and a hidden Copy button that assets/copy-diagnostics.js shows and wires up.
 * The block is built only when this section is printed (SPEC §10): never on other tabs.
 */
final class CopyDiagnosticsSection {

	public const SCRIPT = 'perfcron-copy-diagnostics';

	/**
	 * Create the section.
	 *
	 * @param Diagnostics $diagnostics The block builder.
	 */
	public function __construct( private Diagnostics $diagnostics ) {}

	/**
	 * Print the heading, the sentence, the textarea, the button and its live region.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<section id="perfcron-diagnostics-section" class="perfcron-diagnostics" aria-labelledby="perfcron-diagnostics-title">
		<h2 id="perfcron-diagnostics-title"><?php esc_html_e( 'Copy diagnostics', 'performant-cron-manager' ); ?></h2>
		<p><?php esc_html_e( "Paste this into a support request. It has no email addresses, no passwords and no addresses beyond your site's domain.", 'performant-cron-manager' ); ?></p>
		<p><label for="perfcron-diagnostics"><?php esc_html_e( 'Diagnostics', 'performant-cron-manager' ); ?></label></p>
		<textarea id="perfcron-diagnostics" readonly rows="20" class="large-text code"><?php echo esc_textarea( $this->diagnostics->text() ); ?></textarea>
		<p><button type="button" class="button button-primary" id="perfcron-copy-diagnostics" data-copied="<?php esc_attr_e( 'Diagnostics copied.', 'performant-cron-manager' ); ?>" data-fallback="<?php esc_attr_e( 'Press Ctrl+C (Cmd+C on a Mac) to copy.', 'performant-cron-manager' ); ?>" hidden><?php esc_html_e( 'Copy diagnostics', 'performant-cron-manager' ); ?></button></p>
		<p id="perfcron-copy-diagnostics-state" class="perfcron-state" role="status" aria-live="polite"></p>
		</section>
		<?php
	}
}
