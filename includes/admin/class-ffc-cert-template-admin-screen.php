<?php
/**
 * CertTemplateAdminScreen
 *
 * Management UI for the document-template pool (issue #865): the columns,
 * row actions and visibility toggle layered onto the native `ffc_cert_template`
 * list table (the CPT is registered with `show_ui => true` as the "Document
 * Templates" hub submenu under the FFC Settings menu — #951, see
 * {@see CertTemplateCpt}).
 *
 * Adds two columns — **Type** (Default vs Custom) and **Visible** (whether the
 * template appears in the form editor's "Load" list) — plus a nonce-protected
 * "Show / Hide" row action that flips {@see CertTemplateCpt::META_VISIBLE} via
 * {@see CertTemplateWriter::set_visibility()}.
 *
 * Shipped defaults are **read-only** (#865 decision #11), enforced server-side:
 * their HTML cannot be edited (the save handler skips a default's body), they
 * cannot be renamed (`wp_insert_post_data` restores the title) or deleted
 * (`map_meta_cap` returns `do_not_allow`, and the Trash/Delete row actions are
 * hidden). Only visibility stays togglable — a default can be hidden, not
 * changed; customizing one means Duplicate → an editable user template.
 *
 * Authorization: the toggle requires the manage cap (`ffc_manage_forms`, admins
 * via `manage_options`) exactly like the CPT's write primitives; a view-only
 * operator (`ffc_view_forms`) sees the columns read-only with no toggle link.
 *
 * @package FreeFormCertificate\Admin
 * @since   6.18.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Admin;

use FreeFormCertificate\Core\RequestInput;
use FreeFormCertificate\Core\AdminUI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * List-table columns, row actions and the visibility toggle for the pool.
 */
class CertTemplateAdminScreen {

	/**
	 * The `admin_action_{$action}` slug for the visibility toggle (list-screen
	 * row action — a full-page nonce-protected navigation).
	 */
	public const TOGGLE_ACTION = 'ffc_toggle_cert_template_visibility';

	/**
	 * The `wp_ajax_{$action}` slug for the edit-screen visibility autosave. The
	 * sidebar "Template options" toggle persists over AJAX so a shipped default —
	 * whose Publish/Update box is removed — stays live-editable for that one flag.
	 */
	public const AJAX_TOGGLE_ACTION = 'ffc_cert_template_toggle_visibility';

	/**
	 * The `admin_action_{$action}` slug for duplicating a template.
	 */
	public const DUPLICATE_ACTION = 'ffc_duplicate_cert_template';

	/**
	 * The `admin_action_{$action}` slug for exporting a template as `.html`.
	 */
	public const EXPORT_ACTION = 'ffc_export_cert_template';

	/**
	 * The `admin_action_{$action}` slug for the "Restore defaults" toolbar button.
	 */
	public const RESTORE_ACTION = 'ffc_restore_cert_templates';

	/**
	 * The `admin_action_{$action}` slug for the sample-data preview page.
	 */
	public const PREVIEW_ACTION = 'ffc_preview_cert_template';

	/**
	 * The `wp_ajax_{$action}` slug for the visual editor's sample-data
	 * preview (#2586): the unsaved layout through the PDF renderer.
	 */
	public const PREVIEW_LAYOUT_ACTION = 'ffc_preview_visual_layout';

	/**
	 * The `admin_action_{$action}` slug that turns a visual template into an
	 * HTML template (#2586), one way.
	 */
	public const CONVERT_ACTION = 'ffc_convert_cert_template_to_html';

	/**
	 * The `admin_action_{$action}` slug that creates a visual copy of an HTML
	 * certificate template (#2587).
	 */
	public const VISUAL_COPY_ACTION = 'ffc_visual_copy_cert_template';

	/**
	 * The `wp_ajax_{$action}` slugs of the measured visual copy (#2606): the
	 * template's HTML for the browser to render, and the layout it read.
	 * Both check the visual-copy link's own nonce.
	 */
	public const VISUAL_SOURCE_AJAX = 'ffc_visual_copy_source';

	public const VISUAL_SAVE_AJAX = 'ffc_visual_copy_save';

	/**
	 * Script handle for the preview overlay.
	 */
	private const PREVIEW_HANDLE = 'ffc-cert-template-preview';

	/**
	 * The edit screen, whose boxes, assets and save this screen hooks (#3032).
	 *
	 * @var CertTemplateEditor
	 */
	protected CertTemplateEditor $editor;

