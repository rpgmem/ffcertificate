<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Admin\FormEditor;

/**
 * @covers \FreeFormCertificate\Admin\FormEditor
 */
class FormEditorTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var array<int, array{type: string, data: mixed}> */
	private array $json_responses = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// Shared scripts are enqueued through AssetRegistry, which registers
		// them first; false is WordPress's answer for a handle already
		// registered, so nothing is localized twice (#1931).
		Functions\when( 'wp_register_script' )->justReturn( false );

		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'add_meta_box' )->justReturn( true );
		Functions\when( 'remove_meta_box' )->justReturn( true );
		Functions\when( 'wp_enqueue_script' )->justReturn( true );
		// The Audience tab's picker brings its stylesheet (#3209).
		Functions\when( 'wp_enqueue_style' )->justReturn( true );
		Functions\when( 'wp_register_script' )->justReturn( true );
		Functions\when( 'wp_localize_script' )->justReturn( true );
		Functions\when( 'absint' )->alias( function ( $v ) { return abs( (int) $v ); } );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_file_name' )->returnArg();
		// enqueue_scripts() peeks at the save-error transients to flag tabs;
		// default to "no pending errors" (the dedicated tests override these).
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_transient' )->justReturn( false );

		$this->json_responses = array();
		$responses = &$this->json_responses;

		Functions\when( 'wp_send_json_success' )->alias( function ( $data = null ) use ( &$responses ) {
			$responses[] = array( 'type' => 'success', 'data' => $data );
			throw new \RuntimeException( 'wp_send_json_success' );
		} );
		Functions\when( 'wp_send_json_error' )->alias( function ( $data = null ) use ( &$responses ) {
			$responses[] = array( 'type' => 'error', 'data' => $data );
			throw new \RuntimeException( 'wp_send_json_error' );
		} );
	}

	protected function tearDown(): void {
		unset( $_POST['qty'], $_POST['filename'], $_POST['template_id'], $_POST['title'], $_POST['html'], $_POST['bg_image'], $_POST['bg_color'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	// ==================================================================
	// Constructor
	// ==================================================================

	public function test_constructor_creates_instance(): void {
		$editor = new FormEditor();
		$this->assertInstanceOf( FormEditor::class, $editor );
	}

	// ==================================================================
	// enqueue_scripts() — wrong hook
	// ==================================================================

	public function test_enqueue_scripts_returns_early_on_wrong_hook(): void {
		// #1030: asserted nothing, so the guard could be deleted and it would
		// still pass. Collect what gets enqueued and say nothing did.
		$enqueued = array();
		$collect  = static function ( $handle ) use ( &$enqueued ) {
			$enqueued[] = $handle;
		};
		Functions\when( 'wp_enqueue_script' )->alias( $collect );
		Functions\when( 'wp_enqueue_style' )->alias( $collect );

		$editor = new FormEditor();
		$editor->enqueue_scripts( 'edit.php' );

		$this->assertSame( array(), $enqueued );
	}

	// ==================================================================
	// enqueue_scripts() — wrong post type
	// ==================================================================

	public function test_enqueue_scripts_returns_early_on_wrong_post_type(): void {
		$screen = (object) array( 'post_type' => 'post' );
		Functions\when( 'get_current_screen' )->justReturn( $screen );

		// #1030: asserted nothing, so the guard could be deleted and it would
		// still pass. Collect what gets enqueued and say nothing did.
		$enqueued = array();
		$collect  = static function ( $handle ) use ( &$enqueued ) {
			$enqueued[] = $handle;
		};
		Functions\when( 'wp_enqueue_script' )->alias( $collect );
		Functions\when( 'wp_enqueue_style' )->alias( $collect );

		$editor = new FormEditor();
		$editor->enqueue_scripts( 'post.php' );

		$this->assertSame( array(), $enqueued );
	}

	// ==================================================================
	// enqueue_scripts() — correct context
	// ==================================================================

	public function test_enqueue_scripts_enqueues_on_ffc_form(): void {
		$screen = (object) array( 'post_type' => 'ffc_form' );
		Functions\when( 'get_current_screen' )->justReturn( $screen );

		$enqueued = array();
		Functions\when( 'wp_enqueue_script' )->alias( function () use ( &$enqueued ) {
			$enqueued[] = func_get_arg( 0 );
		} );
		Functions\when( 'wp_localize_script' )->justReturn( true );
		// FormEditor::enqueue_scripts() also localizes ffcFormMetaAutosave
		// for the current form post (added in the post-#238 polish PR).
		// Provide a stub `get_post` that returns a viable ffc_form so the
		// localize branch fires (the assertion below is unaffected).
		Functions\when( 'get_post' )->justReturn(
			(object) array( 'ID' => 42, 'post_type' => 'ffc_form' )
		);
		Functions\when( 'get_post_meta' )->justReturn( false );
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'wp_create_nonce' )->justReturn( 'n' );
		// enqueue_scripts() localizes the required-tag list, which reads
		// ffc_settings via SettingsReader::required_certificate_tags().
		Functions\when( 'get_option' )->justReturn( array() );

		$editor = new FormEditor();
		$editor->enqueue_scripts( 'post.php' );

		$this->assertContains( 'ffc-geofence-admin', $enqueued );
		$this->assertContains( 'ffc-vertical-tabs', $enqueued );
	}

	public function test_enqueue_scripts_localizes_error_tabs_when_save_failed(): void {
		$screen = (object) array( 'post_type' => 'ffc_form' );
		Functions\when( 'get_current_screen' )->justReturn( $screen );
		Functions\when( 'get_post' )->justReturn(
			(object) array( 'ID' => 42, 'post_type' => 'ffc_form' )
		);
		Functions\when( 'get_post_meta' )->justReturn( false );
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'wp_create_nonce' )->justReturn( 'n' );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_transient' )->alias( function ( $key ) {
			return ( 'ffc_geofence_error_tabs_7' === $key ) ? array( 'geolocation' ) : false;
		} );
		Functions\when( 'get_option' )->justReturn( array() );

		$localized = array();
		Functions\when( 'wp_localize_script' )->alias( function ( $handle, $name, $data ) use ( &$localized ) {
			$localized[ $name ] = array( 'handle' => $handle, 'data' => $data );
			return true;
		} );

		$editor = new FormEditor();
		$editor->enqueue_scripts( 'post.php' );

		$this->assertArrayHasKey( 'ffcFormTabsErrors', $localized );
		$this->assertSame( 'ffc-vertical-tabs', $localized['ffcFormTabsErrors']['handle'] );
		$this->assertSame( array( 'geolocation' ), $localized['ffcFormTabsErrors']['data'] );
		// The words a screen reader hears for the flagged tab (#2344).
		$this->assertSame( array( 'text' => 'has an error' ), $localized['ffcFormTabsErrorText']['data'] );
	}

	/**
	 * Regression for the post-#240 form-meta autosave silent failure.
	 *
	 * `FormEditor::enqueue_scripts()` used to localize `ffcFormMetaAutosave`
	 * onto `ffc-admin-js`, which `AdminAssetsManager` registers on the same
	 * hook: running first meant WP silently dropped the localize data and
	 * the toggles stopped auto-saving with no error surfacing. The fix was
	 * priority 20, and #1116 removed the hazard's cause by moving the
	 * localize onto `ffc-admin-autosave`, a handle FormEditor enqueues
	 * itself.
	 *
	 * The pin stays because the ordering it buys is still real — the rest
	 * of the method localizes onto handles registered elsewhere — and
	 * because dropping it back to 10 would fail in the browser rather than
	 * here.
	 */
	public function test_enqueue_scripts_runs_after_admin_assets_manager(): void {
		$captured = array();
		Functions\when( 'add_action' )->alias(
			static function ( $hook, $callback, $priority = 10 ) use ( &$captured ) {
				$captured[] = array( $hook, $callback, $priority );
				return true;
			}
		);

		new FormEditor();

		$enqueue_hooks = array_filter(
			$captured,
			static fn( $entry ) => 'admin_enqueue_scripts' === $entry[0]
				&& is_array( $entry[1] )
				&& 'enqueue_scripts' === $entry[1][1]
		);
		$this->assertCount( 1, $enqueue_hooks, 'enqueue_scripts must hook into admin_enqueue_scripts exactly once' );
		$entry = array_values( $enqueue_hooks )[0];
		$this->assertGreaterThan(
			10,
			$entry[2],
			'enqueue_scripts must run after AdminAssetsManager (priority > 10) so the handles it localizes onto are registered before wp_localize_script fires.'
		);
	}

	/**
	 * The form editor must enqueue the shared autosave widget (#1116).
	 *
	 * Before it, the metabox toggles were saved by a handler living inside
	 * `ffc-admin.js`, so this screen needed no script of its own. Now they
	 * are saved by `FFC.Admin.autoSaveField` — the same widget the settings
	 * tabs use — which lives in `ffc-admin-autosave.js`. Forget the enqueue
	 * and all 16 toggles stop saving, silently: nothing throws, the field
	 * simply has no listener.
	 *
	 * The localized object goes onto that handle rather than onto
	 * `ffc-admin-js`, which is what removes the ordering hazard the
	 * priority test above describes.
	 */
	public function test_enqueue_scripts_wires_the_shared_autosave_widget(): void {
		$screen = (object) array( 'post_type' => 'ffc_form' );
		Functions\when( 'get_current_screen' )->justReturn( $screen );

		$enqueued = array();
		Functions\when( 'wp_enqueue_script' )->alias(
			static function ( $handle, $src = '', $deps = array() ) use ( &$enqueued ) {
				$enqueued[ $handle ] = is_array( $deps ) ? $deps : array();
			}
		);
		$localized = array();
		Functions\when( 'wp_localize_script' )->alias(
			static function ( $handle, $object_name, $data ) use ( &$localized ) {
				$localized[ $object_name ] = array( 'handle' => $handle, 'data' => $data );
				return true;
			}
		);
		Functions\when( 'get_post' )->justReturn(
			(object) array( 'ID' => 42, 'post_type' => 'ffc_form' )
		);
		Functions\when( 'get_post_meta' )->justReturn( false );
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'wp_create_nonce' )->justReturn( 'fm-nonce' );
		Functions\when( 'get_option' )->justReturn( array() );

		$editor = new FormEditor();
		$editor->enqueue_scripts( 'post.php' );

		$this->assertArrayHasKey( 'ffc-admin-autosave', $enqueued, 'The metabox toggles have no listener without this script.' );
		// Its dependencies on ffc-core and ffc-admin-js are declared once, in
		// AssetRegistry, and asserted there (#1931).
		$this->assertArrayHasKey( 'ffc-core', $enqueued );

		$this->assertArrayHasKey( 'ffcFormMetaAutosave', $localized );
		$this->assertSame( 'ffc-admin-autosave', $localized['ffcFormMetaAutosave']['handle'] );
		$payload = $localized['ffcFormMetaAutosave']['data'];
		$this->assertSame( 42, $payload['postId'] );
		$this->assertSame( 'ffc_update_form_meta', $payload['action'] );
		$this->assertSame( 'fm-nonce', $payload['nonce'] );
		$this->assertArrayHasKey( 'invalid', $payload['strings'], 'The validity guard falls back to this string (#1114).' );
	}

	// ==================================================================
	// add_custom_metaboxes()
	// ==================================================================

	public function test_add_custom_metaboxes_registers_boxes(): void {
		// #1030: "no error means metaboxes registered" meant no such thing — a
		// method that registered none would have passed.
		$boxes = array();
		Functions\when( 'add_meta_box' )->alias(
			static function ( $id ) use ( &$boxes ) {
				$boxes[] = $id;
				return true;
			}
		);

		$editor = new FormEditor();
		$editor->add_custom_metaboxes();

		$this->assertNotEmpty( $boxes, 'add_custom_metaboxes() registered no box' );
	}

	// ==================================================================
	// get_error_tab_keys()
	// ==================================================================

	public function test_get_error_tab_keys_maps_layout_and_routed_geofence_tabs(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_transient' )->alias( function ( $key ) {
			if ( 'ffc_save_error_7' === $key ) { return array( '{{name}}' ); }
			if ( 'ffc_geofence_error_tabs_7' === $key ) { return array( 'time', 'geolocation' ); }
			return false;
		} );

		$editor = new FormEditor();
		$this->assertSame( array( 'layout', 'time', 'geolocation' ), $editor->get_error_tab_keys() );
	}

	public function test_get_error_tab_keys_routes_to_single_geofence_subtab(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_transient' )->alias( function ( $key ) {
			return ( 'ffc_geofence_error_tabs_7' === $key ) ? array( 'geolocation' ) : false;
		} );

		$editor = new FormEditor();
		$this->assertSame( array( 'geolocation' ), $editor->get_error_tab_keys() );
	}

	public function test_get_error_tab_keys_falls_back_to_both_subtabs_for_legacy_transient(): void {
		// Only the legacy flat-error transient is present (no routing companion)
		// → flag both sub-tabs so the error is never hidden.
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_transient' )->alias( function ( $key ) {
			return ( 'ffc_geofence_error_7' === $key ) ? array( 'bad geo' ) : false;
		} );

		$editor = new FormEditor();
		$this->assertSame( array( 'time', 'geolocation' ), $editor->get_error_tab_keys() );
	}

	public function test_get_error_tab_keys_empty_when_no_transients(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_transient' )->justReturn( false );

		$editor = new FormEditor();
		$this->assertSame( array(), $editor->get_error_tab_keys() );
	}

	// ==================================================================
	// ajax_generate_random_codes() — no permission
	// ==================================================================

	public function test_ajax_generate_codes_returns_error_without_permission(): void {
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( false );

		$editor = new FormEditor();
		try {
			$editor->ajax_generate_random_codes();
		} catch ( \RuntimeException $e ) {
			// Expected
		}

		$this->assertSame( 'error', $this->json_responses[0]['type'] );
	}

	public function test_ajax_generate_codes_denies_plain_editor(): void {
		// #739 escape closed: raw edit_posts no longer authorizes — the handler
		// requires ffc_manage_forms (or manage_options).
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->alias( function ( $cap ) {
			return 'edit_posts' === $cap;
		} );

		$editor = new FormEditor();
		try {
			$editor->ajax_generate_random_codes();
		} catch ( \RuntimeException $e ) {
			// Expected
		}

		$this->assertSame( 'error', $this->json_responses[0]['type'] );
	}

	// ==================================================================
	// ajax_generate_random_codes() — success
	// ==================================================================

	public function test_ajax_generate_codes_returns_codes(): void {
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		$_POST['qty'] = 3;

		$editor = new FormEditor();
		try {
			$editor->ajax_generate_random_codes();
		} catch ( \RuntimeException $e ) {
			// Expected
		}

		$this->assertSame( 'success', $this->json_responses[0]['type'] );
		$codes = $this->json_responses[0]['data']['codes'];
		// 3 codes with XXXX-XXXX format separated by newlines
		$this->assertSame( 2, substr_count( $codes, "\n" ) );
	}

	// ==================================================================
	// ajax_load_template() — no permission
	// ==================================================================

	public function test_ajax_load_template_returns_error_without_permission(): void {
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( false );

		$editor = new FormEditor();
		try {
			$editor->ajax_load_template();
		} catch ( \RuntimeException $e ) {
			// Expected
		}

		$this->assertSame( 'error', $this->json_responses[0]['type'] );
	}

	// ==================================================================
	// ajax_load_template() — no resolvable template (#1087)
	// ==================================================================

	/**
	 * The legacy `html/` by-filename path was removed in 6.23.0, so a request
	 * that does not carry a template id has nothing left to resolve.
	 *
	 * The three tests this replaces covered that path: an empty `filename`, a
	 * `filename` pointing at a missing file, and a successful read off disk.
	 * Only the first still describes reachable behaviour, and it no longer
	 * depends on `filename` at all.
	 */
	public function test_ajax_load_template_errors_without_a_template_id(): void {
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );

		$editor = new FormEditor();
		try {
			$editor->ajax_load_template();
		} catch ( \RuntimeException $e ) {
			// wp_send_json_* throws in the test harness.
			unset( $e );
		}

		$this->assertSame( 'error', $this->json_responses[0]['type'] );
	}

	public function test_ajax_load_template_ignores_a_legacy_filename_param(): void {
		// A cached admin page could still post the old param; it must not
		// resurrect a disk read, so the response is the same error.
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		$_POST['filename'] = 'default_certificate_1.html';

		$editor = new FormEditor();
		try {
			$editor->ajax_load_template();
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}

		$this->assertSame( 'error', $this->json_responses[0]['type'] );
	}

	// ==================================================================
	// ajax_load_template() — DB-backed pool by id (#865)
	// ==================================================================

	public function test_ajax_load_template_returns_pool_html_by_id(): void {
		// Primary path: a positive template_id resolves through the pool
		// reader (CertTemplateReader::get_html), exercised here via its real
		// get_post / get_post_meta reads.
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );

		$post            = new \WP_Post();
		$post->ID        = 5;
		$post->post_type = \FreeFormCertificate\Admin\CertTemplateCpt::POST_TYPE;
		Functions\when( 'get_post' )->justReturn( $post );
		// Differentiate the HTML body from the background-image meta so the
		// structured payload can be asserted per field.
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) {
				if ( \FreeFormCertificate\Admin\CertTemplateCpt::META_BG_IMAGE === $key ) {
					return 'https://example.com/bg.png';
				}
				if ( \FreeFormCertificate\Admin\CertTemplateCpt::META_BG_COLOR === $key ) {
					return '#f3e9d2';
				}
				return '<div>DB Template</div>';
			}
		);
		Functions\when( 'sanitize_hex_color' )->returnArg();

		$_POST['template_id'] = 5;

		$editor = new FormEditor();
		try {
			$editor->ajax_load_template();
		} catch ( \RuntimeException $e ) {
			// Expected — wp_send_json_* throws in the test double.
		}

		$this->assertSame( 'success', $this->json_responses[0]['type'] );
		// #865: structured payload carries the template's stored background image.
		$this->assertSame( '<div>DB Template</div>', $this->json_responses[0]['data']['html'] );
		$this->assertSame( 'https://example.com/bg.png', $this->json_responses[0]['data']['bg_image'] );
		$this->assertSame( '#f3e9d2', $this->json_responses[0]['data']['bg_color'], 'The page colour comes back with the model.' );
	}

	public function test_a_loaded_template_prints_its_field_defaults_instead_of_tokens(): void {
		// The form's own copy has no template fields, so a {{model:…}} token
		// would print as written; Load fills each with its default (#2624).
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'sanitize_hex_color' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => strtolower( (string) $v ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( (string) $v ) );
		Functions\when( 'esc_html' )->alias( static fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES ) );
		$post            = new \WP_Post();
		$post->ID        = 5;
		$post->post_type = \FreeFormCertificate\Admin\CertTemplateCpt::POST_TYPE;
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) {
				if ( \FreeFormCertificate\Core\CertificateTemplateLink::META_FIELDS === $key ) {
					return array(
						array( 'key' => 'place', 'label' => 'Place', 'type' => 'text', 'default' => 'San Diego' ),
						array( 'key' => 'workload', 'label' => 'Workload', 'type' => 'text', 'default' => '' ),
					);
				}
				if ( \FreeFormCertificate\Admin\CertTemplateCpt::META_HTML === $key ) {
					return '<p>Issued {{model:place}}, {{submission_date}} · {{model:workload}} · {{model:typo}} · {{signer1:name}}</p>';
				}
				return '';
			}
		);
		$_POST['template_id'] = 5;

		try {
			( new FormEditor() )->ajax_load_template();
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}

		$this->assertSame( 'success', $this->json_responses[0]['type'] );
		$this->assertSame(
			'<p>Issued San Diego, {{submission_date}} ·  · {{model:typo}} · {{signer1:name}}</p>',
			$this->json_responses[0]['data']['html'],
			'declared fields take their default, an empty default prints empty, an undeclared key and the other tokens stay'
		);
	}

	public function test_ajax_load_template_by_id_errors_when_not_in_pool(): void {
		// A positive id that is not a pool post → reader returns '' → error,
		// without ever falling through to the legacy filename path.
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_post' )->justReturn( null );

		$_POST['template_id'] = 999;

		$editor = new FormEditor();
		try {
			$editor->ajax_load_template();
		} catch ( \RuntimeException $e ) {
			// Expected.
		}

		$this->assertSame( 'error', $this->json_responses[0]['type'] );
	}

	// ==================================================================
	// ajax_save_template() — save current layout as a pool template (#865)
	// ==================================================================

	public function test_ajax_save_template_creates_pool_template(): void {
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'sanitize_text_field' )->returnArg();
		// wp_kses runs against the real HtmlPolicy allowlist; pass the body
		// through unchanged so we can assert on the stored id/label.
		Functions\when( 'wp_kses' )->alias( static fn( $html ) => $html );
		// CertTemplateWriter::create() → wp_insert_post + update_post_meta.
		Functions\when( 'wp_insert_post' )->justReturn( 55 );
		Functions\when( 'update_post_meta' )->justReturn( true );

		$_POST['title'] = 'My Model';
		$_POST['html']  = '<div>{{name}}</div>';

		$editor = new FormEditor();
		try {
			$editor->ajax_save_template();
		} catch ( \RuntimeException $e ) {
			// Expected.
		}

		$this->assertSame( 'success', $this->json_responses[0]['type'] );
		$this->assertSame( 55, $this->json_responses[0]['data']['id'] );
		$this->assertSame( 'My Model', $this->json_responses[0]['data']['label'] );
	}

	public function test_ajax_save_template_stores_background_image(): void {
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_kses' )->alias( static fn( $html ) => $html );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_insert_post' )->justReturn( 56 );
		$writes = array();
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$writes ) {
				$writes[ $key ] = $value;
				return true;
			}
		);

		$_POST['title']    = 'With BG';
		$_POST['html']     = '<div>{{name}}</div>';
		$_POST['bg_image'] = 'https://example.com/bg.png';

		$editor = new FormEditor();
		try {
			$editor->ajax_save_template();
		} catch ( \RuntimeException $e ) {
			// Expected.
		}

		$this->assertSame( 'success', $this->json_responses[0]['type'] );
		$this->assertSame(
			'https://example.com/bg.png',
			$writes[ \FreeFormCertificate\Admin\CertTemplateCpt::META_BG_IMAGE ]
		);
	}

	public function test_ajax_save_template_stores_the_page_colour_normalised(): void {
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_kses' )->alias( static fn( $html ) => $html );
		Functions\when( 'sanitize_hex_color' )->alias( static fn( $v ) => 1 === preg_match( '/^#[0-9a-f]{6}$/i', (string) $v ) ? $v : null );
		Functions\when( 'wp_insert_post' )->justReturn( 57 );
		$writes = array();
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$writes ) {
				$writes[ $key ] = $value;
				return true;
			}
		);

		$_POST['title']    = 'Coloured';
		$_POST['html']     = '<div>{{name}}</div>';
		$_POST['bg_color'] = '#0a3d62';

		try {
			( new FormEditor() )->ajax_save_template();
		} catch ( \RuntimeException $e ) {
			// Expected.
		}
		$this->assertSame( '#0a3d62', $writes[ \FreeFormCertificate\Admin\CertTemplateCpt::META_BG_COLOR ] );

		$writes            = array();
		$_POST['bg_color'] = 'red; x';
		try {
			( new FormEditor() )->ajax_save_template();
		} catch ( \RuntimeException $e ) {
			// Expected.
		}
		$this->assertSame( '#ffffff', $writes[ \FreeFormCertificate\Admin\CertTemplateCpt::META_BG_COLOR ], 'A value that is not a colour is stored as the default.' );
	}

	public function test_ajax_save_template_denies_without_permission(): void {
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( false );

		$_POST['title'] = 'X';
		$_POST['html']  = '<div>x</div>';

		$editor = new FormEditor();
		try {
			$editor->ajax_save_template();
		} catch ( \RuntimeException $e ) {
			// Expected.
		}

		$this->assertSame( 'error', $this->json_responses[0]['type'] );
	}

	public function test_ajax_save_template_errors_on_empty_title(): void {
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'sanitize_text_field' )->returnArg();

		$_POST['title'] = '';
		$_POST['html']  = '<div>x</div>';

		$editor = new FormEditor();
		try {
			$editor->ajax_save_template();
		} catch ( \RuntimeException $e ) {
			// Expected.
		}

		$this->assertSame( 'error', $this->json_responses[0]['type'] );
	}
}
