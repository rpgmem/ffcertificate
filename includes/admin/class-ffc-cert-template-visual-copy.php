<?php
/**
 * Certificate Template Visual Copy
 *
 * A visual-editor copy of a classic HTML template (#3032 moved it out of
 * `CertTemplateAdminScreen`): who may have one, the link that starts it, the
 * measured copy the browser sends back, and the report of what the copy left
 * out. The screen registers the actions; this answers them.
 *
 * @package FreeFormCertificate\Admin
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Admin;

use FreeFormCertificate\Core\RequestInput;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates and reports the visual copy of an HTML template.
 */
final class CertTemplateVisualCopy {

	/**
	 * Whether a template can be read into a visual copy: an HTML certificate.
	 *
	 * @param int $post_id Template post id.
	 */
	public static function can_have_visual_copy( int $post_id ): bool {
		return CertTemplateCpt::KIND_CERTIFICATE === CertTemplateReader::get_kind( $post_id )
			&& ! \FreeFormCertificate\Core\VisualLayout::is_visual( $post_id );
	}

	/**
	 * The nonced address of the visual-copy action.
	 *
	 * @param int $post_id Template post id.
	 */
	public static function visual_copy_url( int $post_id ): string {
		return wp_nonce_url(
			admin_url( 'admin.php?action=' . CertTemplateAdminScreen::VISUAL_COPY_ACTION . '&post=' . $post_id ),
			CertTemplateAdminScreen::VISUAL_COPY_ACTION . '_' . $post_id
		);
	}