	/**
	 * Register the list-table + row-action hooks.
	 */
	public function __construct() {
		$this->editor = new CertTemplateEditor();

		$pt = CertTemplateCpt::POST_TYPE;
		add_filter( "manage_{$pt}_posts_columns", array( $this, 'columns' ) );
		add_action( "manage_{$pt}_posts_custom_column", array( $this, 'render_column' ), 10, 2 );
		add_filter( 'post_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_action( 'admin_action_' . self::TOGGLE_ACTION, array( $this, 'handle_toggle_visibility' ) );
		// Edit-screen visibility autosave (the sidebar toggle persists without the
		// Publish/Update box, which is removed for shipped defaults). Priv-only.
		add_action( 'wp_ajax_' . self::AJAX_TOGGLE_ACTION, array( $this, 'ajax_toggle_visibility' ) );
		// Row + toolbar management actions (#865 decision #11/#13): Duplicate and
		// Export any template; Restore defaults re-seeds shipped defaults.
		add_action( 'admin_action_' . self::DUPLICATE_ACTION, array( $this, 'handle_duplicate' ) );
		add_action( 'admin_action_' . self::EXPORT_ACTION, array( $this, 'handle_export' ) );
		add_action( 'admin_action_' . self::RESTORE_ACTION, array( $this, 'handle_restore_defaults' ) );
		add_action( 'restrict_manage_posts', array( $this, 'render_restore_button' ) );
		// Category (kind) list filter (#945): a dropdown in the list toolbar +
		// the matching main-query meta_query.
		add_action( 'restrict_manage_posts', array( $this, 'render_kind_filter' ) );
		add_action( 'pre_get_posts', array( $this, 'filter_by_kind' ) );
		// Sample-data preview (#865 decision #13): a read-only preview page a
		// "Preview" row action opens in an overlay iframe (graceful no-JS: the
		// link navigates to the page directly).
		add_action( 'admin_action_' . self::PREVIEW_ACTION, array( $this, 'handle_preview' ) );
		// The visual editor's preview and its one-way conversion (#2586).
		add_action( 'wp_ajax_' . self::PREVIEW_LAYOUT_ACTION, array( $this, 'ajax_preview_visual_layout' ) );
		add_action( 'admin_action_' . self::CONVERT_ACTION, array( $this, 'handle_convert_to_html' ) );
		add_action( 'admin_action_' . self::VISUAL_COPY_ACTION, array( CertTemplateVisualCopy::class, 'handle_visual_copy' ) );
		add_action( 'wp_ajax_' . self::VISUAL_SOURCE_AJAX, array( CertTemplateVisualCopy::class, 'ajax_visual_copy_source' ) );
		add_action( 'wp_ajax_' . self::VISUAL_SAVE_AJAX, array( CertTemplateVisualCopy::class, 'ajax_visual_copy_save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_preview_assets' ) );
		// Edit screen gets the same CodeMirror HTML editor as the form-editor
		// layout box, so editing a template looks identical to editing a form's
		// certificate HTML.
		add_action( 'admin_enqueue_scripts', array( $this->editor, 'enqueue_edit_assets' ) );
		// Edit screen: HTML body + visibility metabox (the CPT only `supports`
		// title, so the template body needs its own field).
		add_action( 'add_meta_boxes_' . $pt, array( $this, 'add_edit_metabox' ) );
		add_action( 'save_post_' . $pt, array( $this->editor, 'save_edit_metabox' ), 10, 2 );
		// Shipped defaults are read-only (#865 decision #11): block delete
		// server-side (priority 20 so it runs after CptCapPolicy's map at 10)
		// and block rename via the insert filter. HTML-edit is blocked in the
		// save handler; customizing a default means Duplicate → user template.
		add_filter( 'map_meta_cap', array( $this, 'protect_default_caps' ), 20, 4 );
		add_filter( 'wp_insert_post_data', array( $this, 'preserve_default_title' ), 10, 2 );
	}

	/**
	 * Insert the Type + Visible columns after the title.
	 *
	 * @param array<string, string> $columns Existing columns.
	 * @return array<string, string>
	 */
	public function columns( array $columns ): array {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'title' === $key ) {
				$out['ffc_category'] = __( 'Category', 'ffcertificate' );
				$out['ffc_type']     = __( 'Type', 'ffcertificate' );
				$out['ffc_visible']  = __( 'Visible', 'ffcertificate' );
			}
		}
		// Fallback if the title column is absent for any reason.
		if ( ! isset( $out['ffc_type'] ) ) {
			$out['ffc_category'] = __( 'Category', 'ffcertificate' );
			$out['ffc_type']     = __( 'Type', 'ffcertificate' );
			$out['ffc_visible']  = __( 'Visible', 'ffcertificate' );
		}
		return $out;
	}

	/**
	 * Render the custom column cells.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Row post id.
	 * @return void
	 */
	public function render_column( string $column, int $post_id ): void {
		if ( 'ffc_category' === $column ) {
			echo esc_html( self::kind_label( CertTemplateReader::get_kind( $post_id ) ) );
			return;
		}

		if ( 'ffc_type' === $column ) {
			echo CertTemplateReader::is_default( $post_id )
				? esc_html__( 'Default', 'ffcertificate' )
				: esc_html__( 'Custom', 'ffcertificate' );
			return;
		}

		if ( 'ffc_visible' === $column ) {
			$visible = '1' === (string) get_post_meta( $post_id, CertTemplateCpt::META_VISIBLE, true );
			echo $visible
				? esc_html__( 'Visible', 'ffcertificate' )
				: esc_html__( 'Hidden', 'ffcertificate' );
		}
	}

	/**
	 * Add the Show/Hide toggle row action and protect shipped defaults from
	 * deletion.
	 *
	 * @param array<string, string> $actions Row actions.
	 * @param \WP_Post              $post    Row post.
	 * @return array<string, string>
	 */
	public function row_actions( array $actions, $post ): array {
		// $post is always a WP_Post here (the post_row_actions filter contract);
		// only act on our pool's rows.
		if ( CertTemplateCpt::POST_TYPE !== $post->post_type ) {
			return $actions;
		}

		// Shipped defaults are re-seeded on demand — deleting one is pointless
		// and confusing, so drop its Trash/Delete actions for everyone.
		if ( CertTemplateReader::is_default( (int) $post->ID ) ) {
			unset( $actions['trash'], $actions['delete'] );
		}

		// Preview is read-only — available to anyone who can see the list
		// (`ffc_view_forms`, which list access already requires), before the
		// manage-cap gate below. The class hooks the JS overlay; the href is a
		// working no-JS fallback that opens the preview page directly.
		$preview_url = wp_nonce_url(
			admin_url( 'admin.php?action=' . self::PREVIEW_ACTION . '&post=' . (int) $post->ID ),
			self::PREVIEW_ACTION . '_' . (int) $post->ID
		);

		$actions['ffc_preview'] = '<a href="' . esc_url( $preview_url ) . '" class="ffc-template-preview" target="_blank" rel="noopener">' . esc_html__( 'Preview', 'ffcertificate' ) . '</a>';

		// The visibility toggle is a write — manage cap only.
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_forms' ) ) {
			return $actions;
		}

		$visible = '1' === (string) get_post_meta( (int) $post->ID, CertTemplateCpt::META_VISIBLE, true );
		$url     = wp_nonce_url(
			admin_url( 'admin.php?action=' . self::TOGGLE_ACTION . '&post=' . (int) $post->ID ),
			self::TOGGLE_ACTION . '_' . (int) $post->ID
		);
		$label   = $visible ? __( 'Hide', 'ffcertificate' ) : __( 'Show', 'ffcertificate' );

		$actions['ffc_toggle_visibility'] = '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';

		// Duplicate — allowed for every template (customizing a shipped default
		// means Duplicate → editable user template, #865 decision #11).
		$dup_url = wp_nonce_url(
			admin_url( 'admin.php?action=' . self::DUPLICATE_ACTION . '&post=' . (int) $post->ID ),
			self::DUPLICATE_ACTION . '_' . (int) $post->ID
		);

		$actions['ffc_duplicate'] = '<a href="' . esc_url( $dup_url ) . '">' . esc_html__( 'Duplicate', 'ffcertificate' ) . '</a>';

		// A visual copy of an HTML certificate (#2587); the original stays as it is.
		if ( CertTemplateVisualCopy::can_have_visual_copy( (int) $post->ID ) ) {
			$actions['ffc_visual_copy'] = '<a href="' . esc_url( CertTemplateVisualCopy::visual_copy_url( (int) $post->ID ) ) . '" data-ffc-visual-measure="' . (int) $post->ID . '">' . esc_html__( 'Create visual version', 'ffcertificate' ) . '</a>';
		}

		// Export the raw template HTML as a `.html` download.
		$exp_url = wp_nonce_url(
			admin_url( 'admin.php?action=' . self::EXPORT_ACTION . '&post=' . (int) $post->ID ),
			self::EXPORT_ACTION . '_' . (int) $post->ID
		);

		$actions['ffc_export'] = '<a href="' . esc_url( $exp_url ) . '">' . esc_html__( 'Export', 'ffcertificate' ) . '</a>';

		return $actions;
	}

	/**
	 * Handle the nonce-protected visibility toggle admin action.
	 *
	 * @return void
	 */
	public function handle_toggle_visibility(): void {
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_forms' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage certificate templates.', 'ffcertificate' ) );
		}

		$post_id = RequestInput::get_get_int( 'post' );

		check_admin_referer( self::TOGGLE_ACTION . '_' . $post_id );

		$visible = '1' === (string) get_post_meta( $post_id, CertTemplateCpt::META_VISIBLE, true );
		CertTemplateWriter::set_visibility( $post_id, ! $visible );

		wp_safe_redirect( admin_url( 'edit.php?post_type=' . CertTemplateCpt::POST_TYPE ) );
		exit;
	}

	/**
	 * Autosave the edit-screen "Show in Load list" visibility toggle over AJAX.
	 *
	 * The one editable control on a shipped default (its Publish/Update box is
	 * removed) and a live switch on user templates too. Gated by the same
	 * `ffc_manage_forms` capability + a per-action nonce as every other template
	 * mutation.
	 *
	 * @return void
	 */
	public function ajax_toggle_visibility(): void {
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_forms' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to manage certificate templates.', 'ffcertificate' ) ), 403 );
		}

		check_ajax_referer( self::AJAX_TOGGLE_ACTION, 'nonce' );

		$post_id = RequestInput::get_post_int( 'post_id' );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post || CertTemplateCpt::POST_TYPE !== $post->post_type ) {
			wp_send_json_error( array( 'message' => __( 'Template not found.', 'ffcertificate' ) ), 404 );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict comparison against '1' — the raw value never survives the expression.
		$visible = isset( $_POST['visible'] ) && '1' === (string) wp_unslash( $_POST['visible'] );
		CertTemplateWriter::set_visibility( $post_id, $visible );

		wp_send_json_success( array( 'visible' => $visible ) );
	}

	/**
	 * Duplicate a template into a new editable user template, then open it.
	 *
	 * @return void
	 */
	public function handle_duplicate(): void {
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_forms' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage certificate templates.', 'ffcertificate' ) );
		}

		$post_id = RequestInput::get_get_int( 'post' );
		check_admin_referer( self::DUPLICATE_ACTION . '_' . $post_id );

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || CertTemplateCpt::POST_TYPE !== $post->post_type ) {
			wp_die( esc_html__( 'Template not found.', 'ffcertificate' ) );
		}

		$html  = (string) get_post_meta( $post_id, CertTemplateCpt::META_HTML, true );
		$bg    = (string) get_post_meta( $post_id, CertTemplateCpt::META_BG_IMAGE, true );
		$kind  = CertTemplateReader::get_kind( $post_id );
		$color = (string) get_post_meta( $post_id, CertTemplateCpt::META_BG_COLOR, true );
		/* translators: %s: source template title */
		$title = sprintf( __( '%s (copy)', 'ffcertificate' ), (string) $post->post_title );
		// Preserve the source's kind + background so a duplicated receipt stays a
		// receipt (#945) and a duplicated certificate keeps its background.
		$new_id = CertTemplateWriter::create( $title, $html, true, $bg, $kind, $color );
		// A visual template's copy stays visual, with its layout (#2584).
		if ( $new_id > 0 && \FreeFormCertificate\Core\VisualLayout::is_visual( $post_id ) ) {
			update_post_meta( $new_id, \FreeFormCertificate\Core\VisualLayout::META_EDITOR, \FreeFormCertificate\Core\VisualLayout::EDITOR_VISUAL );
			\FreeFormCertificate\Core\VisualLayout::store_json( $new_id, (string) get_post_meta( $post_id, \FreeFormCertificate\Core\VisualLayout::META_LAYOUT, true ) );
		}

		// Open the new copy for editing; fall back to the list on failure.
		$redirect = $new_id > 0
			? admin_url( 'post.php?post=' . $new_id . '&action=edit' )
			: admin_url( 'edit.php?post_type=' . CertTemplateCpt::POST_TYPE );

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Export a template's raw HTML as a `.html` file download.
	 *
	 * @return void
	 */
	public function handle_export(): void {
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_forms' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage certificate templates.', 'ffcertificate' ) );
		}

		$post_id = RequestInput::get_get_int( 'post' );
		check_admin_referer( self::EXPORT_ACTION . '_' . $post_id );

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || CertTemplateCpt::POST_TYPE !== $post->post_type ) {
			wp_die( esc_html__( 'Template not found.', 'ffcertificate' ) );
		}

		$html = (string) get_post_meta( $post_id, CertTemplateCpt::META_HTML, true );
		$slug = sanitize_file_name( '' !== (string) $post->post_title ? (string) $post->post_title : 'template' );
		if ( '' === $slug ) {
			$slug = 'template';
		}

		$this->emit_download( $slug . '.html', $html );
	}

	/**
	 * Send a file download and terminate. Isolated so tests can override the
	 * terminal `header()`/`echo`/`exit` without emitting real headers.
	 *
	 * @param string $filename Download filename.
	 * @param string $body     File body.
	 * @return void
	 */
	protected function emit_download( string $filename, string $body ): void {
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . strlen( $body ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw `.html` file download of the pre-sanitized (HtmlPolicy) stored template body; escaping would corrupt the exported file.
		echo $body;
		exit;
	}

	/**
	 * Re-seed the shipped default templates (non-destructive) — the "Restore
	 * defaults" toolbar action (#865 decision #13).
	 *
	 * @return void
	 */
	public function handle_restore_defaults(): void {
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_forms' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage certificate templates.', 'ffcertificate' ) );
		}
		check_admin_referer( self::RESTORE_ACTION );

		CertTemplateSeeder::restore();

		wp_safe_redirect( admin_url( 'edit.php?post_type=' . CertTemplateCpt::POST_TYPE . '&ffc_restored=1' ) );
		exit;
	}

	/**
	 * Render the "Restore defaults" button in the list-table toolbar.
	 *
	 * @param string $post_type Current list-table post type.
	 * @return void
	 */
	public function render_restore_button( string $post_type ): void {
		if ( CertTemplateCpt::POST_TYPE !== $post_type ) {
			return;
		}
		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_forms' ) ) {
			return;
		}

		$url = wp_nonce_url(
			admin_url( 'admin.php?action=' . self::RESTORE_ACTION ),
			self::RESTORE_ACTION
		);
		\FreeFormCertificate\Core\AdminUI::render_button(
			array(
				'label'    => __( 'Restore defaults', 'ffcertificate' ),
				'category' => 'caution',
				'icon'     => 'restore',
				'href'     => $url,
			)
		);
	}

	/**
	 * Human label for a template kind (#945).
	 *
	 * @param string $kind One of the `CertTemplateCpt::KIND_*` values.
	 * @return string
	 */
	private static function kind_label( string $kind ): string {
		if ( CertTemplateCpt::KIND_APPOINTMENT_RECEIPT === $kind ) {
			return __( 'Appointment receipt', 'ffcertificate' );
		}
		if ( CertTemplateCpt::KIND_RECORD === $kind ) {
			return __( 'Record', 'ffcertificate' );
		}
		return __( 'Certificate', 'ffcertificate' );
	}

	/**
	 * Render the Category (kind) filter dropdown in the list-table toolbar (#945).
	 *
	 * @param string $post_type Current list-table post type.
	 * @return void
	 */
	public function render_kind_filter( string $post_type ): void {
		if ( CertTemplateCpt::POST_TYPE !== $post_type ) {
			return;
		}

		$current = RequestInput::get_get_key( 'ffc_kind' );
		$options = array(
			''                                        => __( 'All categories', 'ffcertificate' ),
			CertTemplateCpt::KIND_CERTIFICATE         => self::kind_label( CertTemplateCpt::KIND_CERTIFICATE ),
			CertTemplateCpt::KIND_APPOINTMENT_RECEIPT => self::kind_label( CertTemplateCpt::KIND_APPOINTMENT_RECEIPT ),
			CertTemplateCpt::KIND_RECORD              => self::kind_label( CertTemplateCpt::KIND_RECORD ),
		);

		echo '<select name="ffc_kind">';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Constrain the pool list to the selected Category (kind) (#945).
	 *
	 * @param \WP_Query $query The query being prepared.
	 * @return void
	 */
	public function filter_by_kind( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}
		if ( CertTemplateCpt::POST_TYPE !== $query->get( 'post_type' ) ) {
			return;
		}

		$kind = RequestInput::get_get_key( 'ffc_kind' );
		if ( '' === $kind ) {
			return;
		}

		if ( CertTemplateCpt::KIND_CERTIFICATE === $kind ) {
			// Absent meta counts as certificate (retrocompat).
			$query->set(
				'meta_query',
				array(
					'relation' => 'OR',
					array(
						'key'   => CertTemplateCpt::META_KIND,
						'value' => CertTemplateCpt::KIND_CERTIFICATE,
					),
					array(
						'key'     => CertTemplateCpt::META_KIND,
						'compare' => 'NOT EXISTS',
					),
				)
			);
		} else {
			$query->set(
				'meta_query',
				array(
					array(
						'key'   => CertTemplateCpt::META_KIND,
						'value' => $kind,
					),
				)
			);
		}
	}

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
		check_admin_referer( self::PREVIEW_ACTION . '_' . $post_id );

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
	 * The measured visual copy (#2606): its script, and what the page needs to
	 * render a template as it prints — the PDF stylesheet and the fonts.
	 *
	 * @return void
	 */
	public static function enqueue_visual_measure(): void {
		\FreeFormCertificate\Core\AssetRegistry::enqueue_styles( 'ffc-pdf-core' );
		\FreeFormCertificate\Core\CertificateFonts::enqueue();
		$suffix = \FreeFormCertificate\Core\AssetHelper::asset_suffix();
		wp_enqueue_script(
			'ffc-visual-measure',
			FFC_PLUGIN_URL . "assets/js/ffc-visual-measure{$suffix}.js",
			array( 'ffc-core' ),
			FFC_VERSION,
			true
		);
		wp_localize_script(
			'ffc-visual-measure',
			'ffcVisualMeasure',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				// An image shipped with the plugin is recognised by this (#2606).
				'pluginUrl' => FFC_PLUGIN_URL,
				'strings'   => array(
					'busy'        => __( 'Reading the template…', 'ffcertificate' ),
					'frame'       => __( 'Frame', 'ffcertificate' ),
					'line'        => __( 'Line', 'ffcertificate' ),
					'text'        => __( 'Text', 'ffcertificate' ),
					'field'       => __( 'Data field', 'ffcertificate' ),
					'qr'          => __( 'QR code', 'ffcertificate' ),
					'image'       => __( 'Image', 'ffcertificate' ),
					'signature'   => __( 'Signature', 'ffcertificate' ),
					'html'        => __( 'HTML block', 'ffcertificate' ),
					'mixed'       => __( 'mixed text styles', 'ffcertificate' ),
					'rotated'     => __( 'rotated', 'ffcertificate' ),
					'background'  => __( 'background image', 'ffcertificate' ),
					'offPage'     => __( 'Off the page', 'ffcertificate' ),
					'pageColour'  => __( 'Page colour', 'ffcertificate' ),
					'decoration'  => __( 'underline or shadow', 'ffcertificate' ),
					'wordSpacing' => __( 'Word spacing', 'ffcertificate' ),
					'merged'      => __( 'Styles inside one line merged', 'ffcertificate' ),
				),
			)
		);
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

		self::enqueue_theme();
		// The row action's visual copy is measured on this page (#2606).
		self::enqueue_visual_measure();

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
	 * A shipped visual model, drawn read-only (#2628): the sample-data
	 * preview in a frame of the page's proportions, since a default has no
	 * canvas and its JSON alone shows nothing.
	 *
	 * @param int $post_id Template post id.
	 * @return void
	 */
	public static function render_default_page( int $post_id ): void {
		$layout   = \FreeFormCertificate\Core\VisualLayout::stored( $post_id );
		$portrait = null !== $layout && 'portrait' === $layout['page']['orientation'];
		$preview  = wp_nonce_url(
			admin_url( 'admin.php?action=' . self::PREVIEW_ACTION . '&post=' . $post_id ),
			self::PREVIEW_ACTION . '_' . $post_id
		);
		printf(
			'<iframe class="%1$s" src="%2$s" title="%3$s" loading="lazy"></iframe>',
			$portrait ? 'ffc-ve-default-page ffc-ve-default-page-portrait' : 'ffc-ve-default-page',
			esc_url( $preview ),
			esc_attr__( 'The model with sample data', 'ffcertificate' )
		);
	}

	/**
	 * What the visual editor needs to say which QR modes a QR box prints
	 * readably (#2639): the modules across the representative payload of
	 * each mode, and the page pixels one module takes at the readable size.
	 * The box fits a mode when ceil( ( modules + 2 * margin ) * module_px )
	 * is no larger than it, the rule `SignedQrSize::px_for()` applies.
	 *
	 * @return array{modulePx: float, modes: list<array{modules: int, label: string}>, fits: string, none: string}
	 */
	public static function qr_fit(): array {
		$size  = \FreeFormCertificate\Generators\SignedQrSize::class;
		$modes = array(
			\FreeFormCertificate\Submissions\CertificateSigner::MODE_FULL    => __( 'Signed, full', 'ffcertificate' ),
			\FreeFormCertificate\Submissions\CertificateSigner::MODE_COMPACT => __( 'Signed, compact', 'ffcertificate' ),
			\FreeFormCertificate\Submissions\CertificateSigner::MODE_LINK    => __( 'Link only', 'ffcertificate' ),
		);
		$out   = array();
		foreach ( $modes as $mode => $label ) {
			$out[] = array(
				'modules' => $size::modules( $size::sample( $mode ) ),
				'label'   => $label,
			);
		}
		return array(
			'modulePx' => $size::MODULE_MM * $size::PX_PER_MM,
			'modes'    => $out,
			/* translators: %s: comma-separated QR modes, such as "Signed, compact; Link only" */
			'fits'     => __( 'At this size the code is read reliably on paper in: %s.', 'ffcertificate' ),
			/* translators: %d: minimum size, in px */
			'none'     => __( 'Too small to be read reliably on paper: even the link alone needs %d px.', 'ffcertificate' ),
		);
	}

	/**
	 * The palette and the dark-mode toggle, on the template list and editor.
	 *
	 * Both are screens WordPress draws for a plugin post type, so
	 * `AdminAssetsManager` (which only knows `?page=ffc-*` and the form post
	 * type) never reached them, and they stayed light in dark mode.
	 *
	 * @return void
	 */
	public static function enqueue_theme(): void {
		\FreeFormCertificate\Core\AssetHelper::enqueue_common_style();
		\FreeFormCertificate\Core\AssetHelper::enqueue_dark_mode();
	}

	/**
	 * Register the HTML-body + visibility metabox on the edit screen.
	 *
	 * @param \WP_Post $post Post being edited (passed by `add_meta_boxes_{cpt}`).
	 * @return void
	 */
	public function add_edit_metabox( \WP_Post $post ): void {
		// Shipped defaults are read-only except the visibility toggle, which
		// autosaves over AJAX — so drop the Publish/Update box entirely (there is
		// nothing else to save, and its presence implied an editable name/body).
		if ( CertTemplateReader::is_default( (int) $post->ID ) ) {
			remove_meta_box( 'submitdiv', CertTemplateCpt::POST_TYPE, 'side' );
			remove_meta_box( 'slugdiv', CertTemplateCpt::POST_TYPE, 'normal' );
		}

		add_meta_box(
			'ffc_cert_template_body',
			__( 'Template', 'ffcertificate' ),
			array( $this->editor, 'render_edit_metabox' ),
			CertTemplateCpt::POST_TYPE,
			'normal',
			'high'
		);

		// The visual editor's properties (#2586), beside the page, under Save.
		if ( ! CertTemplateReader::is_default( (int) $post->ID ) && \FreeFormCertificate\Core\VisualLayout::is_visual( (int) $post->ID ) ) {
			add_meta_box(
				'ffc_cert_template_properties',
				__( 'Element properties', 'ffcertificate' ),
				array( $this->editor, 'render_properties_metabox' ),
				CertTemplateCpt::POST_TYPE,
				'side',
				'high'
			);
		}

		// Template options (currently the "Load list" visibility toggle) live in
		// a sidebar box, WP-idiomatically grouped beside the editor rather than
		// buried under the HTML textarea.
		add_meta_box(
			'ffc_cert_template_options',
			__( 'Template options', 'ffcertificate' ),
			array( $this, 'render_options_metabox' ),
			CertTemplateCpt::POST_TYPE,
			'side',
			'default'
		);
	}

	/**
	 * Render the sidebar "Template options" metabox — the "Load list" visibility
	 * toggle. Posts in the same edit form as the body metabox, so its value is
	 * read by {@see self::save_edit_metabox()} under the same nonce.
	 *
	 * @param \WP_Post $post Current template post.
	 * @return void
	 */
	public function render_options_metabox( \WP_Post $post ): void {
		// New templates ("Add New" → an auto-draft) are born visible (#865
		// decision #10); existing ones reflect their stored flag.
		$visible = 'auto-draft' === $post->post_status
			? true
			: '1' === (string) get_post_meta( $post->ID, CertTemplateCpt::META_VISIBLE, true );

		$kind = CertTemplateReader::get_kind( (int) $post->ID );
		if ( CertTemplateCpt::KIND_APPOINTMENT_RECEIPT === $kind ) {
			$toggle_label = __( 'Show in the appointment-receipt selection', 'ffcertificate' );
			$toggle_help  = __( 'When on, this template can be chosen as the appointment receipt in the Personal Calendars settings.', 'ffcertificate' );
		} elseif ( CertTemplateCpt::KIND_RECORD === $kind ) {
			$toggle_label = __( 'Show in the record selection', 'ffcertificate' );
			$toggle_help  = __( 'When on, this template can be chosen as the record in Reregistration settings.', 'ffcertificate' );
		} else {
			$toggle_label = __( 'Show in the form editor’s “Load” list', 'ffcertificate' );
			$toggle_help  = __( 'When on, this template appears in the certificate form editor’s “Load” dropdown.', 'ffcertificate' );
		}
		?>
		<label class="ffc-control-toggle ffc-control-toggle-mark">
			<input type="checkbox" id="ffc_template_visible" name="ffc_template_visible" value="1" <?php checked( $visible ); ?>>
			<span class="ffc-control-toggle-track" aria-hidden="true"></span>
			<span class="ffc-control-toggle-label"><?php echo esc_html( $toggle_label ); ?></span>
		</label>
		<span id="ffc_template_visible_status" class="ffc-status" role="status" aria-live="polite" hidden></span>
		<p class="description">
			<?php echo esc_html( $toggle_help ); ?>
		</p>
		<?php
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
		check_ajax_referer( self::PREVIEW_LAYOUT_ACTION, 'nonce' );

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
				'missing' => self::missing_required_tags( $html ),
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

	/**
	 * The tags Settings → Certificates requires that a template's HTML does
	 * not carry, with the `{{name}}` / `{{nome}}` alias the form save honours.
	 *
	 * @param string $html Template HTML.
	 * @return array<int, string>
	 */
	public static function missing_required_tags( string $html ): array {
		return ( new FormEditorSaveValidator() )->missing_required_tags( $html );
	}

	/**
	 * Turn a visual template into an HTML template (#2586), after the
	 * confirmation its button asks for. One way: the layout is dropped and
	 * the HTML it generated at the last save stays, so every form that uses
	 * the template prints exactly what it printed before.
	 *
	 * @return void
	 */
	public function handle_convert_to_html(): void {
		$post_id = RequestInput::get_get_int( 'post' );
		check_admin_referer( self::CONVERT_ACTION . '_' . $post_id );

		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_forms' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage certificate templates.', 'ffcertificate' ) );
		}
		if ( CertTemplateCpt::POST_TYPE !== get_post_type( $post_id )
			|| CertTemplateReader::is_default( $post_id )
			|| ! \FreeFormCertificate\Core\VisualLayout::is_visual( $post_id ) ) {
			wp_die( esc_html__( 'Only a visual template you can edit can be converted to HTML.', 'ffcertificate' ) );
		}

		self::convert_to_html( $post_id );

		wp_safe_redirect( admin_url( 'post.php?post=' . $post_id . '&action=edit&ffc_converted=1' ) );
		exit;
	}

	/**
	 * Drop a template's visual layout and keep its generated HTML.
	 *
	 * @param int $post_id Template post id.
	 * @return void
	 */
	public static function convert_to_html( int $post_id ): void {
		delete_post_meta( $post_id, \FreeFormCertificate\Core\VisualLayout::META_LAYOUT );
		delete_post_meta( $post_id, \FreeFormCertificate\Core\VisualLayout::META_EDITOR );
	}

	/**
	 * Deny deletion of shipped default templates at the capability layer
	 * (#865 decision #11 — server-side, not just hiding the row action).
	 *
	 * Runs after {@see CptCapPolicy::gate_cpt_writes} (priority 20 > 10) so it
	 * overrides the manage-cap mapping with `do_not_allow` for defaults.
	 *
	 * @param array<int, string> $caps    Mapped primitive caps.
	 * @param string             $cap     Meta cap being checked.
	 * @param int                $user_id User id (unused).
	 * @param array<int, mixed>  $args    `[0]` is the post id for delete_post.
	 * @return array<int, string>
	 */
	public function protect_default_caps( array $caps, string $cap, int $user_id, array $args ): array {
		if ( 'delete_post' !== $cap ) {
			return $caps;
		}
		$post_id = isset( $args[0] ) ? (int) $args[0] : 0;
		if ( $post_id <= 0 ) {
			return $caps;
		}
		$post = get_post( $post_id );
		if ( $post instanceof \WP_Post
			&& CertTemplateCpt::POST_TYPE === $post->post_type
			&& CertTemplateReader::is_default( $post_id )
		) {
			return array( 'do_not_allow' );
		}
		return $caps;
	}

	/**
	 * Prevent renaming a shipped default (#865 decision #11): restore the
	 * stored title on any save of a default template.
	 *
	 * @param array<string, mixed> $data    Sanitized post data to be written.
	 * @param array<string, mixed> $postarr Raw post array (carries `ID`).
	 * @return array<string, mixed>
	 */
	public function preserve_default_title( array $data, array $postarr ): array {
		if ( CertTemplateCpt::POST_TYPE !== ( $data['post_type'] ?? '' ) ) {
			return $data;
		}
		$post_id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		if ( $post_id > 0 && CertTemplateReader::is_default( $post_id ) ) {
			$existing = get_post_field( 'post_title', $post_id );
			if ( '' !== $existing ) {
				$data['post_title'] = wp_slash( $existing );
			}
		}
		return $data;
	}
}
