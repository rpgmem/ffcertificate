<?php
/**
 * Certificate Template Editor
 *
 * The edit screen of a certificate template (#3032 moved it out of
 * `CertTemplateAdminScreen`): the body and properties boxes, the visual layout
 * canvas, their assets, and the save of both. The screen registers the hooks
 * and keeps the preview, which the editor reaches through it.
 *
 * @package FreeFormCertificate\Admin
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Admin;

use FreeFormCertificate\Core\RequestInput;
use FreeFormCertificate\Core\AdminUI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Draws and saves the certificate template edit screen.
 */
class CertTemplateEditor {

	/**
	 * Nonce action for the edit-screen metabox save.
	 */
	private const SAVE_NONCE = 'ffc_save_cert_template';

	/**
	 * Script handle for the edit-screen admin behaviours (title lock + toggle
	 * autosave).
	 */
	private const EDIT_HANDLE = 'ffc-cert-template-admin';

	/**
	 * System font stacks the properties panel offers beside the installed
	 * families (#2586): each opens with a family every device has.
	 */
	private const SYSTEM_STACKS = array(
		'Arial, Helvetica, sans-serif',
		'Georgia, serif',
		'"Times New Roman", Times, serif',
		'Verdana, sans-serif',
		'"Trebuchet MS", sans-serif',
		'"Courier New", Courier, monospace',
	);

	/**
	 * Enqueue the shared CodeMirror HTML editor on the template edit screen.
	 *
	 * Mirrors what the form editor does for its layout box, so the two HTML
	 * editors are visually identical. Shipped defaults get a read-only editor,
	 * matching the server-rendered `readonly` textarea (#865 decision #11).
	 *
	 * @return void
	 */
	public function enqueue_edit_assets(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen || 'post' !== $screen->base || CertTemplateCpt::POST_TYPE !== $screen->post_type ) {
			return;
		}

		CertTemplateAdminScreen::enqueue_theme();

		$post_id    = RequestInput::get_get_int( 'post' );
		$is_default = $post_id > 0 && CertTemplateReader::is_default( $post_id );

		// A visual template edits its layout on the page canvas (#2585), not HTML (#2584).
		if ( \FreeFormCertificate\Core\VisualLayout::is_visual( $post_id ) ) {
			if ( $is_default ) {
				// The read-only page frame (#2628).
				self::enqueue_visual_editor_style();
			} else {
				// The preview is captured the way the form editor's is (#2586).
				\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-layout-preview' );
				self::enqueue_visual_editor( $post_id );
			}
		} else {
			AdminAssetsManager::enqueue_code_editor_for( 'ffc_template_html', $is_default );
			// Its visual copy is measured on this page (#2606).
			if ( $post_id > 0 && CertTemplateVisualCopy::can_have_visual_copy( $post_id ) ) {
				CertTemplateAdminScreen::enqueue_visual_measure();
			}
		}

		// Editable templates get the same Background Image + Insert Image tools as
		// the form-editor layout box (the buttons render only for non-defaults).
		if ( ! $is_default ) {
			AdminAssetsManager::enqueue_image_tools();
		}

