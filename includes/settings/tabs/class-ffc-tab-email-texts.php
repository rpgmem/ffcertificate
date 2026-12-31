<?php
/**
 * Email Texts Settings Tab (#976)
 *
 * The global email-body hub (#964/#965): the per-email subject + body of every
 * token-based plugin email, edited once here, plus the read-only "All plugin
 * emails" directory. Split out of the SMTP tab so transport (SMTP), chrome
 * (Email Model) and per-email texts each get their own focused screen in the
 * Communication group.
 *
 * @package FreeFormCertificate\Settings\Tabs
 * @since   6.21.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Settings\Tabs;

use FreeFormCertificate\Settings\SettingsTab;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email Texts settings tab.
 */
class TabEmailTexts extends SettingsTab {

	/**
	 * Init.
	 */
	protected function init(): void {
		$this->tab_id    = 'email_texts';
		$this->tab_group = 'communication';
		$this->tab_title = __( 'Email texts', 'ffcertificate' );
		$this->tab_icon  = 'ffc-icon-email';
		$this->tab_order = 22;

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
	}

	/**
	 * The hub edits its own option under a dedicated cap, so a delegated
	 * email-copy editor (holding `ffc_manage_email_templates` but not the blanket
	 * `ffc_manage_settings`) is not locked out by the settings read-only fieldset.
	 *
	 * @return string
	 */
	public function get_manage_cap(): string {
		return 'ffc_manage_email_templates';
	}

