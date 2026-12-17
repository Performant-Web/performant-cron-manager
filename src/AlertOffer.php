<?php
/**
 * F8's one-time offer of the cron-stopped email on the Overview tab (SPEC §8 F8, §9 component 12).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Performant\CronManager\Core\Settings\Settings;
use WP_Error;

/**
 * The alert is off until the owner switches it on (factory DECISIONS row 115). Until someone answers,
 * the Overview tab offers it once: an unticked box, the address, Save and No thanks. Either answer
 * hides the block for every administrator. A plain form posted to our own screen, so it works
 * without JavaScript; the answer is handled on `load-tools_page_…`, before any output.
 */
final class AlertOffer {

	public const OPTION = 'perfcron_alert_offer';
	public const ACTION = 'perfcron_alert_offer';

	/**
	 * The error of a Save that was refused, shown in the block on the same request.
	 *
	 * @var WP_Error|null
	 */
	private ?WP_Error $error = null;

	/**
	 * Create the offer.
	 *
	 * @param Settings $settings The plugin's settings.
	 */
	public function __construct( private Settings $settings ) {}

	/**
	 * Handle the answer on our screen only.
	 */
	public function hook(): void {
		add_action( 'load-tools_page_' . AdminScreens::SLUG, array( $this, 'handle' ) );
	}

	/**
	 * Whether an administrator has answered: `saved` or `declined` is stored (autoload off, read on our screen only).
	 */
	public function answered(): bool {
		return '' !== (string) get_option( self::OPTION, '' );
	}

	/**
	 * A POST from the block: check the capability and nonce as the Settings tab does, store the answer,
	 * then redirect back so a reload doesn't post again. A refused address keeps the block open.
	 */
	public function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only routes the request; answer() checks the nonce.
		if ( ! isset( $_POST['perfcron_offer'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( self::ACTION );
		$answer = sanitize_key( wp_unslash( $_POST['perfcron_offer'] ) );
		$email  = isset( $_POST['perfcron_offer_email'] ) ? sanitize_text_field( wp_unslash( $_POST['perfcron_offer_email'] ) ) : '';
		$result = $this->answer( $answer, ! empty( $_POST['perfcron_offer_alert'] ), $email );
		if ( true !== $result ) {
			$this->error = $result;
			return;
		}
		wp_safe_redirect( admin_url( 'tools.php?page=' . AdminScreens::SLUG ) );
		exit;
	}

	/**
	 * Store an answer. `save` stores the box and the address (the site's admin email is kept as
	 * empty, so the alert follows it if it changes); `decline` stores nothing else.
	 *
	 * @param string $answer `save` or `decline`.
	 * @param bool   $alert  Whether "Email me when cron stops" was ticked.
	 * @param string $email  The address.
	 * @return true|WP_Error True when stored; the Settings error when the address is refused.
	 */
	public function answer( string $answer, bool $alert, string $email ): bool|WP_Error {
		if ( 'save' === $answer ) {
			$email  = strtolower( $email ) === strtolower( (string) get_option( 'admin_email' ) ) ? '' : $email;
			$result = $this->settings->update(
				array(
					'stopped_alert' => $alert,
					'alert_email'   => $email,
				)
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		update_option( self::OPTION, 'save' === $answer ? 'saved' : 'declined', false );
		return true;
	}

	/**
	 * Print the block, unless it has been answered.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) || $this->answered() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Refilled after a refused Save; handle() checked the nonce.
		$posted = null !== $this->error && isset( $_POST['perfcron_offer_email'] ) ? sanitize_text_field( wp_unslash( $_POST['perfcron_offer_email'] ) ) : null;
		$email  = $posted ?? (string) $this->settings->get( 'alert_email' );
		$email  = '' !== $email || null !== $posted ? $email : (string) get_option( 'admin_email' );
		?>
		<section class="perfcron-alert-offer notice notice-info inline" aria-labelledby="perfcron-alert-offer-title">
			<h2 id="perfcron-alert-offer-title"><?php esc_html_e( 'Get an email if cron stops?', 'performant-cron-manager' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'tools.php?page=' . AdminScreens::SLUG ) ); ?>">
				<?php wp_nonce_field( self::ACTION ); ?>
				<p><label><input type="checkbox" name="perfcron_offer_alert" value="1" /> <?php esc_html_e( 'Email me when cron stops', 'performant-cron-manager' ); ?></label></p>
				<p>
					<label for="perfcron-offer-email"><?php esc_html_e( 'Send it to', 'performant-cron-manager' ); ?></label>
					<input type="email" class="regular-text" id="perfcron-offer-email" name="perfcron_offer_email" value="<?php echo esc_attr( $email ); ?>" />
				</p>
				<?php if ( null !== $this->error ) : ?>
					<p class="perfcron-error" role="alert">
						<?php
						/* translators: %s: error message from the server. */
						echo esc_html( sprintf( __( 'Could not save the settings: %s', 'performant-cron-manager' ), $this->error->get_error_message() ) );
						?>
					</p>
				<?php endif; ?>
				<p class="description"><?php esc_html_e( 'You can change this later on the Settings tab.', 'performant-cron-manager' ); ?></p>
				<p>
					<button type="submit" name="perfcron_offer" value="save" class="button button-primary"><?php esc_html_e( 'Save', 'performant-cron-manager' ); ?></button>
					<button type="submit" name="perfcron_offer" value="decline" class="button"><?php esc_html_e( 'No thanks', 'performant-cron-manager' ); ?></button>
				</p>
			</form>
		</section>
		<?php
	}
}