		// Edit-screen behaviours: lock the title on defaults + autosave the
		// visibility toggle (so the removed Publish box isn't needed for it).
		$suffix = \FreeFormCertificate\Core\AssetHelper::asset_suffix();
		wp_enqueue_script(
			self::EDIT_HANDLE,
			FFC_PLUGIN_URL . "assets/js/ffc-cert-template-admin{$suffix}.js",
			array( 'jquery', 'ffc-core' ),
			FFC_VERSION,
			true
		);
		wp_localize_script(
			self::EDIT_HANDLE,
			'ffcCertTemplateAdmin',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'toggleAction' => CertTemplateAdminScreen::AJAX_TOGGLE_ACTION,
				'nonce'        => wp_create_nonce( CertTemplateAdminScreen::AJAX_TOGGLE_ACTION ),
				'postId'       => $post_id,
				'isDefault'    => $is_default,
				'savingText'   => __( 'Saving…', 'ffcertificate' ),
				'savedText'    => __( 'Saved', 'ffcertificate' ),
				'errorText'    => __( 'Save failed', 'ffcertificate' ),
			)
		);
	}

	/**
	 * The page canvas of a visual template (#2585), with its labels.
	 *
	 * @param int $post_id Template post id, for the preview (#2586).
	 * @return void
	 */
	private static function enqueue_visual_editor( int $post_id ): void {
		$suffix = \FreeFormCertificate\Core\AssetHelper::asset_suffix();
		self::enqueue_visual_editor_style();
		wp_enqueue_script(
			'ffc-visual-editor',
			FFC_PLUGIN_URL . "assets/js/ffc-visual-editor{$suffix}.js",
			array( 'ffc-core', 'ffc-layout-preview' ),
			FFC_VERSION,
			true
		);
		wp_localize_script(
			'ffc-visual-editor',
			'ffcVisualEditor',
			array(
				// Images shipped with the plugin are drawn from here (#2606).
				'pluginUrl'      => FFC_PLUGIN_URL,
				'newText'        => __( 'Text', 'ffcertificate' ),
				'image'          => __( 'Image', 'ffcertificate' ),
				'signature'      => __( 'Signature', 'ffcertificate' ),
				'qr'             => __( 'QR code', 'ffcertificate' ),
				'html'           => __( 'HTML block', 'ffcertificate' ),
				'background'     => __( 'Background (page colour and image)', 'ffcertificate' ),
				'moveUp'         => __( 'Bring forward', 'ffcertificate' ),
				'moveDown'       => __( 'Send backward', 'ffcertificate' ),
				'lock'           => __( 'Lock', 'ffcertificate' ),
				'unlock'         => __( 'Unlock', 'ffcertificate' ),
				'discard'        => __( 'Discard changes', 'ffcertificate' ),
				'discardTitle'   => __( 'Discard changes?', 'ffcertificate' ),
				'discardMessage' => __( 'The page goes back to the last save; Undo brings back what changed since.', 'ffcertificate' ),
				'undone'         => __( 'Undone', 'ffcertificate' ),
				'redone'         => __( 'Redone', 'ffcertificate' ),
				/* translators: %d: number of elements */
				'copied'         => __( '%d copied', 'ffcertificate' ),
				/* translators: %d: number of elements */
				'pasted'         => __( '%d added', 'ffcertificate' ),
				/* translators: %s: an element's name, such as "Text: Certificate" */
				'selectedOne'    => __( '%s selected', 'ffcertificate' ),
				/* translators: %d: number of elements */
				'selectedMany'   => __( '%d elements selected', 'ffcertificate' ),
				'selectedNone'   => __( 'Nothing selected', 'ffcertificate' ),
				'oneAtATime'     => __( 'Select one to change its properties.', 'ffcertificate' ),
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'previewAction'  => CertTemplateAdminScreen::PREVIEW_LAYOUT_ACTION,
				'previewNonce'   => wp_create_nonce( CertTemplateAdminScreen::PREVIEW_LAYOUT_ACTION ),
				'postId'         => $post_id,
				// The canvas draws the page colour under the background (#2612).
				'bgColor'        => $post_id > 0 ? (string) sanitize_hex_color( CertTemplateReader::get_bg_color( $post_id ) ) : '',
				// Which QR modes the selected QR box prints readably (#2639).
				'qrFit'          => CertTemplateAdminScreen::qr_fit(),
				'previewLoading' => __( 'Drawing the page…', 'ffcertificate' ),
				'previewError'   => __( 'The preview could not be drawn.', 'ffcertificate' ),
				/* translators: %s: comma-separated tags, such as {{auth_code}} */
				'missingTags'    => __( 'Settings → Certificates requires %s, and the layout does not carry it yet.', 'ffcertificate' ),
				/* translators: %s: comma-separated font names */
				'missingFonts'   => __( 'Not installed on this site: %s. The preview and the PDF draw the next font of each list.', 'ffcertificate' ),
				/* translators: %s: the font that prints instead */
				'fontFallback'   => __( 'Not installed on this site: the text prints in %s until it is.', 'ffcertificate' ),
				'fontDefault'    => __( 'the device’s default font', 'ffcertificate' ),
				'knownFonts'     => \FreeFormCertificate\Core\CertificateFonts::available_names(),
				'chooseImage'    => __( 'Choose image', 'ffcertificate' ),
				'useImage'       => __( 'Use this image', 'ffcertificate' ),
				/* translators: %d: Media Library attachment id */
				'imageChosen'    => __( 'Image #%d', 'ffcertificate' ),
				'noImage'        => __( 'No image chosen yet.', 'ffcertificate' ),
				'types'          => array(
					'text'  => __( 'Text', 'ffcertificate' ),
					'field' => __( 'Data field', 'ffcertificate' ),
					'image' => __( 'Image', 'ffcertificate' ),
					'qr'    => __( 'QR code', 'ffcertificate' ),
					'frame' => __( 'Frame', 'ffcertificate' ),
					'html'  => __( 'HTML block', 'ffcertificate' ),
				),
			)
		);
	}

	/**
	 * The visual editor's stylesheet, which also styles a default's read-only
	 * page (#2628).
	 *
	 * @return void
	 */
	private static function enqueue_visual_editor_style(): void {
		$suffix = \FreeFormCertificate\Core\AssetHelper::asset_suffix();
		wp_enqueue_style(
			'ffc-visual-editor',
			FFC_PLUGIN_URL . "assets/css/ffc-visual-editor{$suffix}.css",
			array( 'ffc-common' ),
			FFC_VERSION
		);
	}

	/**
	 * Render the HTML editor + visibility checkbox.
	 *
	 * @param \WP_Post $post Current template post.
	 * @return void
	 */
	public function render_edit_metabox( \WP_Post $post ): void {
		$html       = (string) get_post_meta( $post->ID, CertTemplateCpt::META_HTML, true );
		$bg_image   = (string) get_post_meta( $post->ID, CertTemplateCpt::META_BG_IMAGE, true );
		$is_default = CertTemplateReader::is_default( (int) $post->ID );
		$kind       = CertTemplateReader::get_kind( (int) $post->ID );
		$is_receipt = CertTemplateCpt::KIND_APPOINTMENT_RECEIPT === $kind;
		$is_record  = CertTemplateCpt::KIND_RECORD === $kind;

		wp_nonce_field( self::SAVE_NONCE, 'ffc_cert_template_nonce' );

		// "Add New" kind preset (#951): a feature's "+ New template" link opens
		// this screen with `?ffc_kind=<kind>`; carry it in a hidden field on the
		// new auto-draft so save_edit_metabox() can stamp META_KIND (a plain
		// "Add New" otherwise defaults to certificate). Only for new posts, so an
		// ordinary edit never resubmits — and re-types — an existing kind.
		$requested_kind = RequestInput::get_get_key( 'ffc_kind' );
		if ( 'auto-draft' === $post->post_status && CertTemplateCpt::is_valid_kind( $requested_kind ) ) {
			echo '<input type="hidden" name="ffc_template_kind" value="' . esc_attr( $requested_kind ) . '">';
		}

		if ( $is_default ) {
			echo '<p class="description">' .
				esc_html__( 'This is a shipped default template — its HTML is read-only. Duplicate it to create an editable copy; you can still show/hide it in Template options.', 'ffcertificate' ) .
				'</p>';
		}

		// Visual templates (#2584): certificates only. A new certificate
		// template chooses its editor; an existing one keeps the one it has.
		$is_certificate = ! $is_receipt && ! $is_record;
		if ( $is_certificate && ! $is_default && 'auto-draft' === $post->post_status && '' === $requested_kind ) {
			AdminUI::render_segmented(
				array(
					'name'         => 'ffc_template_editor',
					'legend'       => __( 'Editor', 'ffcertificate' ),
					'options'      => array(
						\FreeFormCertificate\Core\VisualLayout::EDITOR_HTML   => __( 'HTML', 'ffcertificate' ),
						\FreeFormCertificate\Core\VisualLayout::EDITOR_VISUAL => __( 'Visual', 'ffcertificate' ),
					),
					'value'        => \FreeFormCertificate\Core\VisualLayout::EDITOR_HTML,
					'descriptions' => array(
						\FreeFormCertificate\Core\VisualLayout::EDITOR_HTML   => __( 'Write the certificate as HTML.', 'ffcertificate' ),
						\FreeFormCertificate\Core\VisualLayout::EDITOR_VISUAL => __( 'Place elements on the page; the HTML is generated from the layout. Save to start editing it.', 'ffcertificate' ),
					),
				)
			);
		}
		if ( $is_certificate && \FreeFormCertificate\Core\VisualLayout::is_visual( (int) $post->ID ) ) {
			$this->render_visual_layout_field( $post, $is_default, $bg_image );
			return;
		}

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
		if ( 'auto-draft' !== $post->post_status && CertTemplateVisualCopy::can_have_visual_copy( (int) $post->ID ) ) {
			echo '<p class="ffc-visual-copy">';
			AdminUI::render_button(
				array(
					'label'    => __( 'Create visual version', 'ffcertificate' ),
					'icon'     => 'layout',
					'category' => 'create',
					'href'     => CertTemplateVisualCopy::visual_copy_url( (int) $post->ID ),
					// Measured in the browser when it can be (#2606); the
					// address is the server importer, for no JavaScript.
					'attrs'    => array( 'data-ffc-visual-measure' => (string) (int) $post->ID ),
				)
			);
			echo ' <span class="description">' . esc_html__( 'A new visual template read from this one; this template stays as it is.', 'ffcertificate' ) . '</span></p>';
		}

		// Just converted from a visual template (#2586).
		if ( '1' === RequestInput::get_get_key( 'ffc_converted' ) ) {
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
		<?php
	}

	/**
	 * The tags the properties panel offers for a data field or a text: the
	 * required ones first, then the common certificate tags.
	 *
	 * @return list<string>
	 */
	public static function layout_tokens(): array {
		$common = array(
			'{{name}}',
			'{{cpf_rf}}',
			'{{email}}',
			'{{auth_code}}',
			'{{form_title}}',
			'{{submission_date}}',
			'{{schedule}}',
			'{{schedule:date}}',
			'{{schedule:dates}}',
			'{{validation_url}}',
			'{{signer:name}}',
			'{{signer:role}}',
			'{{signer:rf}}',
			'{{signer2:name}}',
			'{{signer2:role}}',
			'{{signer2:rf}}',
			'{{signer3:name}}',
			'{{signer3:role}}',
			'{{signer3:rf}}',
		);
		return array_values( array_unique( array_merge( \FreeFormCertificate\Core\SettingsReader::required_certificate_tags(), $common ) ) );
	}

	/**
	 * The font choices: the page default, the installed Font Library
	 * families, then the system stacks; value => label.
	 *
	 * @return array<string, string>
	 */
	public static function font_choices(): array {
		$choices = array( '' => __( 'Page default', 'ffcertificate' ) );
		foreach ( \FreeFormCertificate\Core\CertificateFonts::installed() as $family ) {
			$choices[ $family['css'] ] = $family['name'];
		}
		foreach ( self::SYSTEM_STACKS as $stack ) {
			if ( ! isset( $choices[ $stack ] ) ) {
				$choices[ $stack ] = trim( explode( ',', $stack )[0], '" ' );
			}
		}
		return $choices;
	}

	/**
	 * The visual editor's properties panel (#2586). One set of controls per
	 * element type; `ffc-visual-editor.js` shows the set of the selected
	 * element and writes every change into the layout. The controls carry no
	 * name, so the form posts only the layout JSON.
	 *
	 * @return void
	 */
	public function render_properties_metabox(): void {
		$selects = array(
			'font_weight'    => array(
				'100' => __( 'Thin (100)', 'ffcertificate' ),
				'300' => __( 'Light (300)', 'ffcertificate' ),
				'400' => __( 'Regular (400)', 'ffcertificate' ),
				'500' => __( 'Medium (500)', 'ffcertificate' ),
				'600' => __( 'Semibold (600)', 'ffcertificate' ),
				'700' => __( 'Bold (700)', 'ffcertificate' ),
				'900' => __( 'Black (900)', 'ffcertificate' ),
			),
			'font_style'     => array(
				'normal' => __( 'Normal', 'ffcertificate' ),
				'italic' => __( 'Italic', 'ffcertificate' ),
			),
			'align'          => array(
				'left'    => __( 'Left', 'ffcertificate' ),
				'center'  => __( 'Centre', 'ffcertificate' ),
				'right'   => __( 'Right', 'ffcertificate' ),
				'justify' => __( 'Justify', 'ffcertificate' ),
			),
			'text_transform' => array(
				'none'       => __( 'As typed', 'ffcertificate' ),
				'uppercase'  => __( 'UPPERCASE', 'ffcertificate' ),
				'lowercase'  => __( 'lowercase', 'ffcertificate' ),
				'capitalize' => __( 'Capitalised', 'ffcertificate' ),
			),
			'fit'            => array(
				'none' => __( 'Off: the text keeps its size', 'ffcertificate' ),
				'line' => __( 'Shrink to one line', 'ffcertificate' ),
				'box'  => __( 'Shrink to fit the box', 'ffcertificate' ),
			),
			'image_fit'      => array(
				'contain' => __( 'Contain: the whole image shows', 'ffcertificate' ),
				'cover'   => __( 'Cover: the image fills the box', 'ffcertificate' ),
			),
			'border_style'   => array(
				'solid'  => __( 'Solid', 'ffcertificate' ),
				'dashed' => __( 'Dashed', 'ffcertificate' ),
				'dotted' => __( 'Dotted', 'ffcertificate' ),
				'double' => __( 'Double', 'ffcertificate' ),
			),
		);
		?>
		<div class="ffc-ve-props" data-ffc-ve-properties>
			<p class="description" data-ffc-ve-props-empty><?php esc_html_e( 'Select an element on the page, or in the Layers list, to change it here.', 'ffcertificate' ); ?></p>
			<div data-ffc-ve-props-form hidden>
				<p class="ffc-ve-props-title" data-ffc-ve-props-title></p>

				<fieldset class="ffc-ve-props-group">
					<legend><?php esc_html_e( 'Position and size (page pixels)', 'ffcertificate' ); ?></legend>
					<div class="ffc-ve-props-grid">
						<?php
						self::number_control( 'x', __( 'Left', 'ffcertificate' ), -2000, 2000, 1 );
						self::number_control( 'y', __( 'Top', 'ffcertificate' ), -2000, 2000, 1 );
						self::number_control( 'w', __( 'Width', 'ffcertificate' ), 1, 2000, 1 );
						self::number_control( 'h', __( 'Height', 'ffcertificate' ), 1, 2000, 1 );
						self::number_control( 'rotation', __( 'Rotation (degrees)', 'ffcertificate' ), -360, 360, 1 );
						?>
					</div>
				</fieldset>

				<fieldset class="ffc-ve-props-group" data-ffc-ve-for="text">
					<legend><?php esc_html_e( 'Text', 'ffcertificate' ); ?></legend>
					<label for="ffc_ve_prop_text"><?php esc_html_e( 'Content', 'ffcertificate' ); ?></label>
					<textarea id="ffc_ve_prop_text" class="ffc-w100" rows="4" data-ffc-ve-prop="text"></textarea>
					<label for="ffc_ve_prop_insert_token"><?php esc_html_e( 'Insert a tag', 'ffcertificate' ); ?></label>
					<select id="ffc_ve_prop_insert_token" class="ffc-w100" data-ffc-ve-insert-token>
						<option value=""><?php esc_html_e( 'Choose a tag to insert…', 'ffcertificate' ); ?></option>
						<?php foreach ( self::layout_tokens() as $token ) : ?>
							<option value="<?php echo esc_attr( $token ); ?>"><?php echo esc_html( $token ); ?></option>
						<?php endforeach; ?>
					</select>
				</fieldset>

				<fieldset class="ffc-ve-props-group" data-ffc-ve-for="field">
					<legend><?php esc_html_e( 'Data field', 'ffcertificate' ); ?></legend>
					<label for="ffc_ve_prop_token"><?php esc_html_e( 'Tag', 'ffcertificate' ); ?></label>
					<input type="text" id="ffc_ve_prop_token" class="ffc-w100 code" list="ffc_ve_tokens" data-ffc-ve-prop="token">
					<datalist id="ffc_ve_tokens">
						<?php foreach ( self::layout_tokens() as $token ) : ?>
							<option value="<?php echo esc_attr( $token ); ?>"></option>
						<?php endforeach; ?>
					</datalist>
					<p class="description"><?php esc_html_e( 'One tag, such as {{name}}. The preview shows it with sample data.', 'ffcertificate' ); ?></p>
				</fieldset>

				<fieldset class="ffc-ve-props-group" data-ffc-ve-for="text field">
					<legend><?php esc_html_e( 'Font', 'ffcertificate' ); ?></legend>
					<label for="ffc_ve_prop_font_family"><?php esc_html_e( 'Family', 'ffcertificate' ); ?></label>
					<select id="ffc_ve_prop_font_family" class="ffc-w100" data-ffc-ve-prop="font_family">
						<?php foreach ( self::font_choices() as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description ffc-ve-font-missing" data-ffc-ve-font-missing hidden></p>
					<div class="ffc-ve-props-grid">
						<?php
						self::number_control( 'font_size', __( 'Size (px)', 'ffcertificate' ), 4, 300, 1 );
						self::select_control( 'font_weight', __( 'Weight', 'ffcertificate' ), $selects['font_weight'] );
						self::select_control( 'font_style', __( 'Style', 'ffcertificate' ), $selects['font_style'] );
						self::color_control( 'color', __( 'Colour', 'ffcertificate' ) );
						self::select_control( 'align', __( 'Alignment', 'ffcertificate' ), $selects['align'] );
						self::select_control( 'text_transform', __( 'Case', 'ffcertificate' ), $selects['text_transform'] );
						self::number_control( 'letter_spacing', __( 'Letter spacing (px)', 'ffcertificate' ), -20, 100, 0.1 );
						self::number_control( 'line_height', __( 'Line height', 'ffcertificate' ), 0.5, 5, 0.05 );
						?>
					</div>
					<?php self::select_control( 'fit', __( 'Fit', 'ffcertificate' ), $selects['fit'] ); ?>
					<p class="description"><?php esc_html_e( 'Shrinking keeps a long name inside its box; the preview applies it as the PDF does.', 'ffcertificate' ); ?></p>
				</fieldset>

				<fieldset class="ffc-ve-props-group" data-ffc-ve-for="image">
					<legend><?php esc_html_e( 'Image', 'ffcertificate' ); ?></legend>
					<label for="ffc_ve_prop_image_source"><?php esc_html_e( 'Source', 'ffcertificate' ); ?></label>
					<select id="ffc_ve_prop_image_source" class="ffc-w100" data-ffc-ve-image-source>
						<option value="media"><?php esc_html_e( 'An image from the Media Library', 'ffcertificate' ); ?></option>
						<option value="signature"><?php esc_html_e( 'Signer 1’s signature', 'ffcertificate' ); ?></option>
						<option value="signature2"><?php esc_html_e( 'Signer 2’s signature', 'ffcertificate' ); ?></option>
						<option value="signature3"><?php esc_html_e( 'Signer 3’s signature', 'ffcertificate' ); ?></option>
					</select>
					<p data-ffc-ve-image-media>
						<?php
						AdminUI::render_button(
							array(
								'label' => __( 'Choose image', 'ffcertificate' ),
								'icon'  => 'image',
								'attrs' => array( 'data-ffc-ve-choose-image' => '1' ),
							)
						);
						?>
						<span class="description" data-ffc-ve-image-name></span>
					</p>
					<?php self::select_control( 'fit', __( 'Fit', 'ffcertificate' ), $selects['image_fit'], 'image_fit' ); ?>
				</fieldset>

				<fieldset class="ffc-ve-props-group" data-ffc-ve-for="qr">
					<legend><?php esc_html_e( 'QR code', 'ffcertificate' ); ?></legend>
					<?php self::number_control( 'margin', __( 'Quiet zone (modules)', 'ffcertificate' ), 0, 10, 1 ); ?>
					<p class="description"><?php esc_html_e( 'The code links to the validation page; its size is the box.', 'ffcertificate' ); ?></p>
					<p class="description" data-ffc-ve-qr-fit aria-live="polite"></p>
				</fieldset>

				<fieldset class="ffc-ve-props-group" data-ffc-ve-for="frame">
					<legend><?php esc_html_e( 'Frame', 'ffcertificate' ); ?></legend>
					<div class="ffc-ve-props-grid">
						<?php
						self::number_control( 'border_width', __( 'Thickness (px)', 'ffcertificate' ), 0, 100, 1 );
						self::select_control( 'border_style', __( 'Line', 'ffcertificate' ), $selects['border_style'] );
						self::color_control( 'border_color', __( 'Line colour', 'ffcertificate' ) );
						self::number_control( 'radius', __( 'Corner radius (px)', 'ffcertificate' ), 0, 600, 1 );
						self::color_control( 'fill', __( 'Fill', 'ffcertificate' ) );
						?>
					</div>
					<p><label><input type="checkbox" data-ffc-ve-no-fill> <?php esc_html_e( 'No fill', 'ffcertificate' ); ?></label></p>
					<p><label><input type="checkbox" data-ffc-ve-gradient-on> <?php esc_html_e( 'Gradient', 'ffcertificate' ); ?></label></p>
					<div class="ffc-ve-gradient" data-ffc-ve-gradient hidden>
						<p class="ffc-ve-prop">
							<label for="ffc_ve_gradient_angle"><?php esc_html_e( 'Angle (degrees)', 'ffcertificate' ); ?></label>
							<input type="number" id="ffc_ve_gradient_angle" min="0" max="360" step="1" data-ffc-ve-gradient-angle>
						</p>
						<?php for ( $stop = 0; $stop < 5; $stop++ ) : ?>
							<div data-ffc-ve-gradient-stop="<?php echo esc_attr( (string) $stop ); ?>"><div class="ffc-ve-props-grid">
								<p class="ffc-ve-prop">
									<label for="ffc_ve_gradient_color_<?php echo esc_attr( (string) $stop ); ?>">
										<?php
										/* translators: %d: the colour's number in the gradient, from 1 */
										echo esc_html( sprintf( __( 'Colour %d', 'ffcertificate' ), $stop + 1 ) );
										?>
									</label>
									<input type="color" id="ffc_ve_gradient_color_<?php echo esc_attr( (string) $stop ); ?>" data-ffc-ve-gradient-color>
								</p>
								<p class="ffc-ve-prop">
									<label for="ffc_ve_gradient_at_<?php echo esc_attr( (string) $stop ); ?>"><?php esc_html_e( 'Position (%)', 'ffcertificate' ); ?></label>
									<input type="number" id="ffc_ve_gradient_at_<?php echo esc_attr( (string) $stop ); ?>" min="0" max="100" step="1" data-ffc-ve-gradient-at>
								</p>
							</div>
							<p><label><input type="checkbox" data-ffc-ve-gradient-clear> <?php esc_html_e( 'Transparent', 'ffcertificate' ); ?></label></p>
							</div>
						<?php endfor; ?>
						<p>
							<?php
							AdminUI::render_button(
								array(
									'label'    => __( 'Add colour', 'ffcertificate' ),
									'icon'     => 'plus',
									'category' => 'create',
									'attrs'    => array( 'data-ffc-ve-gradient-add' => '1' ),
								)
							);
							AdminUI::render_button(
								array(
									'label' => __( 'Remove last colour', 'ffcertificate' ),
									'icon'  => 'minus',
									'attrs' => array( 'data-ffc-ve-gradient-remove' => '1' ),
								)
							);
							?>
						</p>
					</div>
				</fieldset>

				<fieldset class="ffc-ve-props-group" data-ffc-ve-for="html">
					<legend><?php esc_html_e( 'HTML block', 'ffcertificate' ); ?></legend>
					<label for="ffc_ve_prop_html"><?php esc_html_e( 'Code', 'ffcertificate' ); ?></label>
					<textarea id="ffc_ve_prop_html" class="ffc-w100 code" rows="8" spellcheck="false" data-ffc-ve-prop="html"></textarea>
					<p class="description"><?php esc_html_e( 'Filtered on save like the HTML templates; tags work here too.', 'ffcertificate' ); ?></p>
				</fieldset>
			</div>
		</div>
		<?php
	}

	/**
	 * A numeric property control. It carries no name and no `required`: the
	 * layout JSON is what the form posts, and an empty field leaves the
	 * property as it was.
	 *
	 * @param string $prop  Layout property.
	 * @param string $label Label.
	 * @param float  $min   Minimum.
	 * @param float  $max   Maximum.
	 * @param float  $step  Step.
	 * @return void
	 */
	private static function number_control( string $prop, string $label, float $min, float $max, float $step ): void {
		$id = 'ffc_ve_prop_' . $prop;
		printf(
			'<p class="ffc-ve-prop"><label for="%1$s">%2$s</label><input type="number" id="%1$s" min="%3$s" max="%4$s" step="%5$s" data-ffc-ve-prop="%6$s" data-ffc-ve-number></p>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( (string) $min ),
			esc_attr( (string) $max ),
			esc_attr( (string) $step ),
			esc_attr( $prop )
		);
	}

	/**
	 * A select property control.
	 *
	 * @param string                    $prop    Layout property.
	 * @param string                    $label   Label.
	 * @param array<int|string, string> $options Value => label (numeric values arrive as int keys).
	 * @param string                    $id_key  Id suffix, when two types share a property.
	 * @return void
	 */
	private static function select_control( string $prop, string $label, array $options, string $id_key = '' ): void {
		$id = 'ffc_ve_prop_' . ( '' !== $id_key ? $id_key : $prop );
		echo '<p class="ffc-ve-prop"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><select id="' . esc_attr( $id ) . '" data-ffc-ve-prop="' . esc_attr( $prop ) . '">';
		foreach ( $options as $value => $text ) {
			echo '<option value="' . esc_attr( (string) $value ) . '">' . esc_html( $text ) . '</option>';
		}
		echo '</select></p>';
	}

	/**
	 * A colour property control.
	 *
	 * @param string $prop  Layout property.
	 * @param string $label Label.
	 * @return void
	 */
	private static function color_control( string $prop, string $label ): void {
		$id = 'ffc_ve_prop_' . $prop;
		printf(
			'<p class="ffc-ve-prop"><label for="%1$s">%2$s</label><input type="color" id="%1$s" data-ffc-ve-prop="%3$s"></p>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $prop )
		);
	}

	/**
	 * Persist the HTML body + visibility from the edit screen.
	 *
	 * @param int      $post_id Saved post id.
	 * @param \WP_Post $post    Saved post.
	 * @return void
	 */
	public function save_edit_metabox( int $post_id, \WP_Post $post ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( CertTemplateCpt::POST_TYPE !== $post->post_type ) {
			return;
		}

		$nonce = isset( $_POST['ffc_cert_template_nonce'] )
			? sanitize_key( wp_unslash( $_POST['ffc_cert_template_nonce'] ) )
			: '';
		if ( ! wp_verify_nonce( $nonce, self::SAVE_NONCE ) ) {
			return;
		}
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_forms' ) ) {
			return;
		}

		// Shipped defaults are read-only (#865 decision #11): never rewrite a
		// default's HTML from the edit screen, even if the request carries a
		// body (the textarea is rendered `readonly`, but enforce server-side).
		if ( ! CertTemplateReader::is_default( $post_id ) && $this->save_visual_layout( $post_id ) ) {
			$bg_image = isset( $_POST['ffc_template_bg_image'] )
				? esc_url_raw( wp_unslash( $_POST['ffc_template_bg_image'] ) )
				: '';
			CertTemplateWriter::set_bg_image( $post_id, $bg_image );
		} elseif ( ! CertTemplateReader::is_default( $post_id ) ) {
			// Certificate HTML legitimately carries rich markup (tables, inline
			// styles) — sanitize through the same allowlist the form-layout save
			// uses, never a plain sanitize_text_field.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Deliberately not sanitize_text_field: this is template HTML, filtered on the next line by wp_kses() with the HtmlPolicy allowlist.
			$raw  = isset( $_POST['ffc_template_html'] ) ? (string) wp_unslash( $_POST['ffc_template_html'] ) : '';
			$html = \FreeFormCertificate\Core\HtmlPolicy::kses_layout( $raw );
			CertTemplateWriter::update_html( $post_id, $html );

			// Background image URL: carried into the form's Background Image field
			// when this template is loaded in the editor (#865).
			$bg_image = isset( $_POST['ffc_template_bg_image'] )
				? esc_url_raw( wp_unslash( $_POST['ffc_template_bg_image'] ) )
				: '';
			CertTemplateWriter::set_bg_image( $post_id, $bg_image );
		}

		// Visibility is togglable for every template, defaults included
		// (decision #10/#11: a default can be hidden, just not edited/deleted).
		CertTemplateWriter::set_visibility( $post_id, isset( $_POST['ffc_template_visible'] ) );

		// "Add New" kind preset (#951): a new template created from a feature's
		// "+ New" link carries the intended kind in a hidden field (rendered only
		// on the auto-draft); stamp it so the template is born the right kind.
		$requested_kind = isset( $_POST['ffc_template_kind'] ) ? sanitize_key( wp_unslash( $_POST['ffc_template_kind'] ) ) : '';
		if ( CertTemplateCpt::is_valid_kind( $requested_kind ) ) {
			CertTemplateWriter::set_kind( $post_id, $requested_kind );
		}
	}

	/**
	 * The layout field of a visual template (#2584): its JSON, until the
	 * canvas of #2585 replaces it, the background and the last save's error.
	 *
	 * @param \WP_Post $post       Current template post.
	 * @param bool     $is_default Whether it is a shipped default.
	 * @param string   $bg_image   Background image URL.
	 * @return void
	 */
	private function render_visual_layout_field( \WP_Post $post, bool $is_default, string $bg_image ): void {
		$stored = (string) get_post_meta( $post->ID, \FreeFormCertificate\Core\VisualLayout::META_LAYOUT, true );
		$json   = '' !== $stored ? $stored : \FreeFormCertificate\Core\VisualLayout::to_json( \FreeFormCertificate\Core\VisualLayout::blank() );

		$error_key = self::layout_error_key( (int) $post->ID );
		$error     = get_transient( $error_key );
		if ( is_string( $error ) && '' !== $error ) {
			delete_transient( $error_key );
			\FreeFormCertificate\Core\AdminNotice::callout(
				'error',
				esc_html( $error ),
				array( 'title' => __( 'The layout was not saved.', 'ffcertificate' ) )
			);
		}

		// What a visual copy converted, kept and dropped (#2587), once.
		CertTemplateVisualCopy::render_visual_copy_report( (int) $post->ID );

		// What the saved layout lacks (#2586): the tags Settings → Certificates
		// requires and the fonts the site does not have. A warning, not a
		// refusal: a draft can be saved half done.
		$html    = (string) get_post_meta( $post->ID, CertTemplateCpt::META_HTML, true );
		$missing = CertTemplateAdminScreen::missing_required_tags( $html );
		if ( array() !== $missing && '' !== $stored ) {
			\FreeFormCertificate\Core\AdminNotice::callout(
				'warning',
				'<p>' . sprintf(
					/* translators: %s: comma-separated tags, such as {{auth_code}} */
					esc_html__( 'Settings → Certificates requires every certificate to carry %s, and this layout does not. Insert a Data field for each one; a form using this template is refused on save until it does.', 'ffcertificate' ),
					implode( ', ', array_map( static fn( string $tag ): string => '<code>' . esc_html( $tag ) . '</code>', $missing ) )
				) . '</p>',
				array(
					'title'   => __( 'Required fields are missing', 'ffcertificate' ),
					'classes' => array( 'ffc-ve-required-missing', 'inline' ),
				)
			);
		}
		\FreeFormCertificate\Core\CertificateFonts::render_missing_notice( $html );

		if ( ! $is_default ) {
			$this->render_visual_canvas( (int) $post->ID );
		} else {
			CertTemplateAdminScreen::render_default_page( (int) $post->ID );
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
		<?php
	}

	/**
	 * The page canvas of a visual template (#2585): the Insert, Page and
	 * Layers menu beside the page. `ffc-visual-editor.js` draws the elements
	 * and keeps the layout field current; without it the canvas stays hidden
	 * and the field is edited by hand.
	 *
	 * @param int $post_id Template post id.
	 * @return void
	 */
	private function render_visual_canvas( int $post_id ): void {
		$preview = wp_nonce_url(
			admin_url( 'admin.php?action=' . CertTemplateAdminScreen::PREVIEW_ACTION . '&post=' . $post_id ),
			CertTemplateAdminScreen::PREVIEW_ACTION . '_' . $post_id
		);
		$convert = wp_nonce_url(
			admin_url( 'admin.php?action=' . CertTemplateAdminScreen::CONVERT_ACTION . '&post=' . $post_id ),
			CertTemplateAdminScreen::CONVERT_ACTION . '_' . $post_id
		);
		$types   = array(
			'text'  => array( __( 'Text', 'ffcertificate' ), 'text' ),
			'field' => array( __( 'Data field', 'ffcertificate' ), 'tag' ),
			'image' => array( __( 'Image', 'ffcertificate' ), 'image' ),
			'qr'    => array( __( 'QR code', 'ffcertificate' ), 'qr' ),
			'frame' => array( __( 'Frame', 'ffcertificate' ), 'layout' ),
			'html'  => array( __( 'HTML block', 'ffcertificate' ), 'code' ),
		);
		$aligns  = array(
			'left'   => array( __( 'Align left', 'ffcertificate' ), 'chevrons-left' ),
			'center' => array( __( 'Centre horizontally', 'ffcertificate' ), 'split' ),
			'right'  => array( __( 'Align right', 'ffcertificate' ), 'chevrons-right' ),
			'top'    => array( __( 'Align top', 'ffcertificate' ), 'chevron-up' ),
			'middle' => array( __( 'Centre vertically', 'ffcertificate' ), 'merge' ),
			'bottom' => array( __( 'Align bottom', 'ffcertificate' ), 'chevron-down' ),
		);
		?>
		<div class="ffc-visual-editor" data-ffc-visual-editor="ffc_template_layout" hidden>
			<div class="ffc-ve-gate notice notice-info inline" hidden>
				<p>
					<?php esc_html_e( 'Editing the page needs a window at least 1280 pixels wide and a mouse or trackpad. Your changes are kept: widen the window to go on. Meanwhile you can still open the template list or the test PDF.', 'ffcertificate' ); ?>
				</p>
				<p class="ffc-ve-buttons">
					<?php
					AdminUI::render_button(
						array(
							'label' => __( 'Template list', 'ffcertificate' ),
							'icon'  => 'list',
							'href'  => admin_url( 'edit.php?post_type=' . CertTemplateCpt::POST_TYPE ),
						)
					);
					AdminUI::render_button(
						array(
							'label' => __( 'Test PDF', 'ffcertificate' ),
							'icon'  => 'eye',
							'href'  => $preview,
							'attrs' => array( 'target' => '_blank' ),
						)
					);
					?>
				</p>
			</div>
			<div class="ffc-ve-workspace">
				<div class="ffc-ve-menu">
					<section class="ffc-ve-group">
						<h3 class="ffc-ve-group-title ffc-icon-edit"><?php esc_html_e( 'Edit', 'ffcertificate' ); ?></h3>
						<div class="ffc-ve-buttons">
							<?php
							$commands = array(
								'undo'      => array( __( 'Undo', 'ffcertificate' ), 'restore' ),
								'redo'      => array( __( 'Redo', 'ffcertificate' ), 'sync' ),
								'copy'      => array( __( 'Copy', 'ffcertificate' ), 'copy' ),
								'paste'     => array( __( 'Paste', 'ffcertificate' ), 'clipboard' ),
								'duplicate' => array( __( 'Duplicate', 'ffcertificate' ), 'replicate-down' ),
							);
							foreach ( $commands as $command => $button ) {
								AdminUI::render_button(
									array(
										'label'     => $button[0],
										'icon'      => $button[1],
										'icon_only' => true,
										'attrs'     => array( 'data-ffc-ve-cmd' => $command ),
									)
								);
							}
							?>
						</div>
						<p class="description"><?php esc_html_e( 'Copied elements can be pasted into another visual template.', 'ffcertificate' ); ?></p>
					</section>
					<section class="ffc-ve-group">
						<h3 class="ffc-ve-group-title ffc-icon-plus"><?php esc_html_e( 'Insert', 'ffcertificate' ); ?></h3>
						<div class="ffc-ve-buttons">
							<?php
							foreach ( $types as $type => $button ) {
								AdminUI::render_button(
									array(
										'label'    => $button[0],
										'icon'     => $button[1],
										'category' => 'create',
										'attrs'    => array( 'data-ffc-ve-insert' => $type ),
									)
								);
							}
							?>
						</div>
					</section>
					<section class="ffc-ve-group">
						<h3 class="ffc-ve-group-title ffc-icon-file"><?php esc_html_e( 'Page', 'ffcertificate' ); ?></h3>
						<p>
							<label for="ffc_ve_orientation"><?php esc_html_e( 'Orientation', 'ffcertificate' ); ?></label>
							<select id="ffc_ve_orientation" data-ffc-ve-orientation>
								<option value="landscape"><?php esc_html_e( 'Landscape', 'ffcertificate' ); ?></option>
								<option value="portrait"><?php esc_html_e( 'Portrait', 'ffcertificate' ); ?></option>
							</select>
						</p>
						<p>
							<label for="ffc_ve_zoom"><?php esc_html_e( 'Zoom', 'ffcertificate' ); ?></label>
							<select id="ffc_ve_zoom" data-ffc-ve-zoom>
								<option value="fit"><?php esc_html_e( 'Fit to screen', 'ffcertificate' ); ?></option>
								<option value="0.5">50%</option>
								<option value="0.75">75%</option>
								<option value="1">100%</option>
							</select>
						</p>
						<p>
							<label><input type="checkbox" data-ffc-ve-snap checked> <?php esc_html_e( 'Snap to a 10 px grid', 'ffcertificate' ); ?></label>
						</p>
						<p>
							<?php
							AdminUI::render_button(
								array(
									'label' => __( 'Preview with sample data', 'ffcertificate' ),
									'icon'  => 'eye',
									'attrs' => array( 'data-ffc-ve-preview' => '1' ),
								)
							);
							?>
						</p>
						<p class="ffc-ve-group-title"><?php esc_html_e( 'Align', 'ffcertificate' ); ?></p>
						<p class="description"><?php esc_html_e( 'One element aligns to the page; several align to each other. Shift-click adds an element to the selection.', 'ffcertificate' ); ?></p>
						<div class="ffc-ve-buttons">
							<?php
							foreach ( $aligns as $mode => $button ) {
								AdminUI::render_button(
									array(
										'label'     => $button[0],
										'icon'      => $button[1],
										'icon_only' => true,
										'attrs'     => array( 'data-ffc-ve-align' => $mode ),
									)
								);
							}
							AdminUI::render_button(
								array(
									'label'     => __( 'Distribute horizontally', 'ffcertificate' ),
									'icon'      => 'move',
									'icon_only' => true,
									'attrs'     => array( 'data-ffc-ve-distribute' => 'x' ),
								)
							);
							AdminUI::render_button(
								array(
									'label'     => __( 'Distribute vertically', 'ffcertificate' ),
									'icon'      => 'grip',
									'icon_only' => true,
									'attrs'     => array( 'data-ffc-ve-distribute' => 'y' ),
								)
							);
							?>
						</div>
					</section>
					<section class="ffc-ve-group">
						<h3 class="ffc-ve-group-title ffc-icon-stack-plus"><?php esc_html_e( 'Layers', 'ffcertificate' ); ?></h3>
						<p class="description"><?php esc_html_e( 'The first in the list is in front. Drag to reorder, or use the arrows.', 'ffcertificate' ); ?></p>
						<ul class="ffc-ve-layers"></ul>
					</section>
					<section class="ffc-ve-group">
						<?php
						AdminUI::render_button(
							array(
								'label'    => __( 'Discard changes', 'ffcertificate' ),
								'icon'     => 'restore',
								'category' => 'caution',
								'attrs'    => array( 'data-ffc-ve-discard' => '1' ),
							)
						);
						?>
						<p class="description"><?php esc_html_e( 'Back to the last save. Save with the Update button.', 'ffcertificate' ); ?></p>
						<?php
						AdminUI::render_button(
							array(
								'label'    => __( 'Convert to HTML', 'ffcertificate' ),
								'icon'     => 'code',
								'category' => 'caution',
								'href'     => $convert,
								'attrs'    => array(
									'data-confirm'      => __( 'Convert this template to HTML? The page becomes the HTML generated at the last save, edited as code from then on; the visual layout is dropped and cannot be brought back. Forms that use the template keep printing the same document. Save any change first.', 'ffcertificate' ),
									'data-confirm-category' => 'caution',
									'data-confirm-icon' => 'code',
								),
							)
						);
						?>
						<p class="description"><?php esc_html_e( 'One way: from then on the template is edited as HTML.', 'ffcertificate' ); ?></p>
					</section>
				</div>
				<div class="ffc-ve-stage">
					<div class="ffc-ve-frame">
						<div class="ffc-ve-page" tabindex="0" role="application" aria-label="<?php esc_attr_e( 'Certificate page. Select an element; the arrow keys move it 1 pixel, with Shift 10, and Delete removes it. The keyboard shortcuts are listed under the page.', 'ffcertificate' ); ?>" aria-describedby="ffc_ve_status"></div>
					</div>
					<p id="ffc_ve_status" class="screen-reader-text" role="status" aria-live="polite" data-ffc-ve-status></p>
					<details class="ffc-ve-keys">
						<summary class="ffc-icon-help"><?php esc_html_e( 'Keyboard shortcuts', 'ffcertificate' ); ?></summary>
						<dl>
							<?php
							$keys = array(
								'] / ['               => __( 'Select the next or previous element', 'ffcertificate' ),
								'Ctrl + A'            => __( 'Select every element', 'ffcertificate' ),
								'Esc'                 => __( 'Clear the selection', 'ffcertificate' ),
								__( 'Drag over the page', 'ffcertificate' ) => __( 'Select what the rectangle touches; with Shift, add it', 'ffcertificate' ),
								__( 'Arrows', 'ffcertificate' ) => __( 'Move 1 px; with Shift, 10 px', 'ffcertificate' ),
								'Alt + ' . __( 'arrows', 'ffcertificate' ) => __( 'Resize from the right and bottom edges', 'ffcertificate' ),
								'R / Shift + R'       => __( 'Rotate 15° clockwise or back; with Alt, 1°', 'ffcertificate' ),
								'Ctrl + ↑ / ↓'        => __( 'Bring forward or send backward', 'ffcertificate' ),
								'L'                   => __( 'Lock or unlock', 'ffcertificate' ),
								'Delete'              => __( 'Remove', 'ffcertificate' ),
								'Ctrl + Z / Ctrl + Y' => __( 'Undo or redo', 'ffcertificate' ),
								'Ctrl + C / V / D'    => __( 'Copy, paste or duplicate', 'ffcertificate' ),
							);
							foreach ( $keys as $combo => $what ) {
								echo '<dt><kbd>' . esc_html( (string) $combo ) . '</kbd></dt><dd>' . esc_html( $what ) . '</dd>';
							}
							?>
						</dl>
					</details>
				</div>
			</div>
			<dialog class="ffc-ve-preview" aria-labelledby="ffc_ve_preview_title">
				<div class="ffc-ve-preview-header">
					<h2 id="ffc_ve_preview_title"><?php esc_html_e( 'Preview with sample data', 'ffcertificate' ); ?></h2>
					<?php
					AdminUI::render_button(
						array(
							'label'     => __( 'Close', 'ffcertificate' ),
							'icon'      => 'cross',
							'icon_only' => true,
							'attrs'     => array( 'data-ffc-ve-preview-close' => '1' ),
						)
					);
					?>
				</div>
				<p class="description"><?php esc_html_e( 'The unsaved layout, drawn by the PDF renderer with sample data: the fit options and the fonts apply as they will print.', 'ffcertificate' ); ?></p>
				<div class="ffc-ve-preview-warnings" data-ffc-ve-preview-warnings></div>
				<p class="ffc-ve-preview-status" role="status" data-ffc-ve-preview-status></p>
				<div class="ffc-ve-preview-body">
					<img class="ffc-ve-preview-page" alt="<?php esc_attr_e( 'Preview of the certificate page', 'ffcertificate' ); ?>" hidden>
				</div>
			</dialog>
		</div>
		<?php
	}

	/**
	 * Save a visual template's layout (#2584), when the template is one or is
	 * being created as one. The certificate HTML is regenerated from the
	 * layout, so every reader of a template keeps reading HTML. A layout that
	 * does not validate leaves the stored one in place and says why.
	 *
	 * @param int $post_id Saved post id.
	 * @return bool Whether the template is visual (the HTML body is then not read).
	 */
	private function save_visual_layout( int $post_id ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the caller verified the nonce and the capability.
		$chosen = isset( $_POST['ffc_template_editor'] ) ? sanitize_key( wp_unslash( $_POST['ffc_template_editor'] ) ) : '';
		$visual = \FreeFormCertificate\Core\VisualLayout::is_visual( $post_id );
		if ( ! $visual && \FreeFormCertificate\Core\VisualLayout::EDITOR_VISUAL === $chosen && CertTemplateCpt::KIND_CERTIFICATE === CertTemplateReader::get_kind( $post_id ) ) {
			$layout = \FreeFormCertificate\Core\VisualLayout::blank();
			update_post_meta( $post_id, \FreeFormCertificate\Core\VisualLayout::META_EDITOR, \FreeFormCertificate\Core\VisualLayout::EDITOR_VISUAL );
			\FreeFormCertificate\Core\VisualLayout::store_json( $post_id, \FreeFormCertificate\Core\VisualLayout::to_json( $layout ) );
			CertTemplateWriter::update_html( $post_id, \FreeFormCertificate\Core\VisualLayout::render( $layout ) );
			return true;
		}
		if ( ! $visual ) {
			return false;
		}
		if ( ! isset( $_POST['ffc_template_layout'] ) ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, validated and normalised field by field on the next line.
		$layout = \FreeFormCertificate\Core\VisualLayout::validate( (string) wp_unslash( $_POST['ffc_template_layout'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( is_wp_error( $layout ) ) {
			set_transient( self::layout_error_key( $post_id ), $layout->get_error_message(), 5 * MINUTE_IN_SECONDS );
			return true;
		}
		\FreeFormCertificate\Core\VisualLayout::store_json( $post_id, \FreeFormCertificate\Core\VisualLayout::to_json( $layout ) );
		CertTemplateWriter::update_html( $post_id, \FreeFormCertificate\Core\VisualLayout::render( $layout ) );
		return true;
	}

	/**
	 * Where a refused layout's message waits for the next screen, per user.
	 *
	 * @param int $post_id Template post id.
	 */
	private static function layout_error_key( int $post_id ): string {
		return 'ffc_layout_error_' . get_current_user_id() . '_' . $post_id;
	}
}