	/**
	 * Enqueue the shared "Restore Default Text" button infra for the hub editors
	 * — moved here from the SMTP tab in the #976 split. Only loaded when the user
	 * can reach the hub. Each key maps to the shipped FILE default (so restore
	 * reloads the shipped wording, not the current global override).
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_scripts( string $hook ): void {
		if ( ! $this->should_enqueue_on( $hook ) ) {
			return;
		}
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_email_templates' ) ) {
			return;
		}

		$s = \FreeFormCertificate\Core\AssetHelper::asset_suffix();

		$ffc_restore_defaults = array();
		foreach ( array_keys( self::email_body_hub_catalog() ) as $ffc_key ) {
			$ffc_restore_defaults[ $ffc_key ] = array(
				'subject' => \FreeFormCertificate\Core\EmailTemplates::body( $ffc_key, 'subject' ),
				'body'    => \FreeFormCertificate\Core\EmailTemplates::body( $ffc_key, 'body' ),
				'confirm' => __( 'Replace this email with its shipped default text? Your changes to it will be lost when you save.', 'ffcertificate' ),
			);
		}
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-email-restore-default' );
		wp_localize_script( 'ffc-email-restore-default', 'ffcEmailRestoreDefaults', $ffc_restore_defaults );

		// Per-email selector (#976 B2): the hub renders one plain <textarea> per
		// email but shows only the selected one and initializes TinyMCE on demand
		// (wp.editor.initialize / .remove), so the 15 editors no longer all boot at
		// once. wp_enqueue_editor() loads the TinyMCE + Quicktags assets the runtime
		// initializer needs.
		//
		// The `editor` dependency below buys the wp.editor API, NOT the TinyMCE
		// runtime — wp_enqueue_editor() prints that from a later footer hook than
		// the one printing enqueued scripts. ffc-email-texts.js therefore defers
		// its work to DOM ready, by which point every footer script has run.
		// `wp-tinymce` is deliberately NOT listed here: it would order things
		// correctly too, but a site that dequeues that handle would then drop this
		// script entirely and lose the picker altogether.
		wp_enqueue_editor();
		wp_enqueue_script(
			'ffc-email-texts',
			FFC_PLUGIN_URL . "assets/js/ffc-email-texts{$s}.js",
			array( 'jquery', 'editor', 'quicktags' ),
			FFC_VERSION,
			true
		);
		wp_localize_script(
			'ffc-email-texts',
			'ffcEmailTexts',
			array(
				'editorSettings' => array(
					'mediaButtons' => false,
					'tinymce'      => array(
						'toolbar1' => 'bold,italic,underline,bullist,numlist,link,unlink,undo,redo',
						'toolbar2' => '',
						'wpautop'  => true,
						'height'   => 220,
					),
					'quicktags'    => array( 'buttons' => 'strong,em,link,ul,ol,li,close' ),
				),
			)
		);
	}

	/**
	 * Render: process the hub save, then the P5 notice, the hub editors, and the
	 * "All plugin emails" directory.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( $this->maybe_save_email_bodies() ) {
			\FreeFormCertificate\Core\AdminNotice::render(
				'success',
				esc_html__( 'Email texts saved.', 'ffcertificate' )
			);
		}
		?>
		<div class="ffc-settings-wrap">
		<?php
		\FreeFormCertificate\Core\EmailDisabledNotice::render();
		$this->render_email_body_hub();
		$this->render_email_index();
		?>
		</div>
		<?php
	}

	/**
	 * The emails the global email-body hub (#964, #965) can edit. Each key is an
	 * allowlisted {@see \FreeFormCertificate\Core\EmailTemplates} template whose
	 * real send default IS its token file. `label` names the email; `tokens` is
	 * the per-email `{{token}}` help list shown under the editor.
	 *
	 * @return array<string, array{label:string, tokens:array<int, string>}>
	 */
	private static function email_body_hub_catalog(): array {
		return array(
			'certificate-user'              => array(
				'label'  => __( 'Certificate email to the user', 'ffcertificate' ),
				'tokens' => array( 'name', 'form_title', 'date', 'auth_code', 'validation_url' ),
			),
			'quiz-graded-passed'            => array(
				'label'  => __( 'Quiz graded: passed', 'ffcertificate' ),
				'tokens' => array( 'name', 'form_title', 'percent', 'auth_code', 'validation_url' ),
			),
			'quiz-graded-not-passed'        => array(
				'label'  => __( 'Quiz graded: not passed', 'ffcertificate' ),
				'tokens' => array( 'name', 'form_title', 'percent', 'result_line', 'attempts_line' ),
			),
			'selfscheduling-confirmation'   => array(
				'label'  => __( 'Appointment booking confirmation', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'user_email', 'calendar_title', 'session_name', 'session_label', 'session_block', 'appointment_date', 'appointment_time', 'status_message', 'status_label', 'user_notes_block', 'receipt_button', 'cancel_button' ),
			),
			'appointment-approval'          => array(
				'label'  => __( 'Appointment approved', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'user_email', 'calendar_title', 'session_name', 'session_label', 'session_block', 'appointment_date', 'appointment_time', 'receipt_button', 'cancel_button' ),
			),
			'appointment-cancellation'      => array(
				'label'  => __( 'Appointment cancelled', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'user_email', 'calendar_title', 'session_name', 'session_label', 'session_block', 'appointment_date', 'appointment_time', 'cancellation_reason_block' ),
			),
			'appointment-reminder'          => array(
				'label'  => __( 'Appointment reminder', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'user_email', 'calendar_title', 'session_name', 'session_label', 'session_block', 'appointment_date', 'appointment_time', 'cancel_button' ),
			),
			'appointment-promoted'          => array(
				'label'  => __( 'Waitlist spot opened (promotion)', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'user_email', 'calendar_title', 'session_name', 'session_label', 'session_block', 'appointment_date', 'appointment_time', 'status_message', 'receipt_button', 'cancel_button' ),
			),
			'appointment-waitlisted'        => array(
				'label'  => __( 'Added to waitlist', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'user_email', 'calendar_title', 'session_name', 'session_label', 'session_block', 'appointment_date', 'appointment_time', 'waitlist_button' ),
			),
			'date-message-birthday'         => array(
				'label'  => __( 'Birthday message (default for new rules)', 'ffcertificate' ),
				'tokens' => array( 'name', 'first_name', 'last_name', 'full_name', 'email', 'date', 'age', 'days_until', 'site_name', 'dashboard_url', 'unsubscribe_url' ),
			),
			'date-message-announcement'     => array(
				'label'  => __( 'Announcement message (default for new announcements)', 'ffcertificate' ),
				'tokens' => array( 'name', 'first_name', 'last_name', 'full_name', 'email', 'site_name', 'dashboard_url', 'unsubscribe_url' ),
			),
			'recruitment-convocation'       => array(
				'label'  => __( 'Recruitment convocation', 'ffcertificate' ),
				'tokens' => array( 'name', 'cpf_masked', 'rf_masked', 'email_masked', 'adjutancy', 'notice_code', 'notice_name', 'rank', 'score', 'is_pcd', 'date_to_assume', 'time_to_assume', 'called_at', 'site_name', 'site_url', 'notes', 'my_calls_url', 'set_password_url', 'respond_by_line' ),
			),
			'recruitment-cancellation'      => array(
				'label'  => __( 'Recruitment call cancelled', 'ffcertificate' ),
				'tokens' => array( 'name', 'adjutancy', 'notice_code', 'notice_name', 'rank', 'date_to_assume', 'time_to_assume', 'called_at', 'cancellation_reason', 'site_name', 'site_url' ),
			),
			'reregistration-invitation'     => array(
				'label'  => __( 'Reregistration invitation', 'ffcertificate' ),
				// `status_line`, `action_label` and `opening_line` are supplied per
				// recipient and their values are not editable here (#1300, #2242)
				// -- the operator can move or remove them, not reword them.
				'tokens' => array( 'user_name', 'reregistration_title', 'audience_name', 'start_date', 'end_date', 'dashboard_url', 'set_password_url', 'opening_line', 'status_line', 'action_label', 'site_name' ),
			),
			'reregistration-reminder'       => array(
				'label'  => __( 'Reregistration reminder', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'reregistration_title', 'audience_name', 'start_date', 'end_date', 'days_left', 'dashboard_url', 'set_password_url', 'site_name' ),
			),
			'reregistration-confirmation'   => array(
				'label'  => __( 'Reregistration confirmation', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'reregistration_title', 'audience_name', 'submission_status', 'auth_code', 'magic_link_url', 'dashboard_url', 'site_name' ),
			),
			'reregistration-approved'       => array(
				'label'  => __( 'Reregistration approved', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'reregistration_title', 'audience_name', 'start_date', 'end_date', 'auth_code', 'dashboard_url', 'site_name' ),
			),
			'reregistration-rejected'       => array(
				'label'  => __( 'Reregistration not approved', 'ffcertificate' ),
				// `reason` is what the reviewer typed (#2242).
				'tokens' => array( 'user_name', 'reregistration_title', 'audience_name', 'start_date', 'end_date', 'reason', 'dashboard_url', 'site_name' ),
			),
			'reregistration-returned'       => array(
				'label'  => __( 'Reregistration returned for revision', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'reregistration_title', 'audience_name', 'start_date', 'end_date', 'reason', 'dashboard_url', 'site_name' ),
			),
			'audience-booking'              => array(
				'label'  => __( 'Audience booking confirmation', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'user_email', 'environment_name', 'environment_label', 'schedule_name', 'booking_date', 'time', 'start_time', 'end_time', 'description', 'audiences', 'creator_name', 'site_name', 'site_url' ),
			),
			'audience-cancellation'         => array(
				'label'  => __( 'Audience booking cancellation', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'user_email', 'environment_name', 'environment_label', 'schedule_name', 'booking_date', 'time', 'start_time', 'end_time', 'description', 'audiences', 'cancelled_by_name', 'cancellation_reason', 'site_name', 'site_url' ),
			),
			'audience-admin-cancellation'   => array(
				'label'  => __( 'Audience booking cancelled by an administrator', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'user_email', 'environment_name', 'environment_label', 'schedule_name', 'booking_date', 'time', 'start_time', 'end_time', 'description', 'audiences', 'cancelled_by_name', 'cancellation_reason', 'site_name', 'site_url' ),
			),
			'audience-change'               => array(
				'label'  => __( 'Audience booking changed', 'ffcertificate' ),
				// The booking as it now stands, then what it was (#2243).
				'tokens' => array( 'user_name', 'user_email', 'environment_name', 'environment_label', 'schedule_name', 'booking_date', 'time', 'start_time', 'end_time', 'description', 'audiences', 'changed_by_name', 'previous_environment', 'previous_date', 'previous_time', 'site_name', 'site_url' ),
			),
			'certificate-complete'          => array(
				'label'  => __( 'Complete your certificate (terminal reading)', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'form_title', 'form_link', 'missing', 'closes_at', 'site_name' ),
			),
			'audience-post-event-invite'    => array(
				'label'  => __( 'Audience post-event form invitation', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'event', 'schedule_name', 'form_title', 'form_link', 'closes_at', 'site_name' ),
			),
			'audience-operator-access'      => array(
				'label'  => __( 'Audience event operator access', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'event_title', 'event_schedule', 'checkin_qr', 'operator_link', 'operator_code', 'operator_link_expires', 'site_name' ),
			),
			'presence-device-replaced'      => array(
				'label'  => __( 'Presence device replaced', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'activated_at', 'site_name' ),
			),
			'audience-groups-review'        => array(
				'label'  => __( 'Review your audience groups', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'reason', 'site_name', 'dashboard_button' ),
			),
			'access-granted'                => array(
				'label'  => __( 'Access granted to a user', 'ffcertificate' ),
				'tokens' => array( 'user_name', 'context_label', 'site_name', 'dashboard_button' ),
			),
			'calendar-deleted-cancellation' => array(
				'label'  => __( 'Appointment cancelled (calendar deleted)', 'ffcertificate' ),
				'tokens' => array( 'site_name', 'calendar_title', 'appointment_date', 'appointment_time' ),
			),
		);
	}