	/**
	 * Create a visual template from an HTML certificate template (#2587). The
	 * new template is read from the saved HTML; the original is not touched.
	 * What was converted, kept as HTML and dropped waits for the new
	 * template's screen.
	 *
	 * @return void
	 */
	public static function handle_visual_copy(): void {
		$post_id = RequestInput::get_get_int( 'post' );
		check_admin_referer( CertTemplateAdminScreen::VISUAL_COPY_ACTION . '_' . $post_id );

		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_forms' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage certificate templates.', 'ffcertificate' ) );
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || CertTemplateCpt::POST_TYPE !== $post->post_type || ! self::can_have_visual_copy( $post_id ) ) {
			wp_die( esc_html__( 'Only an HTML certificate template can have a visual version.', 'ffcertificate' ) );
		}

		$new_id = self::create_visual_copy( $post );
		if ( $new_id <= 0 ) {
			wp_die( esc_html__( 'The visual version could not be created.', 'ffcertificate' ) );
		}

		wp_safe_redirect( admin_url( 'post.php?post=' . $new_id . '&action=edit' ) );
		exit;
	}

	/**
	 * Read a template into a new visual template and keep the report for
	 * its screen.
	 *
	 * @param \WP_Post $post The HTML certificate template.
	 * @return int The new template's id, or 0.
	 */
	public static function create_visual_copy( \WP_Post $post ): int {
		$html   = (string) get_post_meta( $post->ID, CertTemplateCpt::META_HTML, true );
		$result = \FreeFormCertificate\Core\VisualLayoutImporter::from_html( $html );

		return self::save_visual_copy( $post, $result['layout'], $result['report'], $result['bg_color'] );
	}

	/**
	 * Save a layout read from an HTML certificate template as a new visual
	 * template, and keep the report for its screen.
	 *
	 * @param \WP_Post                                                                                          $post     The HTML certificate template.
	 * @param array{version: int, page: array{orientation: string}, elements: array<int, array<string, mixed>>} $layout A validated layout.
	 * @param array<int, array{status: string, label: string}>                                                  $report What became what.
	 * @param string                                                                                            $bg_color Page colour the reading found, or ''.
	 * @return int The new template's id, or 0.
	 */
	private static function save_visual_copy( \WP_Post $post, array $layout, array $report, string $bg_color ): int {
		$color = (string) get_post_meta( $post->ID, CertTemplateCpt::META_BG_COLOR, true );
		$color = '' !== $color ? $color : $bg_color;

		/* translators: %s: source template title */
		$title  = sprintf( __( '%s (visual)', 'ffcertificate' ), (string) $post->post_title );
		$new_id = CertTemplateWriter::create(
			$title,
			\FreeFormCertificate\Core\VisualLayout::render( $layout ),
			true,
			(string) get_post_meta( $post->ID, CertTemplateCpt::META_BG_IMAGE, true ),
			CertTemplateCpt::KIND_CERTIFICATE,
			$color
		);
		if ( $new_id <= 0 ) {
			return 0;
		}
		update_post_meta( $new_id, \FreeFormCertificate\Core\VisualLayout::META_EDITOR, \FreeFormCertificate\Core\VisualLayout::EDITOR_VISUAL );
		\FreeFormCertificate\Core\VisualLayout::store_json( $new_id, \FreeFormCertificate\Core\VisualLayout::to_json( $layout ) );
		set_transient( self::visual_copy_report_key( $new_id ), $report, HOUR_IN_SECONDS );
		return $new_id;
	}

	/**
	 * The template a measured-copy request names, after its checks: the
	 * link's nonce, the capability, an HTML certificate template. Answers
	 * the request with an error otherwise.
	 *
	 * @return \WP_Post
	 */
	private static function visual_copy_request(): \WP_Post {
		$post_id = RequestInput::get_post_int( 'post' );
		check_ajax_referer( CertTemplateAdminScreen::VISUAL_COPY_ACTION . '_' . $post_id );

		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_forms' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to manage certificate templates.', 'ffcertificate' ) ), 403 );
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || CertTemplateCpt::POST_TYPE !== $post->post_type || ! self::can_have_visual_copy( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Only an HTML certificate template can have a visual version.', 'ffcertificate' ) ), 400 );
		}
		return $post;
	}

	/**
	 * AJAX: the saved HTML of a template, for the browser to render and
	 * measure (#2606). The original is only read.
	 *
	 * @return void
	 */
	public static function ajax_visual_copy_source(): void {
		$post = self::visual_copy_request();
		wp_send_json_success( array( 'html' => (string) get_post_meta( $post->ID, CertTemplateCpt::META_HTML, true ) ) );
	}

	/**
	 * AJAX: save the layout the browser read as a new visual template
	 * (#2606). An image the Media Library knows becomes an image element;
	 * any other stays an HTML block. The layout is validated like any other.
	 *
	 * @return void
	 */
	public static function ajax_visual_copy_save(): void {
		$post = self::visual_copy_request();

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- JSON, validated field by field by VisualLayout::validate(); the nonce is checked in visual_copy_request().
		$json = isset( $_POST['layout'] ) ? (string) wp_unslash( $_POST['layout'] ) : '';
		$raw  = json_decode( $json, true );
		if ( is_array( $raw ) && isset( $raw['elements'] ) && is_array( $raw['elements'] ) ) {
			$raw['elements'] = array_map( array( self::class, 'library_image' ), $raw['elements'] );
			$json            = (string) wp_json_encode( $raw );
		}
		$layout = \FreeFormCertificate\Core\VisualLayout::validate( $json );
		if ( is_wp_error( $layout ) ) {
			wp_send_json_error( array( 'message' => $layout->get_error_message() ), 400 );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- JSON, each entry reduced to a known status and a plain label below; the nonce is checked in visual_copy_request().
		$entries = json_decode( isset( $_POST['report'] ) ? (string) wp_unslash( $_POST['report'] ) : '', true );
		$report  = array();
		foreach ( is_array( $entries ) ? array_slice( $entries, 0, \FreeFormCertificate\Core\VisualLayout::MAX_ELEMENTS * 2 ) : array() as $entry ) {
			$status = is_array( $entry ) ? (string) ( $entry['status'] ?? '' ) : '';
			if ( in_array( $status, array( \FreeFormCertificate\Core\VisualLayoutImporter::CONVERTED, \FreeFormCertificate\Core\VisualLayoutImporter::KEPT, \FreeFormCertificate\Core\VisualLayoutImporter::DROPPED ), true ) ) {
				$report[] = array(
					'status' => $status,
					'label'  => sanitize_text_field( (string) ( $entry['label'] ?? '' ) ),
				);
			}
		}
		$color = sanitize_hex_color( RequestInput::get_post_string( 'bg_color' ) );

		$new_id = self::save_visual_copy( $post, $layout, $report, is_string( $color ) ? $color : '' );
		if ( $new_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'The visual version could not be created.', 'ffcertificate' ) ), 500 );
		}
		wp_send_json_success( array( 'edit_url' => admin_url( 'post.php?post=' . $new_id . '&action=edit' ) ) );
	}

	/**
	 * An image block the browser read, as an image element when the Media
	 * Library knows its file; any other element unchanged.
	 *
	 * @param mixed $element Raw element.
	 * @return mixed
	 */
	private static function library_image( $element ) {
		if ( ! is_array( $element ) || 'html' !== ( $element['type'] ?? '' ) || ! is_string( $element['src'] ?? null ) || '' === $element['src'] ) {
			return $element;
		}
		$id = (int) attachment_url_to_postid( $element['src'] );
		unset( $element['src'] );
		if ( $id <= 0 ) {
			return $element;
		}
		$element['type']          = 'image';
		$element['attachment_id'] = $id;
		unset( $element['html'] );
		return $element;
	}

	/**
	 * Where a visual copy's report waits for its screen, per user.
	 *
	 * @param int $post_id The new template's id.
	 */
	private static function visual_copy_report_key( int $post_id ): string {
		return 'ffc_visual_copy_report_' . get_current_user_id() . '_' . $post_id;
	}

	/**
	 * Print, once, what the visual copy converted, kept and dropped.
	 *
	 * @param int $post_id The new template's id.
	 * @return void
	 */
	public static function render_visual_copy_report( int $post_id ): void {
		$key    = self::visual_copy_report_key( $post_id );
		$report = get_transient( $key );
		if ( ! is_array( $report ) ) {
			return;
		}
		delete_transient( $key );

		$groups = array(
			\FreeFormCertificate\Core\VisualLayoutImporter::CONVERTED => __( 'Converted to elements', 'ffcertificate' ),
			\FreeFormCertificate\Core\VisualLayoutImporter::KEPT      => __( 'Kept as HTML blocks', 'ffcertificate' ),
			\FreeFormCertificate\Core\VisualLayoutImporter::DROPPED   => __( 'Dropped', 'ffcertificate' ),
		);
		$body   = '<p>' . esc_html__( 'This visual template was read from the HTML template; the original is unchanged. Check the page and the preview before using it.', 'ffcertificate' ) . '</p>';
		foreach ( $groups as $status => $heading ) {
			$items = array_filter( $report, static fn( $entry ): bool => is_array( $entry ) && ( $entry['status'] ?? '' ) === $status );
			if ( array() === $items ) {
				continue;
			}
			$body .= '<p><strong>' . esc_html( $heading ) . ' (' . count( $items ) . ')</strong></p><ul class="ffc-visual-copy-report">';
			foreach ( $items as $entry ) {
				$body .= '<li>' . esc_html( (string) ( $entry['label'] ?? '' ) ) . '</li>';
			}
			$body .= '</ul>';
		}
		\FreeFormCertificate\Core\AdminNotice::callout(
			'info',
			$body,
			array(
				'title'   => __( 'Visual version created', 'ffcertificate' ),
				'classes' => array( 'ffc-visual-copy-report-notice', 'inline' ),
			)
		);
	}
}
