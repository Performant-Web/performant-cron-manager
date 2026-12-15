<?php
/**
 * The Diagnosis tab of the admin screens (SPEC §8 F4, §9 component 12 `AdminScreens`).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Tools → Cron Manager → Diagnosis. Prints one "Run diagnosis" button and an empty results
 * region; assets/diagnosis.js calls POST /diagnose only when the button is pressed, so opening
 * the tab runs no check and makes no HTTP request. Below the results is the Copy diagnostics
 * section (#156), which builds its block without any HTTP request.
 */
final class DiagnosisScreen {

	public const SCRIPT = 'perfcron-diagnosis';

	/**
	 * Create the tab.
	 *
	 * @param CopyDiagnosticsSection $copy_diagnostics The Copy diagnostics section.
	 */
	public function __construct( private CopyDiagnosticsSection $copy_diagnostics ) {}

	/**
	 * What the script needs: the route, the status words and translated text.
	 *
	 * @return array<string, mixed>
	 */
	public function screen_data(): array {
		return array(
			'path'     => '/performant-cron/v1/diagnose',
			'statuses' => array(
				'pass'  => __( 'Passed', 'performant-cron-manager' ),
				'warn'  => __( 'Warning', 'performant-cron-manager' ),
				'fail'  => __( 'Failed', 'performant-cron-manager' ),
				'error' => __( "Couldn't run", 'performant-cron-manager' ),
			),
			'text'     => array(
				'loading'        => __( 'Running the checks. This can take up to 10 seconds.', 'performant-cron-manager' ),
				/* translators: %s: error message from the server. */
				'error'          => __( "Couldn't run the diagnosis: %s.", 'performant-cron-manager' ),
				/* translators: %s: the worst check status, such as Warning. */
				'overall'        => __( 'Overall: %s', 'performant-cron-manager' ),
				'cause'          => __( 'Cause:', 'performant-cron-manager' ),
				'fix'            => __( 'Fix:', 'performant-cron-manager' ),
				'details'        => __( 'Details', 'performant-cron-manager' ),
				'learnMore'      => __( 'Learn more', 'performant-cron-manager' ),
				/* translators: %s: the check's label, such as "Spawn test". */
				'learnMoreAbout' => __( 'Learn more: %s', 'performant-cron-manager' ),
			),
		);
	}

	/**
	 * Print the Diagnosis tab: what it does, the button, a live region, the results region, then
	 * the Copy diagnostics section.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<h2><?php esc_html_e( 'Diagnosis', 'performant-cron-manager' ); ?></h2>
		<p><?php esc_html_e( 'Checks whether WP-Cron can run on this site, including a test request to wp-cron.php, and says what to fix.', 'performant-cron-manager' ); ?></p>
		<p><button type="button" id="perfcron-diagnose" class="button button-primary"><?php esc_html_e( 'Run diagnosis', 'performant-cron-manager' ); ?></button></p>
		<p id="perfcron-diagnosis-state" class="perfcron-state" role="status" aria-live="polite"></p>
		<div id="perfcron-diagnosis-results" class="perfcron-diagnosis"></div>
		<noscript><p><?php esc_html_e( 'This screen needs JavaScript to run the diagnosis.', 'performant-cron-manager' ); ?></p></noscript>
		<?php
		$this->copy_diagnostics->render();
	}
}