	/**
	 * Persist the email-body hub form (#964) — its own POST, separate from the
	 * main settings forms. Nonce-checked, then gated on the dedicated
	 * `ffc_manage_email_templates` cap (a view-only user can still POST the nonce
	 * directly, so the capability is enforced here, not only in the hidden UI).
	 *
	 * Each catalogued email is written via
	 * {@see \FreeFormCertificate\Core\EmailTemplates::save_global()}; a subject +
	 * body that both equal the shipped file default clear the override instead
	 * (⇒ the email falls back to its file default and tracks future changes).
	 *
	 * @return bool True when a save was processed (so the caller can flash a notice).
	 */
	private function maybe_save_email_bodies(): bool {
		if ( ! isset( $_POST['ffc_save_email_bodies'] ) ) {
			return false;
		}
		check_admin_referer( 'ffc_email_bodies_nonce' );
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_email_templates' ) ) {
			return false;
		}

		$raw = ( isset( $_POST['ffc_email_bodies'] ) && is_array( $_POST['ffc_email_bodies'] ) )
			? wp_unslash( $_POST['ffc_email_bodies'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field is sanitized individually below (kses/text).
			: array();

		foreach ( array_keys( self::email_body_hub_catalog() ) as $name ) {
			$entry   = ( isset( $raw[ $name ] ) && is_array( $raw[ $name ] ) ) ? $raw[ $name ] : array();
			$subject = isset( $entry['subject'] ) ? sanitize_text_field( (string) $entry['subject'] ) : '';
			$body    = isset( $entry['body'] ) ? wp_kses_post( (string) $entry['body'] ) : '';

			$file_subject = \FreeFormCertificate\Core\EmailTemplates::body( $name, 'subject' );
			$file_body    = \FreeFormCertificate\Core\EmailTemplates::body( $name, 'body' );

			if ( $subject === $file_subject && $body === $file_body ) {
				\FreeFormCertificate\Core\EmailTemplates::clear_global( $name );
			} else {
				\FreeFormCertificate\Core\EmailTemplates::save_global(
					$name,
					array(
						'subject' => $subject,
						'body'    => $body,
					)
				);
			}
		}

		return true;
	}

	/**
	 * Render the global email-body hub (#964). Hidden entirely unless the user
	 * holds `ffc_manage_email_templates`. The markup lives in a partial (outside
	 * the coverage scope); this method is the thin cap gate + include.
	 *
	 * @return void
	 */
	public function render_email_body_hub(): void {
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_email_templates' ) ) {
			return;
		}
		$ffc_email_hub_catalog = self::email_body_hub_catalog();
		$ffc_email_hub_groups  = self::email_hub_groups();
		require FFC_PLUGIN_DIR . 'templates/admin/settings/email-body-hub.php';
	}

