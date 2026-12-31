<?php
/**
 * Template: Audience admin settings — Audience tab (manage links + visibility settings + badge color).
 * In-scope: $display_mode, $visibility_message, $scheduling_message,
 * $multiple_audiences_color, $max_self_join_groups, $self_join_note, $max_range_days,
 * $certificate_templates, $certificate_template,
 * $this->menu_slug.
 *
 * Extracted verbatim from the matching AudienceAdminSettings method
 * (rpgmem/ffcertificate coverage hygiene); markup byte-identical. The
 * renderer prepares the locals and includes this file (method locals,
 * $this, and self:: siblings resolve in the including method scope).
 *
 * @package FreeFormCertificate\Audience
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
		<div class="card">
			<h2 class="ffc-icon-users"><?php esc_html_e( 'Audience Scheduling Settings', 'ffcertificate' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Settings specific to the audience/group booking system.', 'ffcertificate' ); ?>
			</p>
			<table class="form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Manage', 'ffcertificate' ); ?></th>
						<td>
							<?php
							\FreeFormCertificate\Core\AdminUI::render_button(
								array(
									'label' => __( 'Audience Calendars', 'ffcertificate' ),
									'icon'  => 'calendar',
									'href'  => admin_url( 'admin.php?page=' . $this->menu_slug . '-calendars' ),
								)
							);
							\FreeFormCertificate\Core\AdminUI::render_button(
								array(
									'label' => __( 'Environments', 'ffcertificate' ),
									'icon'  => 'building',
									'href'  => \FreeFormCertificate\Audience\AudienceAdminEnvironment::view_url( $this->menu_slug ),
								)
							);
							\FreeFormCertificate\Core\AdminUI::render_button(
								array(
									'label' => __( 'Audiences', 'ffcertificate' ),
									'icon'  => 'users',
									'href'  => admin_url( 'admin.php?page=' . $this->menu_slug . '-audiences' ),
								)
							);
							?>
						</td>
					</tr>
				</tbody>
			</table>
		</div>

		<!-- Visibility Settings -->
		<form method="post" action="">
			<?php wp_nonce_field( 'ffc_aud_visibility_settings', 'ffc_aud_visibility_nonce' ); ?>
			<input type="hidden" name="ffc_action" value="save_aud_visibility_settings">

			<div class="card">
				<h2 class="ffc-icon-user-plus"><?php esc_html_e( 'Self-Join', 'ffcertificate' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Users join and leave the groups that allow self-join from the Audiences tab of their dashboard.', 'ffcertificate' ); ?>
				</p>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row">
								<label for="ffc_aud_max_self_join_groups"><?php esc_html_e( 'Groups per user', 'ffcertificate' ); ?></label>
							</th>
							<td>
								<input type="number" name="ffc_aud_max_self_join_groups" id="ffc_aud_max_self_join_groups" class="small-text" required
										min="<?php echo esc_attr( (string) \FreeFormCertificate\Audience\AudienceSelfJoinLimit::MIN ); ?>"
										max="<?php echo esc_attr( (string) \FreeFormCertificate\Audience\AudienceSelfJoinLimit::MAX ); ?>"
										value="<?php echo esc_attr( (string) $max_self_join_groups ); ?>">
								<p class="description">
									<?php
									echo esc_html(
										sprintf(
											/* translators: 1: lowest accepted value, 2: highest accepted value */
											__( 'How many self-join groups one user may belong to at once, from %1$d to %2$d. A user at the limit leaves a group before joining another. Every membership in a group that allows self-join counts, however it was added. Saved with the Save Settings button below.', 'ffcertificate' ),
											\FreeFormCertificate\Audience\AudienceSelfJoinLimit::MIN,
											\FreeFormCertificate\Audience\AudienceSelfJoinLimit::MAX
										)
									);
									?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="ffc_aud_self_join_note"><?php esc_html_e( 'Text for users', 'ffcertificate' ); ?></label>
							</th>
							<td>
								<textarea name="ffc_aud_self_join_note" id="ffc_aud_self_join_note" rows="3" class="large-text"><?php echo esc_textarea( is_string( $self_join_note ) ? $self_join_note : '' ); ?></textarea>
								<p class="description">
									<?php esc_html_e( 'Shown under "Join Groups" on the Profile tab of the dashboard, below the line that states the limit: for example, what the groups are for or whom to ask. Basic HTML is allowed (links, bold, lists). Empty shows nothing.', 'ffcertificate' ); ?>
								</p>
							</td>
						</tr>
					</tbody>
				</table>
			</div>

			<div class="card">
				<h2 class="ffc-icon-calendar"><?php esc_html_e( 'Bookings over several days', 'ffcertificate' ); ?></h2>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row">
								<label for="ffc_aud_max_range_days"><?php esc_html_e( 'Longest range', 'ffcertificate' ); ?></label>
							</th>
							<td>
								<input type="number" name="ffc_aud_max_range_days" id="ffc_aud_max_range_days" class="small-text" required
										min="1"
										max="<?php echo esc_attr( (string) \FreeFormCertificate\Audience\AudienceBookingRules::MAX_RANGE_LIMIT ); ?>"
										value="<?php echo esc_attr( (string) $max_range_days ); ?>">
								<p class="description">
									<?php
									echo esc_html(
										sprintf(
											/* translators: 1: highest accepted value, 2: default value */
											__( 'The most consecutive days one booking may cover, from 1 to %1$d (default %2$d). The conflict check and the booking both refuse a longer range, naming the limit. Saved with the Save Settings button below.', 'ffcertificate' ),
											\FreeFormCertificate\Audience\AudienceBookingRules::MAX_RANGE_LIMIT,
											\FreeFormCertificate\Audience\AudienceBookingRules::DEFAULT_MAX_RANGE_DAYS
										)
									);
									?>
								</p>
							</td>
						</tr>
					</tbody>
				</table>
			</div>

			<div class="card">
				<h2 class="ffc-icon-scroll"><?php esc_html_e( 'Attendance certificate', 'ffcertificate' ); ?></h2>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row">
								<label for="ffc_aud_certificate_template"><?php esc_html_e( 'Template for new calendars', 'ffcertificate' ); ?></label>
							</th>
							<td>
								<select name="ffc_aud_certificate_template" id="ffc_aud_certificate_template">
									<option value="0"><?php esc_html_e( '— None —', 'ffcertificate' ); ?></option>
									<?php foreach ( $certificate_templates as $ffc_template_id => $ffc_template_title ) : ?>
										<option value="<?php echo esc_attr( (string) $ffc_template_id ); ?>" <?php selected( $certificate_template, $ffc_template_id ); ?>><?php echo esc_html( $ffc_template_title ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="description">
									<?php esc_html_e( 'A calendar created from now on gets a certificate form made from this template, set as its post-event form. Calendars that already exist keep theirs; each can make one on its Post-event form tab, and a calendar\'s template is changed on its form\'s Layout tab. Saved with the Save Settings button below.', 'ffcertificate' ); ?>
								</p>
							</td>
						</tr>
					</tbody>
				</table>
			</div>

			<div class="card">
				<h2 class="ffc-icon-eye"><?php esc_html_e( 'Visibility Settings', 'ffcertificate' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Configure how private audience calendars are displayed to non-logged-in visitors. Note: Scheduling is always restricted to authorized members.', 'ffcertificate' ); ?>
				</p>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row">
								<?php esc_html_e( 'Private Calendar Display', 'ffcertificate' ); ?>
							</th>
							<td>
								<?php
								\FreeFormCertificate\Core\AdminUI::render_steps(
									array(
										'name'         => 'ffc_aud_private_display_mode',
										'id'           => 'ffc_aud_private_display_mode',
										'value'        => (string) $display_mode,
										'default'      => 'show_message',
										'legend'       => __( 'Private Calendar Display', 'ffcertificate' ),
										'options'      => array(
											'show_title_message' => __( 'Title and message', 'ffcertificate' ),
											'show_message' => __( 'Message only', 'ffcertificate' ),
											'hide'         => __( 'Hidden', 'ffcertificate' ),
										),
										'descriptions' => array(
											'show_title_message' => __( 'Show calendar title + message', 'ffcertificate' ),
											'show_message' => __( 'Show message', 'ffcertificate' ),
											'hide'         => __( 'Hide completely', 'ffcertificate' ),
										),
									)
								);
								?>
								<p class="description"><?php esc_html_e( 'What to show when a private calendar is accessed by a non-logged-in user.', 'ffcertificate' ); ?></p>
							</td>
						</tr>
						<tr class="ffc-aud-message-row" <?php echo 'hide' === $display_mode ? 'style="display:none;"' : ''; ?>>
							<th scope="row">
								<label for="ffc_aud_visibility_message"><?php esc_html_e( 'Visibility Message', 'ffcertificate' ); ?></label>
							</th>
							<td>
								<textarea name="ffc_aud_visibility_message" id="ffc_aud_visibility_message" rows="3" class="large-text"><?php echo esc_textarea( $visibility_message ); ?></textarea>
								<p class="description">
									<?php esc_html_e( 'Shown when the calendar is private and user is not logged in. Use %login_url% for the login link.', 'ffcertificate' ); ?>
								</p>
							</td>
						</tr>
						<tr class="ffc-aud-message-row" <?php echo 'hide' === $display_mode ? 'style="display:none;"' : ''; ?>>
							<th scope="row">
								<label for="ffc_aud_scheduling_message"><?php esc_html_e( 'Scheduling Message', 'ffcertificate' ); ?></label>
							</th>
							<td>
								<textarea name="ffc_aud_scheduling_message" id="ffc_aud_scheduling_message" rows="3" class="large-text"><?php echo esc_textarea( $scheduling_message ); ?></textarea>
								<p class="description">
									<?php esc_html_e( 'Shown when the calendar is public but user is not logged in and tries to book. Use %login_url% for the login link.', 'ffcertificate' ); ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="ffc_aud_multiple_audiences_color"><?php esc_html_e( '"Multiple Audiences" Badge Color', 'ffcertificate' ); ?></label>
							</th>
							<td>
								<input type="color" name="ffc_aud_multiple_audiences_color" id="ffc_aud_multiple_audiences_color" class="ffc-aud-badge-color"
										value="<?php echo esc_attr( $multiple_audiences_color ? $multiple_audiences_color : '#666666' ); ?>">
								<span class="ffc-color-value"><?php echo esc_html( $multiple_audiences_color ? $multiple_audiences_color : '#666666' ); ?></span>
								<p class="description">
									<?php esc_html_e( 'Color for the "Multiple audiences" badge shown in the event list when an event has more than 2 audiences.', 'ffcertificate' ); ?>
								</p>
							</td>
						</tr>
					</tbody>
				</table>
				<?php \FreeFormCertificate\Core\AdminUI::render_save_button( __( 'Save Settings', 'ffcertificate' ), array( 'value' => __( 'Save Settings', 'ffcertificate' ) ) ); ?>
			</div>
		</form>
