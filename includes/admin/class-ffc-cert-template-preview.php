<?php
/**
 * CertTemplatePreview
 *
 * The sample-data preview of a document template (#865 decision #13): the
 * read-only page a "Preview" row action opens in an overlay, the overlay's
 * assets on the list screen, and the visual editor's live preview of an
 * unsaved layout (#2586). Moved from {@see CertTemplateAdminScreen}, which
 * hooks these handlers and keeps the action slugs (#3044).
 *
 * @package FreeFormCertificate\Admin
 */

declare(strict_types=1);

namespace FreeFormCertificate\Admin;

use FreeFormCertificate\Core\RequestInput;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The sample-data preview page, its overlay and the visual editor's preview.
 */
class CertTemplatePreview {

	/**
	 * Script handle for the preview overlay.
	 */
	private const PREVIEW_HANDLE = 'ffc-cert-template-preview';

	/**
	 * Render a template's sample-data preview page (#865 decision #13). Read-only,
	 * so gated on the view cap (list access already requires `ffc_view_forms`).
	 *
	 * @return void
	 */
	public function handle_preview(): void {
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_view_forms' ) ) {
			wp_die( esc_html__( 'You do not have permission to preview certificate templates.', 'ffcertificate' ) );
		}

		$post_id = RequestInput::get_get_int( 'post' );
		check_admin_referer( CertTemplateAdminScreen::PREVIEW_ACTION . '_' . $post_id );

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || CertTemplateCpt::POST_TYPE !== $post->post_type ) {
			wp_die( esc_html__( 'Template not found.', 'ffcertificate' ) );
		}

		// Declared fields print their defaults (#2581).
		$html     = \FreeFormCertificate\Core\CertificateTemplateLink::layout( $post_id, array() );
		$bg       = (string) get_post_meta( $post_id, CertTemplateCpt::META_BG_IMAGE, true );
		$rendered = $this->render_sample( $html, (string) $post->post_title );

		// The background sits behind the body as the PDF draws it; a template
		// carries no colour of its own, so none is painted. Without one the
		// page keeps its own size, inside the PDF's own layers so it takes
		// their text styles (#2598).
		$page = '' === $bg
			? '<div class="ffc-pdf-wrapper"><div class="ffc-pdf-content">' . $rendered . '</div></div>'
			: \FreeFormCertificate\Generators\FormLayoutPreview::wrap( $rendered, $bg, '' );

		$this->emit_preview_page( (string) $post->post_title, $page );
	}

	/**
	 * Render a template body with sample token values + the configured logos,
	 * reusing the real certificate render pipeline. Isolated so tests can stub it.
	 *
	 * @param string $template_html Stored template HTML.
	 * @param string $title         Template title (used as the sample form title).
	 * @return string The rendered body fragment.
	 */
	protected function render_sample( string $template_html, string $title ): string {
		$renderer = new \FreeFormCertificate\Generators\PdfHtmlRenderer();
		$samples  = \FreeFormCertificate\Core\CertificatePreviewSamples::get_map();

		return $renderer->generate_html( $samples, $title, array( 'pdf_layout' => $template_html ) );
	}

	/**
	 * Emit the self-contained preview HTML document and terminate. Isolated so
	 * tests can override the terminal `header()`/`echo`/`exit`.
	 *
	 * @param string $title Template title (page title).
	 * @param string $body  Rendered body fragment.
	 * @return void
	 */
	protected function emit_preview_page( string $title, string $body ): void {
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow', true );

		$doc = '<!DOCTYPE html><html><head><meta charset="utf-8">'
			. '<meta name="robots" content="noindex,nofollow">'
			. '<title>' . esc_html( $title ) . '</title>'
			. '<style>html,body{margin:0;padding:0;background:#e5e5e5;}'
			. '.ffc-preview-canvas{background:#fff;margin:24px auto;max-width:1123px;box-shadow:0 2px 12px rgba(0,0,0,.25);}'
			// The fonts the site installed, so a template that names one
			// previews in it (#2569); built from validated names and URLs.
			. \FreeFormCertificate\Core\CertificateFonts::css()
			// The PDF's own text styles, which the generator draws with (#2598).
			. self::pdf_core_css()
			. '</style></head><body><div class="ffc-preview-canvas">' . $body . '</div></body></html>';

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Self-contained preview page: the title is esc_html'd and the body is the HtmlPolicy-sanitized template rendered through PdfHtmlRenderer (which wp_kses-filters every injected value); the frame is sandboxed script-less.
		echo $doc;
		exit;
	}

	/**
	 * The PDF stylesheet's rules, for the self-contained preview page, which
	 * prints its own document and enqueues nothing.
	 *
	 * @return string CSS, or '' when the file cannot be read.
	 */
	private static function pdf_core_css(): string {
		$path = FFC_PLUGIN_DIR . 'assets/css/ffc-pdf-core' . \FreeFormCertificate\Core\AssetHelper::asset_suffix() . '.css';
		$css  = is_readable( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A stylesheet shipped in the plugin directory, read from disk.

		// A `</style>` in the file would end the element early.
		return str_ireplace( '</style', '', $css );
	}

	/**
	 * Enqueue the preview overlay script on the pool list screen only.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_preview_assets( string $hook ): void {
		if ( 'edit.php' !== $hook ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen instanceof \WP_Screen || CertTemplateCpt::POST_TYPE !== $screen->post_type ) {
			return;
		}

		CertTemplateAdminScreen::enqueue_theme();
		// The row action's visual copy is measured on this page (#2606).
		CertTemplateAdminScreen::enqueue_visual_measure();

		$suffix = \FreeFormCertificate\Core\AssetHelper::asset_suffix();
		wp_enqueue_script(
			self::PREVIEW_HANDLE,
			FFC_PLUGIN_URL . "assets/js/ffc-cert-template-preview{$suffix}.js",
			array( 'jquery', 'ffc-core' ),
			FFC_VERSION,
			true
		);
		wp_localize_script(
			self::PREVIEW_HANDLE,
			'ffcCertTemplatePreview',
			array(
				'title' => __( 'Template preview', 'ffcertificate' ),
				'close' => __( 'Close', 'ffcertificate' ),
			)
		);
	}

	/**
	 * AJAX: the visual editor's preview (#2586). Renders the unsaved layout
	 * with sample data through the PDF renderer, so the fit options and the
	 * fonts apply as they will print; the client captures it with
	 * `FFC.LayoutPreview`. Also says which required tags and fonts the layout
	 * lacks, so the editor can warn before the save.
	 *
	 * @return void
	 */
	public function ajax_preview_visual_layout(): void {
		check_ajax_referer( CertTemplateAdminScreen::PREVIEW_LAYOUT_ACTION, 'nonce' );

		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_forms' ) ) {
			wp_send_json_error( null, 403 );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, validated and normalised field by field by VisualLayout::validate().
		$json   = isset( $_POST['layout'] ) ? (string) wp_unslash( $_POST['layout'] ) : '';
		$layout = \FreeFormCertificate\Core\VisualLayout::validate( $json );
		if ( is_wp_error( $layout ) ) {
			wp_send_json_error( array( 'message' => $layout->get_error_message() ), 400 );
		}

		$html     = \FreeFormCertificate\Core\VisualLayout::render( $layout );
		$portrait = 'portrait' === $layout['page']['orientation'];
		$title    = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		$image    = isset( $_POST['bg_image'] ) ? esc_url_raw( wp_unslash( $_POST['bg_image'] ) ) : '';
		$post_id  = RequestInput::get_post_int( 'post_id', 0 );
		$color    = $post_id > 0 && CertTemplateCpt::POST_TYPE === get_post_type( $post_id ) ? CertTemplateReader::get_bg_color( $post_id ) : '';
		$size     = \FreeFormCertificate\Generators\FormLayoutPreview::page_size( $portrait );

		wp_send_json_success(
			array(
				'html'    => $this->preview_page( $html, $title, $image, $color, $portrait ),
				'width'   => $size['width'],
				'height'  => $size['height'],
				'missing' => CertTemplateAdminScreen::missing_required_tags( $html ),
				'fonts'   => \FreeFormCertificate\Core\CertificateFonts::missing( $html ),
			)
		);
	}

	/**
	 * The page the preview captures: the layout's HTML with sample data,
	 * through the PDF renderer, on its background.
	 *
	 * @param string $html     Rendered layout HTML.
	 * @param string $title    Template title.
	 * @param string $image    Background image URL, or ''.
	 * @param string $color    Page colour, or ''.
	 * @param bool   $portrait Whether the page is portrait.
	 * @return string
	 */
	protected function preview_page( string $html, string $title, string $image, string $color, bool $portrait ): string {
		return \FreeFormCertificate\Generators\FormLayoutPreview::body(
			$html,
			$title,
			$image,
			$color,
			\FreeFormCertificate\Core\CertificatePreviewSamples::get_map(),
			$portrait
		);
	}
}
