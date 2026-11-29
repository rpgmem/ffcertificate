<?php
/**
 * Template: the layout JSON and the background of a visual template.
 *
 * Moved verbatim from CertTemplateEditor::render_visual_layout_field()
 * (#3040), the markup unchanged. The method prepares the values and includes
 * this file, so its locals and `self::` resolve in the method's scope.
 *
 * @var bool   $is_default Whether it is a shipped default (read-only).
 * @var string $json       The layout, as JSON.
 * @var string $bg_image   The background image URL.
 *
 * @package FreeFormCertificate\Admin
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
		<details class="ffc-ve-json">
			<summary><?php esc_html_e( 'Visual layout (JSON)', 'ffcertificate' ); ?></summary>
			<label class="screen-reader-text" for="ffc_template_layout"><?php esc_html_e( 'Visual layout (JSON)', 'ffcertificate' ); ?></label>
			<textarea name="ffc_template_layout" id="ffc_template_layout" class="ffc-w100 code" rows="20" spellcheck="false" <?php wp_readonly( $is_default, true ); ?>><?php echo esc_textarea( $json ); ?></textarea>
			<p class="description">
				<?php esc_html_e( 'The page as a list of positioned elements, in page pixels (1123 × 794 landscape, 794 × 1123 portrait); the editor above keeps it current. Saving checks the layout and generates the certificate HTML from it. The format is described under Settings → Documentation → Document Templates.', 'ffcertificate' ); ?>
			</p>
		</details>
		<div class="ffc-input-group ffc-mt-xl">
			<label class="ffc-block-label" for="ffc_template_bg_image"><strong><?php esc_html_e( 'Background Image URL:', 'ffcertificate' ); ?></strong></label>
			<input type="text" name="ffc_template_bg_image" id="ffc_template_bg_image" value="<?php echo esc_url( $bg_image ); ?>" class="ffc-w100" <?php wp_readonly( $is_default, true ); ?>>
			<div id="ffc_bg_image_preview"></div>
		</div>
