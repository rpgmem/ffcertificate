<?php
/**
 * Reregistration Tab
 *
 * Settings tab for the Reregistration feature (#951 phase 2). Currently hosts
 * the global **record template** selector: which pool template (kind `record`)
 * the reregistration record PDF uses. Editing/creating/duplicating the templates
 * themselves happens in the Document Templates hub — this tab only assigns one.
 *
 * @package FreeFormCertificate\Settings\Tabs
 * @since   6.20.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Settings\Tabs;

use FreeFormCertificate\Settings\SettingsTab;
use FreeFormCertificate\Core\AdminUI;
use FreeFormCertificate\Admin\CertTemplateCpt;
use FreeFormCertificate\Admin\CertTemplateReader;
use FreeFormCertificate\Admin\CertTemplateRecordResolver;
use FreeFormCertificate\Core\RequestInput;
use FreeFormCertificate\Core\PasswordInvite;
use FreeFormCertificate\Core\ReregistrationBannerWindow;
use FreeFormCertificate\Core\TermsAcceptance;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reregistration settings tab (record template selector).
 */
class TabReregistration extends SettingsTab {

	/**
	 * `admin_post_{$action}` slug for the save handler.
	 */
	private const SAVE_ACTION = 'ffc_save_record_template';

	/**
	 * Nonce action for the save form.
	 */
	private const NONCE = 'ffc_record_template';