	/**
	 * Feature grouping for the hub's email selector (#976 B2): an ordered map of
	 * group label => the catalogued template keys in that group. Drives the
	 * `<optgroup>`s of the "select an email" picker and the render order of the
	 * per-email editors (only the selected one is shown, TinyMCE on demand).
	 *
	 * @return array<string, array<int, string>>
	 */
	private static function email_hub_groups(): array {
		return array(
			__( 'Certificates', 'ffcertificate' )       => array( 'certificate-user', 'certificate-complete', 'quiz-graded-passed', 'quiz-graded-not-passed' ),
			__( 'Personal Calendars', 'ffcertificate' ) => array(
				'selfscheduling-confirmation',
				'appointment-approval',
				'appointment-cancellation',
				'appointment-reminder',
				'appointment-promoted',
				'appointment-waitlisted',
				'calendar-deleted-cancellation',
			),
			__( 'Recruitment', 'ffcertificate' )        => array( 'recruitment-convocation', 'recruitment-cancellation' ),
			__( 'Reregistration', 'ffcertificate' )     => array(
				'reregistration-invitation',
				'reregistration-reminder',
				'reregistration-confirmation',
				'reregistration-approved',
				'reregistration-rejected',
				'reregistration-returned',
			),
			__( 'Audience Calendars', 'ffcertificate' ) => array( 'audience-booking', 'audience-cancellation', 'audience-admin-cancellation', 'audience-change', 'audience-post-event-invite', 'audience-operator-access', 'presence-device-replaced', 'audience-groups-review' ),
			__( 'Account access', 'ffcertificate' )     => array( 'access-granted' ),
			__( 'Date Messages', 'ffcertificate' )      => array( 'date-message-birthday', 'date-message-announcement' ),
		);
	}

