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

		$post_id         = (int) $post->ID;
		$can_visual_copy = 'auto-draft' !== $post->post_status && CertTemplateVisualCopy::can_have_visual_copy( $post_id );
		$visual_copy_url = $can_visual_copy ? CertTemplateVisualCopy::visual_copy_url( $post_id ) : '';
		$converted       = '1' === RequestInput::get_get_key( 'ffc_converted' );
		include FFC_PLUGIN_DIR . 'templates/admin/certificates/html-editor.php';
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
			'{{audience}}',
			'{{audience_path}}',
			'{{event_title}}',
			'{{event_environment}}',
			'{{event_calendar}}',
			'{{event_audiences}}',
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

		$tokens = self::layout_tokens();
		$fonts  = self::font_choices();
		include FFC_PLUGIN_DIR . 'templates/admin/certificates/properties-panel.php';
	}

	/**
	 * A numeric property control. It carries no name and no `required`: the
	 * layout JSON is what the form posts, and an empty field leaves the
	 * property as it was. Public, with the two below, because the properties
	 * panel template calls them (#3040).
	 *
	 * @param string $prop  Layout property.
	 * @param string $label Label.
	 * @param float  $min   Minimum.
	 * @param float  $max   Maximum.
	 * @param float  $step  Step.
	 * @return void
	 */
	public static function number_control( string $prop, string $label, float $min, float $max, float $step ): void {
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
	public static function select_control( string $prop, string $label, array $options, string $id_key = '' ): void {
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
	public static function color_control( string $prop, string $label ): void {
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
		if ( RequestInput::is_autosave() ) {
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
		include FFC_PLUGIN_DIR . 'templates/admin/certificates/visual-layout-field.php';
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

		// The Edit commands and the keyboard shortcuts the canvas lists.
		$list_url = admin_url( 'edit.php?post_type=' . CertTemplateCpt::POST_TYPE );
		$commands = array(
			'undo'      => array( __( 'Undo', 'ffcertificate' ), 'restore' ),
			'redo'      => array( __( 'Redo', 'ffcertificate' ), 'sync' ),
			'copy'      => array( __( 'Copy', 'ffcertificate' ), 'copy' ),
			'paste'     => array( __( 'Paste', 'ffcertificate' ), 'clipboard' ),
			'duplicate' => array( __( 'Duplicate', 'ffcertificate' ), 'replicate-down' ),
		);
		$keys     = array(
			'] / ['                                     => __( 'Select the next or previous element', 'ffcertificate' ),
			'Ctrl + A'                                  => __( 'Select every element', 'ffcertificate' ),
			'Esc'                                       => __( 'Clear the selection', 'ffcertificate' ),
			__( 'Drag over the page', 'ffcertificate' ) => __( 'Select what the rectangle touches; with Shift, add it', 'ffcertificate' ),
			__( 'Arrows', 'ffcertificate' )             => __( 'Move 1 px; with Shift, 10 px', 'ffcertificate' ),
			'Alt + ' . __( 'arrows', 'ffcertificate' )  => __( 'Resize from the right and bottom edges', 'ffcertificate' ),
			'R / Shift + R'                             => __( 'Rotate 15° clockwise or back; with Alt, 1°', 'ffcertificate' ),
			'Ctrl + ↑ / ↓'                              => __( 'Bring forward or send backward', 'ffcertificate' ),
			'L'                                         => __( 'Lock or unlock', 'ffcertificate' ),
			'Delete'                                    => __( 'Remove', 'ffcertificate' ),
			'Ctrl + Z / Ctrl + Y'                       => __( 'Undo or redo', 'ffcertificate' ),
			'Ctrl + C / V / D'                          => __( 'Copy, paste or duplicate', 'ffcertificate' ),
		);
		include FFC_PLUGIN_DIR . 'templates/admin/certificates/visual-canvas.php';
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