	/**
	 * Init.
	 */
	protected function init(): void {
		$this->tab_id    = 'reregistration';
		$this->tab_group = 'content';
		$this->tab_title = __( 'Reregistration', 'ffcertificate' );
		// Clipboard, as on the Activity-Log tab. This was chosen when the icons
		// were emoji and `ffc-icon-id` / `ffc-icon-user` rendered as solid colour
		// blocks; since #1613 every icon is a monochrome SVG, so that reason is
		// gone and the choice is now only a matter of meaning.
		$this->tab_icon  = 'ffc-icon-user-check';
		$this->tab_order = 55;

		add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'handle_save' ) );
	}

	/**
	 * Gated by the reregistration caps (the feature's own capability).
	 */
	public function get_view_cap(): string {
		return 'ffc_view_reregistration';
	}

	/**
	 * Manage cap — the reregistration manage capability.
	 */
	public function get_manage_cap(): string {
		return 'ffc_manage_reregistration';
	}

	/**
	 * Hub list URL, pre-filtered to record templates.
	 *
	 * @return string
	 */
	private static function hub_list_url(): string {
		return admin_url( 'edit.php?post_type=' . CertTemplateCpt::POST_TYPE . '&ffc_kind=' . CertTemplateCpt::KIND_RECORD );
	}

	/**
	 * New record-template URL (kind preset).
	 *
	 * @return string
	 */
	private static function hub_new_url(): string {
		return admin_url( 'post-new.php?post_type=' . CertTemplateCpt::POST_TYPE . '&ffc_kind=' . CertTemplateCpt::KIND_RECORD );
	}

	/**
	 * Edit-screen URL for a template id.
	 *
	 * @param int $id Template post id.
	 * @return string
	 */
	private static function hub_edit_url( int $id ): string {
		return admin_url( 'post.php?post=' . $id . '&action=edit' );
	}

	/**
	 * Render the record selector + hub links.
	 *
	 * @return void
	 */
	public function render(): void {
		$templates = CertTemplateReader::list_for_editor( CertTemplateCpt::KIND_RECORD );
		$selected  = CertTemplateRecordResolver::selected_id();
		$can_edit  = $selected > 0 && ! CertTemplateReader::is_default( $selected );

		if ( RequestInput::has_get( 'ffc_saved' ) ) {
			\FreeFormCertificate\Core\AdminNotice::render(
				'success',
				esc_html__( 'Record template saved.', 'ffcertificate' )
			);
		}
		?>
		<div class="ffc-settings-wrap">
		<div class="card">
		<h2 class="ffc-icon-user-check"><?php esc_html_e( 'Record Template', 'ffcertificate' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Choose which template the reregistration record PDF uses. Create, edit and duplicate record templates in the Document Templates hub.', 'ffcertificate' ); ?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ffc-record-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>">
			<?php wp_nonce_field( self::NONCE ); ?>
			<p>
				<label for="ffc_record_template"><strong><?php esc_html_e( 'Template:', 'ffcertificate' ); ?></strong></label>
				<select name="ffc_record_template" id="ffc_record_template">
					<option value="0"<?php selected( $selected, 0 ); ?>><?php esc_html_e( 'Shipped default', 'ffcertificate' ); ?></option>
					<?php foreach ( $templates as $tpl ) : ?>
						<option value="<?php echo esc_attr( (string) $tpl['id'] ); ?>"<?php selected( $selected, (int) $tpl['id'] ); ?>>
							<?php
							echo esc_html(
								$tpl['is_default']
									/* translators: %s: template title */
									? sprintf( __( '%s (default)', 'ffcertificate' ), $tpl['label'] )
									: $tpl['label']
							);
							?>
						</option>
					<?php endforeach; ?>
				</select>
				<?php
				if ( $can_edit ) {
					AdminUI::render_button(
						array(
							'label'    => __( 'Edit this template', 'ffcertificate' ),
							'category' => 'neutral',
							'icon'     => 'edit',
							'href'     => self::hub_edit_url( $selected ),
							'attrs'    => array(
								'target' => '_blank',
								'rel'    => 'noopener',
							),
						)
					);
				}
				?>
			</p>
			<p>
				<?php
				AdminUI::render_button(
					array(
						'label'    => __( 'Manage record templates', 'ffcertificate' ),
						'category' => 'neutral',
						'icon'     => 'list',
						'href'     => self::hub_list_url(),
						'attrs'    => array(
							'target' => '_blank',
							'rel'    => 'noopener',
						),
					)
				);
				AdminUI::render_button(
					array(
						'label'    => __( 'New record template', 'ffcertificate' ),
						'category' => 'create',
						'icon'     => 'plus',
						'href'     => self::hub_new_url(),
						'attrs'    => array(
							'target' => '_blank',
							'rel'    => 'noopener',
						),
					)
				);
				?>
			</p>
			<h3 class="ffc-icon-key"><?php esc_html_e( 'Invitation password link', 'ffcertificate' ); ?></h3>
			<p class="description">
				<?php esc_html_e( 'The invitation and reminder emails carry a link that lets the member define their own password and land straight in the dashboard. The link does not create a session by itself: it opens the password screen, and it can only be used once.', 'ffcertificate' ); ?>
			</p>
			<p>
				<label for="ffc_invite_password_link_hours"><strong><?php esc_html_e( 'Link expires after (hours):', 'ffcertificate' ); ?></strong></label>
				<input type="number" name="ffc_invite_password_link_hours" id="ffc_invite_password_link_hours"
					class="small-text"
					min="<?php echo esc_attr( (string) PasswordInvite::MIN_HOURS ); ?>"
					max="<?php echo esc_attr( (string) PasswordInvite::MAX_HOURS ); ?>"
					step="1"
					required
					value="<?php echo esc_attr( (string) PasswordInvite::expiration_hours() ); ?>">
				<span class="description">
					<?php
					printf(
						/* translators: 1: minimum hours, 2: maximum hours, 3: default hours */
						esc_html__( 'Between %1$d and %2$d hours. Default: %3$d.', 'ffcertificate' ),
						(int) PasswordInvite::MIN_HOURS,
						(int) PasswordInvite::MAX_HOURS,
						(int) PasswordInvite::DEFAULT_HOURS
					);
					?>
				</span>
			</p>
			<h3 class="ffc-icon-checkmark"><?php esc_html_e( 'Approved banner on the dashboard', 'ffcertificate' ); ?></h3>
			<p>
				<label for="ffc_rereg_approved_banner_days"><strong><?php esc_html_e( 'Hide the approved banner after (days)', 'ffcertificate' ); ?></strong></label>
				<input type="number" name="ffc_rereg_approved_banner_days" id="ffc_rereg_approved_banner_days"
					class="small-text"
					min="<?php echo esc_attr( (string) ReregistrationBannerWindow::MIN_DAYS ); ?>"
					max="<?php echo esc_attr( (string) ReregistrationBannerWindow::MAX_DAYS ); ?>"
					step="1"
					required
					value="<?php echo esc_attr( (string) ReregistrationBannerWindow::days() ); ?>">
				<span class="description">
					<?php esc_html_e( 'Counted from the later of the campaign\'s end and the approval. 0 keeps it visible.', 'ffcertificate' ); ?>
				</span>
			</p>
			<h3 class="ffc-icon-scroll"><?php esc_html_e( 'Terms of use', 'ffcertificate' ); ?></h3>
			<p class="description">
				<?php esc_html_e( 'A person accepts these terms on the screen that completes their details, in the app and on the dashboard, before going on. The acceptance is kept on their account with the version and the time, and a certificate issued from the profile takes it as the consent the form asks for. Leave the text empty to ask for no terms.', 'ffcertificate' ); ?>
			</p>
			<p>
				<label for="ffc_terms_text"><strong><?php esc_html_e( 'Text:', 'ffcertificate' ); ?></strong></label><br>
				<textarea name="ffc_terms_text" id="ffc_terms_text" class="large-text" rows="8"><?php echo esc_textarea( TermsAcceptance::text() ); ?></textarea>
			</p>
			<p>
				<label for="ffc_terms_version"><strong><?php esc_html_e( 'Version:', 'ffcertificate' ); ?></strong></label>
				<input type="number" name="ffc_terms_version" id="ffc_terms_version"
					class="small-text" min="1" step="1" required
					value="<?php echo esc_attr( (string) TermsAcceptance::version() ); ?>">
				<span class="description">
					<?php esc_html_e( 'Raise it after a change that everyone should accept again.', 'ffcertificate' ); ?>
				</span>
			</p>
			<?php AdminUI::render_save_button(); ?>
		</form>
		</div>
		</div><!-- .ffc-settings-wrap -->
		<?php
	}

	/**
	 * Persist the selected record template id, then redirect to the tab.
	 *
	 * @return void
	 */
	public function handle_save(): void {
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_reregistration' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage these settings.', 'ffcertificate' ) );
		}
		check_admin_referer( self::NONCE );

		$id = \FreeFormCertificate\Core\RequestInput::get_post_int( 'ffc_record_template', 0 );
		// Keep only an id that actually points at a record template (0 otherwise).
		if ( $id > 0 && CertTemplateCpt::KIND_RECORD !== CertTemplateReader::get_kind( $id ) ) {
			$id = 0;
		}

		update_option( CertTemplateRecordResolver::OPTION, $id );

		// An empty field means "not supplied", NEVER zero: `(int) ''` is 0, and
		// zero here would mean either "expires immediately" or "never expires"
		// -- two different disasters (the #1114 lesson). The `required` in the
		// markup is only the cheap half; the guard is this branch.
		// The banner window follows the same rule: `0` is a real value here
		// ("never hide"), so a cleared field read as `0` would silently turn
		// the expiry off (#1887).
		$updates = array();
		$raw     = RequestInput::get_post_string( 'ffc_invite_password_link_hours', '' );
		if ( '' !== $raw && is_numeric( $raw ) ) {
			$updates['invite_password_link_hours'] = PasswordInvite::clamp_hours( (int) $raw );
		}
		$raw = RequestInput::get_post_string( 'ffc_rereg_approved_banner_days', '' );
		if ( '' !== $raw && is_numeric( $raw ) ) {
			$updates['rereg_approved_banner_days'] = ReregistrationBannerWindow::clamp_days( (int) $raw );
		}

		// The terms are written whenever the form posts them, empty included:
		// an empty text is how the site asks for none (#3360).
		if ( isset( $_POST['ffc_terms_text'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() above.
			$updates['terms_text'] = wp_kses_post( wp_unslash( (string) $_POST['ffc_terms_text'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- check_admin_referer() above; sanitized by wp_kses_post().
		}
		$raw = RequestInput::get_post_string( 'ffc_terms_version', '' );
		if ( '' !== $raw && is_numeric( $raw ) ) {
			$updates['terms_version'] = max( 1, (int) $raw );
		}

		if ( ! empty( $updates ) ) {
			$settings = get_option( 'ffc_settings', array() );
			if ( ! is_array( $settings ) ) {
				$settings = array();
			}
			// Merge, never a rebuild: this tab does not go through
			// `SettingsSaveHandler`, so it has to preserve everything the
			// other tabs wrote on its own.
			update_option( 'ffc_settings', array_merge( $settings, $updates ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=ffc-settings&tab=' . $this->tab_id . '&ffc_saved=1' ) );
		exit;
	}
}