	/**
	 * The read-only "All plugin emails" directory (#951/#963), rendered below the
	 * hub editors on this tab. A discoverability index — every row is display-only
	 * and deep-links to where the email is configured. Each group is gated by its
	 * feature's view cap; the panel is suppressed when the user can reach none.
	 *
	 * @return void
	 */
	public function render_email_index(): void {
		$groups = array_filter(
			self::email_index_groups(),
			static fn( array $g ): bool => \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( $g['cap'] )
		);

		if ( empty( $groups ) ) {
			return;
		}

		$open_label = __( 'Open', 'ffcertificate' );
		?>
		<h2 class="ffc-icon-list"><?php esc_html_e( 'All plugin emails', 'ffcertificate' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Every email the plugin can send, and where each one is configured. They all share the Email Model (its own tab); the ones marked "Editable text (global)" have their wording edited in the box above on this tab, and the rest ship a fixed default body you can only turn on or off.', 'ffcertificate' ); ?>
		</p>
		<table class="widefat striped ffc-email-index">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Email', 'ffcertificate' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Personalisation', 'ffcertificate' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Where', 'ffcertificate' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $groups as $group ) : ?>
					<tr>
						<th colspan="3" scope="rowgroup" class="ffc-email-index-group">
							<strong><?php echo esc_html( $group['title'] ); ?></strong>
						</th>
					</tr>
					<?php foreach ( $group['rows'] as $row ) : ?>
						<tr>
							<td>
								<strong><?php echo esc_html( $row['label'] ); ?></strong><br>
								<span class="description"><?php echo esc_html( $row['purpose'] ); ?></span>
							</td>
							<td><?php echo esc_html( self::email_type_label( $row['type'] ) ); ?></td>
							<?php $ffc_row_url = isset( $row['url'] ) ? $row['url'] : $group['url']; ?>
							<td>
								<?php
								\FreeFormCertificate\Core\AdminUI::render_button(
									array(
										'label'    => $open_label,
										'category' => 'neutral',
										'icon'     => 'panel-open',
										'href'     => (string) $ffc_row_url,
									)
								);
								?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Directory data. `global` rows deep-link to this Email texts hub; the Email
	 * Model row links to its own tab; the rest deep-link to their feature screen.
	 *
	 * @return array<int, array{cap:string, title:string, url:string, rows:array<int, array{label:string, purpose:string, type:string, url?:string}>}>
	 */
	private static function email_index_groups(): array {
		$hub_url   = admin_url( 'admin.php?page=ffc-settings&tab=email_texts' );
		$model_url = admin_url( 'admin.php?page=ffc-settings&tab=email_model' );
		return array(
			array(
				'cap'   => 'ffc_view_settings',
				'title' => __( 'Shared', 'ffcertificate' ),
				'url'   => $model_url,
				'rows'  => array(
					array(
						'label'   => __( 'Email Model (shared header/footer)', 'ffcertificate' ),
						'purpose' => __( 'The chrome wrapped around every plugin email — colours, logo, footer.', 'ffcertificate' ),
						'type'    => 'editable',
					),
				),
			),
			array(
				'cap'   => 'ffc_view_forms',
				'title' => __( 'Certificates & forms', 'ffcertificate' ),
				'url'   => admin_url( 'edit.php?post_type=ffc_form' ),
				'rows'  => array(
					array(
						'label'   => __( 'Certificate email to the user', 'ffcertificate' ),
						'purpose' => __( 'Sent to the person after they submit a form — global text in the hub above, with an optional per-form custom version.', 'ffcertificate' ),
						'type'    => 'global',
						'url'     => $hub_url,
					),
					array(
						'label'   => __( 'Quiz grading result', 'ffcertificate' ),
						'purpose' => __( 'Sent to the person when their open answers are graded — one text for a pass, with the document link, and one for a result below the passing score; global text in the hub above.', 'ffcertificate' ),
						'type'    => 'global',
						'url'     => $hub_url,
					),
					array(
						'label'   => __( 'New-submission admin notification', 'ffcertificate' ),
						'purpose' => __( 'Alerts the admin of a new submission — on/off per form; fixed body.', 'ffcertificate' ),
						'type'    => 'toggle',
					),
				),
			),
			array(
				'cap'   => 'ffc_view_calendars',
				'title' => __( 'Personal Calendars', 'ffcertificate' ),
				'url'   => admin_url( 'edit.php?post_type=ffc_self_scheduling' ),
				'rows'  => array(
					array(
						'label'   => __( 'Appointment confirmation', 'ffcertificate' ),
						'purpose' => __( 'Confirms a booking to the user — default text (incl. receipt/cancel buttons) edited globally in the hub above; a calendar may still set its own.', 'ffcertificate' ),
						'type'    => 'global',
						'url'     => $hub_url,
					),
					array(
						'label'   => __( 'Approval, cancellation & reminder', 'ffcertificate' ),
						'purpose' => __( 'Booking lifecycle emails to the user — text edited globally in the hub above.', 'ffcertificate' ),
						'type'    => 'global',
						'url'     => $hub_url,
					),
					array(
						'label'   => __( 'Waitlist & promotion notices', 'ffcertificate' ),
						'purpose' => __( 'Sent automatically when a full slot queues or frees up — text edited globally in the hub above.', 'ffcertificate' ),
						'type'    => 'global',
						'url'     => $hub_url,
					),
					array(
						'label'   => __( 'Calendar-deletion cancellation', 'ffcertificate' ),
						'purpose' => __( 'Notifies booked users when an admin deletes a calendar — text edited globally in the hub above.', 'ffcertificate' ),
						'type'    => 'global',
						'url'     => $hub_url,
					),
					array(
						'label'   => __( 'New-appointment admin notification', 'ffcertificate' ),
						'purpose' => __( 'Alerts the admin of a new booking; fixed body.', 'ffcertificate' ),
						'type'    => 'system',
					),
				),
			),
			array(
				'cap'   => 'ffc_view_reregistration',
				'title' => __( 'Reregistration', 'ffcertificate' ),
				'url'   => admin_url( 'admin.php?page=ffc-reregistration' ),
				'rows'  => array(
					array(
						'label'   => __( 'Invitation, reminder & confirmation', 'ffcertificate' ),
						'purpose' => __( 'Campaign lifecycle emails — text edited globally in the hub above; each still on/off per campaign.', 'ffcertificate' ),
						'type'    => 'global',
						'url'     => $hub_url,
					),
				),
			),
			array(
				'cap'   => 'ffc_view_recruitment_settings',
				'title' => __( 'Recruitment', 'ffcertificate' ),
				'url'   => admin_url( 'admin.php?page=ffc-recruitment&tab=settings' ),
				'rows'  => array(
					array(
						'label'   => __( 'Convocation email', 'ffcertificate' ),
						'purpose' => __( 'Sent when a candidate is called — subject/body edited globally in the hub above.', 'ffcertificate' ),
						'type'    => 'global',
						'url'     => $hub_url,
					),
				),
			),
			array(
				'cap'   => 'ffc_view_audiences',
				'title' => __( 'Audience Calendars', 'ffcertificate' ),
				'url'   => admin_url( 'admin.php?page=ffc-scheduling-calendars' ),
				'rows'  => array(
					array(
						'label'   => __( 'Booking & cancellation notices', 'ffcertificate' ),
						'purpose' => __( 'Audience booking lifecycle — default text edited globally in the hub above; a schedule may still set its own.', 'ffcertificate' ),
						'type'    => 'global',
						'url'     => $hub_url,
					),
					array(
						'label'   => __( 'Booking cancelled by an administrator', 'ffcertificate' ),
						'purpose' => __( 'Sent to the owner of a booking an override took the slot of — text edited globally in the hub above.', 'ffcertificate' ),
						'type'    => 'global',
						'url'     => $hub_url,
					),
					array(
						'label'   => __( 'Post-event form invitation', 'ffcertificate' ),
						'purpose' => __( 'Sent to each participant when a booking with a post-event form ends, and again on Resend — text edited globally in the hub above.', 'ffcertificate' ),
						'type'    => 'global',
						'url'     => $hub_url,
					),
				),
			),
			array(
				'cap'   => 'ffc_view_date_messages',
				'title' => __( 'Date Messages', 'ffcertificate' ),
				'url'   => admin_url( 'admin.php?page=ffc-date-messages' ),
				'rows'  => array(
					array(
						'label'   => __( 'Date message (such as a birthday)', 'ffcertificate' ),
						'purpose' => __( 'Sent to each person on a date in their profile — each rule carries its own subject and body; the hub above holds the text a new rule starts from.', 'ffcertificate' ),
						'type'    => 'editable',
					),
					array(
						'label'   => __( 'Manager digest', 'ffcertificate' ),
						'purpose' => __( 'Summary of a run sent to the managers a rule names, 24 hours after it starts; fixed body.', 'ffcertificate' ),
						'type'    => 'system',
					),
				),
			),
			array(
				'cap'   => 'ffc_view_settings',
				'title' => __( 'Account access', 'ffcertificate' ),
				'url'   => $hub_url,
				'rows'  => array(
					array(
						'label'   => __( 'Access granted to a user', 'ffcertificate' ),
						'purpose' => __( 'Tells a user they were granted plugin access — text edited globally in the hub above.', 'ffcertificate' ),
						'type'    => 'global',
						'url'     => $hub_url,
					),
				),
			),
		);
	}

	/**
	 * Label for a personalisation type.
	 *
	 * @param string $type One of global / editable / toggle / system.
	 * @return string
	 */
	private static function email_type_label( string $type ): string {
		if ( 'global' === $type ) {
			return __( 'Editable text (global)', 'ffcertificate' );
		}
		if ( 'editable' === $type ) {
			return __( 'Editable text', 'ffcertificate' );
		}
		if ( 'toggle' === $type ) {
			return __( 'On/off only', 'ffcertificate' );
		}
		return __( 'System default', 'ffcertificate' );
	}
}
