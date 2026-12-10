<?php
/**
 * FormEditor
 * Handles the advanced UI for the Form Builder, including AJAX and layout management.
 *
 * @package FreeFormCertificate\Admin
 * @version 3.3.0 - Added strict types and type hints
 * @version 3.2.0 - Migrated to namespace
 */

declare(strict_types=1);

namespace FreeFormCertificate\Admin;

use FreeFormCertificate\Core\RequestInput;
use FreeFormCertificate\Core\AdminUI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Form Editor.
 */
class FormEditor {

	/**
	 * Metabox renderer.
	 *
	 * @var \FreeFormCertificate\Admin\FormEditorMetaboxRenderer
	 */
	private $metabox_renderer;
	/**
	 * Save handler.
	 *
	 * @var \FreeFormCertificate\Admin\FormEditorSaveHandler
	 */
	private $save_handler;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->metabox_renderer = new \FreeFormCertificate\Admin\FormEditorMetaboxRenderer();
		$this->save_handler     = new \FreeFormCertificate\Admin\FormEditorSaveHandler();

		add_action( 'add_meta_boxes', array( $this, 'add_custom_metaboxes' ), 20 );
		add_action( 'save_post', array( $this->save_handler, 'save_form_data' ) );
		add_action( 'admin_notices', array( $this->save_handler, 'display_save_errors' ) );
		FormResignNotice::init();
		// Priority 20 so we run AFTER AdminAssetsManager (default 10) has
		// registered `ffc-admin-js`. The `wp_localize_script` call below
		// attaches `ffcFormMetaAutosave` to that handle; calling localize
		// before the script is registered makes WP silently drop the
		// data, leaving the form-meta autosave handler in ffc-admin.js
		// with a `window.ffcFormMetaAutosave === undefined` guard and
		// no change listeners wired (toggles stop auto-saving — closes
		// the post-#240 regression).
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ), 20 );

		// AJAX handlers for the editor.
		add_action( 'wp_ajax_ffc_generate_codes', array( $this, 'ajax_generate_random_codes' ) );
		add_action( 'wp_ajax_ffc_load_template', array( $this, 'ajax_load_template' ) );
		add_action( 'wp_ajax_ffc_save_template', array( $this, 'ajax_save_template' ) );
		add_action( 'wp_ajax_ffc_preview_form_layout', array( $this, 'ajax_preview_form_layout' ) );
	}

	/**
	 * Enqueue scripts and styles for form editor
	 *
	 * @param string $hook Hook name.
	 */
	public function enqueue_scripts( string $hook ): void {
		// Only load on form edit page.
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || 'ffc_form' !== $screen->post_type ) {
			return;
		}

		$s = \FreeFormCertificate\Core\AssetHelper::asset_suffix();

		// Pure validator (`window.FFC.GeofenceValidation.analyzeDateTimeOrder`)
		// — no jQuery dep, loaded first so the admin script can read it on
		// every input change.
		wp_enqueue_script(
			'ffc-geofence-validation',
			FFC_PLUGIN_URL . "assets/js/ffc-geofence-validation{$s}.js",
			array(),
			FFC_VERSION,
			true
		);

		// Localized error copy for the live date/time-order validator above.
		// Mirrors the strings in `Geofence::analyze_datetime_order()` so Loco
		// translations applied to the PHP `__()` calls also reach the JS
		// red-border feedback (was previously hardcoded English in the JS).
		wp_localize_script(
			'ffc-geofence-validation',
			'ffcGeofenceMessages',
			array(
				'date_order'       => __( 'End date is earlier than the start date.', 'ffcertificate' ),
				'span_order'       => __( 'In span mode, the end datetime must be after the start datetime.', 'ffcertificate' ),
				'daily_order'      => __( 'End time must be later than start time. For an overnight single event, switch the Time Mode to "Span" and set the end date to the next day.', 'ffcertificate' ),
				'class_time_order' => __( 'Event Schedule end time must be later than the start time.', 'ffcertificate' ),
			)
		);

		wp_enqueue_script(
			'ffc-geofence-admin',
			FFC_PLUGIN_URL . "assets/js/ffc-geofence-admin{$s}.js",
			array( 'jquery', 'ffc-core', 'ffc-geofence-validation' ),
			FFC_VERSION,
			true
		);

		// Vertical-tab behaviour for the configuration metabox. Pure
		// progressive enhancement (jQuery only) — the panels stay usable
		// stacked if this fails to load.
		AdminUI::enqueue_vertical_tabs();

		// The Audience tab's picker (#3209), drawn while the module is on.
		if ( \FreeFormCertificate\Core\SettingsReader::module_enabled( 'audiences' ) ) {
			\FreeFormCertificate\Audience\AudienceTransferList::enqueue();
		}

		// Collapsible sections inside the tabs (#1614): live on/off chips,
		// and opening the section that holds a control the browser rejected.
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-admin-sections' );

		// If the previous save left validation errors, tell the tab script
		// which tabs to flag (and which one to auto-open). The matching
		// transients are still consumed by
		// FormEditorSaveHandler::display_save_errors() to render the notice
		// itself — admin_enqueue_scripts runs first (head) and only reads.
		$error_tabs = $this->get_error_tab_keys();
		if ( ! empty( $error_tabs ) ) {
			/**
			 * The JS reads this payload as an array; re-keying it to satisfy the
			 * stub's array<string, mixed> would change the JSON shape.
			 *
			 * @phpstan-ignore argument.type
			 */
			wp_localize_script( AdminUI::VERTICAL_TABS_HANDLE, 'ffcFormTabsErrors', $error_tabs );
			// The tab's error dot is colour only; these words reach a screen reader (#2344).
			wp_localize_script( AdminUI::VERTICAL_TABS_HANDLE, 'ffcFormTabsErrorText', array( 'text' => __( 'has an error', 'ffcertificate' ) ) );
		}

		// Required-tag list for the client-side save guard: block the submit
		// and open the Layout tab with a banner when the certificate layout
		// is missing any required {{tag}}. The server-side check in
		// FormEditorSaveHandler is the backstop for JS-disabled clients.
		// Same list the save handler checks (#1741); every shipped
		// certificate model carries {{schedule}}.
		$required_tags = FormEditorSaveValidator::layout_required_tags();

		wp_localize_script(
			AdminUI::VERTICAL_TABS_HANDLE,
			'ffcFormRequiredTags',
			array(
				'tags'    => $required_tags,
				'aliases' => array( '{{name}}' => array( '{{nome}}' ) ),
				'message' => __( 'This certificate layout is missing required tags:', 'ffcertificate' ),
			)
		);

		wp_localize_script(
			'ffc-geofence-admin',
			'ffcGeofenceAdmin',
			array(
				'alert_message' => __( 'At least one geolocation method (GPS or IP) must be enabled when geolocation is active.', 'ffcertificate' ),
			)
		);

		// Per-form-meta autosave. The widget that saves these toggles is
		// the same one the settings tabs use — one implementation reading
		// two attributes since #1116 — so this screen has to enqueue it;
		// before that, the handler lived inline in `ffc-admin.js` and
		// needed no script of its own.
		//
		// `ffc-admin-js` is registered globally and already enqueued here
		// by AdminAssets, and it defines the `FFC.Admin` namespace the
		// widget attaches to, so it is a dependency rather than an
		// assumption. `ffc-core` supplies `FFC.request`.
		$post = get_post();
		if ( $post && 'ffc_form' === $post->post_type && $post->ID > 0 ) {
			\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-core', 'ffc-admin-autosave' );
			wp_localize_script(
				'ffc-admin-autosave',
				'ffcFormMetaAutosave',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'action'  => \FreeFormCertificate\Admin\FormMetaAjaxEndpoint::AJAX_ACTION,
					'nonce'   => wp_create_nonce( \FreeFormCertificate\Admin\FormMetaAjaxEndpoint::AJAX_ACTION ),
					'postId'  => $post->ID,
					'strings' => AdminUI::autosave_strings(),
				)
			);
		}
	}

	/**
	 * Tab keys with a pending validation error from the last save attempt,
	 * read from the per-user transients set by FormEditorSaveHandler.
	 *
	 * Non-destructive: the transients are consumed (deleted) by
	 * {@see FormEditorSaveHandler::display_save_errors()} when it renders the
	 * admin notice; this method only peeks so the tab script can flag the
	 * offending tabs and open the first one.
	 *
	 * @return array<int, string> Ordered list of tab keys, e.g. ['layout'].
	 */
	public function get_error_tab_keys(): array {
		$uid  = get_current_user_id();
		$keys = array();
		// Missing required {{tags}} in the PDF layout → Layout tab.
		if ( get_transient( 'ffc_save_error_' . $uid ) ) {
			$keys[] = 'layout';
		}
		// Geofence validation failures route to the specific sub-tab(s) —
		// datetime → Time, area → Geolocation — via the companion transient
		// the save handler sets. Fall back to flagging both when only the
		// legacy error transient is present.
		$geofence_tabs = get_transient( 'ffc_geofence_error_tabs_' . $uid );
		if ( is_array( $geofence_tabs ) && $geofence_tabs ) {
			$keys = array_merge( $keys, $geofence_tabs );
		} elseif ( get_transient( 'ffc_geofence_error_' . $uid ) ) {
			$keys[] = 'time';
			$keys[] = 'geolocation';
		}
		return $keys;
	}

	/**
	 * Registers all metaboxes for the Form CPT
	 *
	 * ✅ v3.1.1: Delegates rendering to FFC_Form_Editor_Metabox_Renderer
	 */
	public function add_custom_metaboxes(): void {
		// Remove any potential duplicates.
		remove_meta_box( 'ffc_form_builder', 'ffc_form', 'normal' );
		remove_meta_box( 'ffc_form_config', 'ffc_form', 'normal' );
		remove_meta_box( 'ffc_builder_box', 'ffc_form', 'normal' );

		// The seven content sections are now rendered inside one wrapper
		// metabox as a vertical-tabbed container (WooCommerce "Product
		// data" style) instead of seven stacked metaboxes. Each tab panel
		// reuses the matching `render_box_*` method, so the save path and
		// the form-meta autosave are unchanged; see
		// `FormEditorMetaboxRenderer::render_tabbed_container()`.
		add_meta_box(
			'ffc_box_tabs',
			__( 'Certificate Form Configuration', 'ffcertificate' ),
			array( $this->metabox_renderer, 'render_tabbed_container' ),
			'ffc_form',
			'normal',
			'high'
		);

		// Device Fingerprint Limit (former Section 8) is rendered as a
		// sub-section of "Restriction & Security" (the Security tab) — both
		// answer the same question ("who can submit this form?") so they
		// belong together. The dispatch happens inside
		// `FormEditorMetaboxRenderer::render_box_restriction()`.

		// Sidebar metabox (shortcode + instructions) - Delegated to Metabox Renderer.
		add_meta_box(
			'ffc_form_shortcode',
			__( 'How to Use / Shortcode', 'ffcertificate' ),
			array( $this->metabox_renderer, 'render_shortcode_metabox' ),
			'ffc_form',
			'side',
			'high'
		);

		// Read-only summary of the saved form (#1614), under the shortcode.
		add_meta_box(
			'ffc_form_summary',
			__( 'Form summary', 'ffcertificate' ),
			array( new FormEditorSummaryMetabox(), 'render' ),
			'ffc_form',
			'side',
			'high'
		);

		// This event at the terminal (#2892): reading hours, paired
		// terminals and certificates issued there.
		add_meta_box(
			'ffc_form_terminal',
			__( 'At the terminal', 'ffcertificate' ),
			array( $this->metabox_renderer, 'render_terminal_side' ),
			'ffc_form',
			'side',
			'default'
		);

		// 6.6.4 follow-up (#361 Sprint 3) — per-form pre-flight stats
		// badges (cookie wall / GPS wall / rate-limit hits over the
		// last 30 days). Sidebar position, low priority so it sits
		// below the more-frequently-used metaboxes.
		add_meta_box(
			'ffc_form_preflight_stats',
			__( 'User-friction stats — last 30 days', 'ffcertificate' ),
			static function ( $post ) {
				\FreeFormCertificate\Admin\PreflightStatsService::render_metabox( (int) $post->ID );
			},
			'ffc_form',
			'side',
			'low'
		);
	}

	/**
	 * AJAX: Generates a list of unique ticket codes
	 */
	public function ajax_generate_random_codes(): void {
		check_ajax_referer( 'ffc_admin_pdf_nonce', 'nonce' );

		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_forms' ) ) {
			wp_send_json_error();
		}

		$qty   = RequestInput::get_post_int( 'qty', 10 );
		$codes = array();
		for ( $i = 0; $i < $qty; $i++ ) {
			$rnd     = strtoupper( bin2hex( random_bytes( 4 ) ) );
			$codes[] = substr( $rnd, 0, 4 ) . '-' . substr( $rnd, 4, 4 );
		}
		wp_send_json_success( array( 'codes' => implode( "\n", $codes ) ) );
	}

	/**
	 * AJAX: Loads a certificate template's HTML for the layout editor.
	 *
	 * Resolves a template from the DB-backed pool by post id, via
	 * {@see CertTemplateReader::get_html()}. That is the only path: the legacy
	 * `html/` glob this used to fall back to was removed in 6.23.0 (#1087),
	 * once its written exit condition — the pool seeding on every install — was
	 * met by the `CertTemplateSeeder::pool_has_defaults()` retry.
	 *
	 * This docblock claimed the fallback was still here until #1309, while the
	 * body below already said it was gone. A docblock is not an assertion, so
	 * nothing reported the contradiction.
	 */
	public function ajax_load_template(): void {
		check_ajax_referer( 'ffc_admin_pdf_nonce', 'nonce' );

		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_forms' ) ) {
			wp_send_json_error();
		}

		// Primary: DB-backed template pool, addressed by post id.
		$template_id = RequestInput::get_post_int( 'template_id' );
		if ( $template_id > 0 ) {
			$html = CertTemplateReader::get_html( $template_id );
			if ( '' === $html ) {
				wp_send_json_error();
			}
			// The form's own copy has no template fields of its own, so a
			// `{{model:…}}` token would print as written: it takes the
			// declared default instead (#2624).
			$html = \FreeFormCertificate\Core\TemplateFields::replace_tokens(
				$html,
				\FreeFormCertificate\Core\CertificateTemplateLink::fields( $template_id ),
				array()
			);
			// #865: structured payload so a loaded template carries its stored
			// background image into the form's Background Image URL field.
			wp_send_json_success(
				array(
					'html'     => $html,
					'bg_image' => CertTemplateReader::get_bg_image( $template_id ),
					'bg_color' => CertTemplateReader::get_bg_color( $template_id ),
				)
			);
		}

		// The template pool is the sole source since 6.23.0 (#1087). The legacy
		// by-filename load from `html/` is gone along with the picker entries
		// that posted a `filename`, so a request without a valid template id
		// has nothing left to resolve.
		wp_send_json_error();
	}

	/**
	 * Renders the layout of the form being edited, with sample data, through
	 * the PDF renderer. The layout, the background image and the background
	 * colour are the unsaved values in the editor, so the preview shows what
	 * the next save would print.
	 *
	 * @return void
	 */
	public function ajax_preview_form_layout(): void {
		check_ajax_referer( 'ffc_admin_pdf_nonce', 'nonce' );

		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_forms' ) ) {
			wp_send_json_error( null, 403 );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- layout HTML is filtered by wp_kses() below, as on save.
		$raw    = isset( $_POST['html'] ) ? (string) wp_unslash( $_POST['html'] ) : '';
		$layout = \FreeFormCertificate\Core\HtmlPolicy::kses_layout( $raw );
		$title  = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		$image  = isset( $_POST['bg_image'] ) ? esc_url_raw( wp_unslash( $_POST['bg_image'] ) ) : '';
		$color  = isset( $_POST['bg_color'] ) ? \FreeFormCertificate\Core\FormBackground::normalize_color( sanitize_text_field( wp_unslash( $_POST['bg_color'] ) ) ) : \FreeFormCertificate\Core\FormBackground::DEFAULT_COLOR;

		// A form that references a template previews the template, with the
		// values typed into its fields so far (#2581).
		$template_id = \FreeFormCertificate\Core\RequestInput::get_post_int( 'template_id', 0 );
		$portrait    = false;
		if ( \FreeFormCertificate\Core\CertificateTemplateLink::is_usable_template( $template_id ) ) {
			$values = \FreeFormCertificate\Core\TemplateFields::sanitize_values(
				\FreeFormCertificate\Core\CertificateTemplateLink::fields( $template_id ),
				\FreeFormCertificate\Core\RequestInput::get_post_raw_array( 'template_values' )
			);
			$layout = \FreeFormCertificate\Core\HtmlPolicy::kses_layout( \FreeFormCertificate\Core\CertificateTemplateLink::layout( $template_id, $values ) );
			$image  = \FreeFormCertificate\Core\CertificateTemplateLink::bg_image( $template_id );
			$color  = \FreeFormCertificate\Core\CertificateTemplateLink::bg_color( $template_id );
			// A visual template carries its own page orientation (#2584).
			$visual   = \FreeFormCertificate\Core\VisualLayout::is_visual( $template_id ) ? \FreeFormCertificate\Core\VisualLayout::stored( $template_id ) : null;
			$portrait = null !== $visual && 'portrait' === $visual['page']['orientation'];
		}

		$fields = array();
		foreach ( \FreeFormCertificate\Core\RequestInput::get_post_raw_array( 'fields' ) as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$name = sanitize_text_field( \FreeFormCertificate\Core\ArrayValue::string( $field, 'name' ) );
			if ( '' === $name ) {
				continue;
			}
			$fields[] = array(
				'name'  => $name,
				'label' => sanitize_text_field( \FreeFormCertificate\Core\ArrayValue::string( $field, 'label', $name ) ),
			);
		}

		$size    = \FreeFormCertificate\Generators\FormLayoutPreview::page_size( $portrait );
		$samples = \FreeFormCertificate\Generators\FormLayoutPreview::with_field_labels(
			\FreeFormCertificate\Core\CertificatePreviewSamples::get_map(),
			$fields
		);
		// The signers chosen in the editor, unsaved (#2582, #2620); a sample
		// person where a position names none.
		$positions = array();
		for ( $position = 1; $position <= \FreeFormCertificate\Core\CertificateSigners::MAX_PER_FORM; $position++ ) {
			$field                  = 1 === $position ? 'signer_id' : 'signer_id_' . $position;
			$positions[ $position ] = \FreeFormCertificate\Core\CertificateSigners::get( \FreeFormCertificate\Core\RequestInput::get_post_int( $field, 0 ) );
		}
		$samples = array_merge( $samples, \FreeFormCertificate\Core\CertificateSigners::preview_values( $positions ) );
		list( $samples[ \FreeFormCertificate\Core\EventDate::DATA_START ], $samples[ \FreeFormCertificate\Core\EventDate::DATA_END ] ) = self::preview_event_date(
			$samples[ \FreeFormCertificate\Core\EventDate::DATA_START ] ?? '',
			$samples[ \FreeFormCertificate\Core\EventDate::DATA_END ] ?? ''
		);
		$body = \FreeFormCertificate\Generators\FormLayoutPreview::body(
			$layout,
			$title,
			$image,
			$color,
			$samples,
			$portrait
		);

		wp_send_json_success(
			array(
				'html'   => $body,
				'width'  => $size['width'],
				'height' => $size['height'],
			)
		);
	}

	/**
	 * The event date the layout preview prints (#2626): what the Time tab
	 * holds now, saved or not; else the form's saved date, when the user may
	 * edit that form; else the sample's.
	 *
	 * @param string $sample_start The sample's start, `Y-m-d`.
	 * @param string $sample_end   The sample's end, `Y-m-d` or ''.
	 * @return array{0: string, 1: string}
	 */
	private static function preview_event_date( string $sample_start, string $sample_end ): array {
		$typed = \FreeFormCertificate\Core\EventDate::range_from_config(
			array(
				'class_date_start' => \FreeFormCertificate\Core\RequestInput::get_post_string( 'event_date_start' ),
				'class_date_end'   => \FreeFormCertificate\Core\RequestInput::get_post_string( 'event_date_end' ),
			)
		);
		if ( '' !== $typed[0] ) {
			return $typed;
		}
		$form_id = \FreeFormCertificate\Core\RequestInput::get_post_int( 'post_id', 0 );
		if ( $form_id > 0 && current_user_can( 'edit_post', $form_id ) ) {
			$saved = \FreeFormCertificate\Core\EventDate::range( $form_id );
			if ( '' !== $saved[0] ) {
				return $saved;
			}
		}
		return array( $sample_start, $sample_end );
	}

	/**
	 * AJAX: Save the current layout HTML as a new template in the DB pool (#865).
	 *
	 * The editor's "Save as model" button posts the current title + layout HTML;
	 * this stores it as a new user template via {@see CertTemplateWriter::create()}.
	 * The HTML is sanitized through the same allowlist as the form-layout save
	 * ({@see \FreeFormCertificate\Core\HtmlPolicy}).
	 */
	public function ajax_save_template(): void {
		check_ajax_referer( 'ffc_admin_pdf_nonce', 'nonce' );

		if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_forms' ) ) {
			wp_send_json_error();
		}

		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		if ( '' === $title ) {
			wp_send_json_error();
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Deliberately not sanitize_text_field: this is layout HTML, filtered on the next line by wp_kses() with the HtmlPolicy allowlist.
		$raw  = isset( $_POST['html'] ) ? (string) wp_unslash( $_POST['html'] ) : '';
		$html = \FreeFormCertificate\Core\HtmlPolicy::kses_layout( $raw );
		if ( '' === trim( $html ) ) {
			wp_send_json_error();
		}

		// Round-trip the current background so a saved model carries it back
		// when re-loaded (#865).
		$bg_image = isset( $_POST['bg_image'] ) ? esc_url_raw( wp_unslash( $_POST['bg_image'] ) ) : '';
		$bg_color = isset( $_POST['bg_color'] ) ? \FreeFormCertificate\Core\FormBackground::normalize_color( sanitize_text_field( wp_unslash( $_POST['bg_color'] ) ) ) : '';

		$id = CertTemplateWriter::create( $title, $html, true, $bg_image, CertTemplateCpt::KIND_CERTIFICATE, $bg_color );
		if ( $id <= 0 ) {
			wp_send_json_error();
		}

		wp_send_json_success(
			array(
				'id'    => $id,
				'label' => $title,
			)
		);
	}
}
