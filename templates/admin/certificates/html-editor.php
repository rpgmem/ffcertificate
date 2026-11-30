<?php
/**
 * Template: the body of an HTML certificate template, a receipt or a record:
 * its image tools, its visual-copy link, its HTML and its background.
 *
 * Moved verbatim from CertTemplateEditor::render_edit_metabox() (#3040), the
 * markup unchanged. The method prepares the values and includes this file,
 * so its locals and `self::` resolve in the method's scope.
 *
 * @var bool   $is_default      Whether it is a shipped default (read-only).
 * @var bool   $is_receipt      Whether it is an appointment receipt.
 * @var bool   $is_record       Whether it is a record.
 * @var string $html            The saved HTML.
 * @var string $bg_image        The background image URL.
 * @var int    $post_id         The template's id.
 * @var bool   $can_visual_copy Whether a visual copy can be made of it.
 * @var string $visual_copy_url The visual copy's address, or ''.
 * @var bool   $converted       Whether it was just converted from a visual template.
 *
 * @package FreeFormCertificate\Admin
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
		<?php
		// Image tools mirror the form editor's layout toolbar (same button ids →
		// same delegated handlers in ffc-admin-pdf.js). Rendered only for editable
		// templates: a shipped default's HTML and background can't be changed.
		if ( ! $is_default ) {
			?>
			<div class="ffc-action-group">
				<?php
				\FreeFormCertificate\Core\AdminUI::render_button(
					array(
						'label' => __( 'Background Image', 'ffcertificate' ),
						'icon'  => 'image',
						'id'    => 'ffc_btn_media_lib',
					)
				);
				\FreeFormCertificate\Core\AdminUI::render_button(
					array(
						'label'    => __( 'Insert Image', 'ffcertificate' ),
						'category' => 'create',
						'icon'     => 'image-plus',
						'id'       => 'ffc_btn_insert_image',
					)
				);
				?>
			</div>
			<?php
		}

		// A visual copy of this HTML certificate (#2587), defaults included:
		// the original is not touched.
		if ( $can_visual_copy ) {
			echo '<p class="ffc-visual-copy">';
			\FreeFormCertificate\Core\AdminUI::render_button(
				array(
					'label'    => __( 'Create visual version', 'ffcertificate' ),
					'icon'     => 'layout',
					'category' => 'create',
					'href'     => $visual_copy_url,
					// Measured in the browser when it can be (#2606); the
					// address is the server importer, for no JavaScript.
					'attrs'    => array( 'data-ffc-visual-measure' => (string) $post_id ),
				)
			);
			echo ' <span class="description">' . esc_html__( 'A new visual template read from this one; this template stays as it is.', 'ffcertificate' ) . '</span></p>';
		}

		// Just converted from a visual template (#2586).
		if ( $converted ) {
			\FreeFormCertificate\Core\AdminNotice::callout(
				'success',
				esc_html__( 'The template is now an HTML template. Its HTML is what the visual layout generated, so the forms that use it print the same document.', 'ffcertificate' ),
				array( 'classes' => array( 'inline' ) )
			);
		}

		// The fonts this template names that the site lacks (#2573): saved
		// HTML, so a font added in the editor is reported after the save.
		\FreeFormCertificate\Core\CertificateFonts::render_missing_notice( $html );
		?>
		<label class="ffc-block-label" for="ffc_template_html"><strong>
			<?php
			if ( $is_receipt ) {
				esc_html_e( 'Receipt HTML', 'ffcertificate' );
			} elseif ( $is_record ) {
				esc_html_e( 'Record HTML', 'ffcertificate' );
			} else {
				esc_html_e( 'Certificate HTML', 'ffcertificate' );
			}
			?>
		</strong></label>
		<div class="ffc-code-editor-wrapper">
			<textarea name="ffc_template_html" id="ffc_template_html" class="ffc-w100" rows="16" <?php wp_readonly( $is_default, true ); ?>><?php echo esc_textarea( $html ); ?></textarea>
		</div>
		<p class="description">
			<?php if ( $is_receipt ) : ?>
				<?php esc_html_e( 'Common tags:', 'ffcertificate' ); ?> <code>{{name}}</code>, <code>{{cpf_rf}}</code>, <code>{{calendar_title}}</code>, <code>{{session_name}}</code>, <code>{{session_label}}</code>, <code>{{appointment_date}}</code>, <code>{{appointment_time}}</code>, <code>{{appointment_time_range}}</code>, <code>{{validation_code}}</code>, <code>{{qr_code:size=140}}</code>, <code>{{validation_url}}</code>.
			<?php elseif ( $is_record ) : ?>
				<?php esc_html_e( 'Common tags:', 'ffcertificate' ); ?> <code>{{name}}</code>, <code>{{cpf_rf}}</code>, <code>{{custom_fields_section}}</code>, <code>{{termo_ciencia}}</code>, <code>{{submitted_at}}</code>.
			<?php else : ?>
				<?php echo \FreeFormCertificate\Core\AdminUI::get_required_tags_line(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built. ?>
			<?php endif; ?>
		</p>

		<div class="ffc-input-group ffc-mt-xl">
			<label class="ffc-block-label" for="ffc_template_bg_image"><strong><?php esc_html_e( 'Background Image URL:', 'ffcertificate' ); ?></strong></label>
			<input type="text" name="ffc_template_bg_image" id="ffc_template_bg_image" value="<?php echo esc_url( $bg_image ); ?>" class="ffc-w100" <?php wp_readonly( $is_default, true ); ?>>
			<?php // Filled in by `ffc-admin-pdf.js` when the "Background Image" button picks an image; empty until then. ?>
			<div id="ffc_bg_image_preview"></div>
		</div>
