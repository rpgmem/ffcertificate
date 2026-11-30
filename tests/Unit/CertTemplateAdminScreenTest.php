<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Admin\CertTemplateAdminScreen;
use FreeFormCertificate\Admin\CertTemplateCpt;
use FreeFormCertificate\Admin\CertTemplateEditor;
use FreeFormCertificate\Admin\CertTemplatePreview;
use FreeFormCertificate\Admin\CertTemplateVisualCopy;

/**
 * Tests for the pool management list-table screen (#865).
 *
 * @covers \FreeFormCertificate\Admin\CertTemplateAdminScreen
 * @covers \FreeFormCertificate\Admin\CertTemplateEditor
 * @covers \FreeFormCertificate\Admin\CertTemplatePreview
 * @covers \FreeFormCertificate\Admin\CertTemplateVisualCopy
 */
class CertTemplateAdminScreenTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// Shared scripts are enqueued through AssetRegistry, which registers
		// them first; false is WordPress's answer for a handle already
		// registered, so nothing is localized twice (#1931).
		Functions\when( 'wp_register_script' )->justReturn( false );
		// SettingsReader reads the required certificate tags (#1734).
		Functions\when( 'get_option' )->justReturn( array() );
		class_exists( '\\FreeFormCertificate\\Admin\\CertTemplateAdminScreen' );

		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'wp_nonce_url' )->alias( static fn( $url ) => $url );
		// render_edit_metabox marks a default's textarea readonly (#865 #11).
		Functions\when( 'wp_readonly' )->justReturn( null );
	}

	protected function tearDown(): void {
		unset( $_GET['post'], $_POST['ffc_cert_template_nonce'], $_POST['ffc_template_html'], $_POST['ffc_template_visible'], $_POST['ffc_template_bg_image'], $_POST['ffc_template_editor'], $_POST['ffc_template_layout'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	private function pool_post( int $id ): \WP_Post {
		$post            = new \WP_Post();
		$post->ID        = $id;
		$post->post_type = CertTemplateCpt::POST_TYPE;
		return $post;
	}

	public function test_columns_inserts_type_and_visible_after_title(): void {
		$screen = new CertTemplateAdminScreen();
		$out    = $screen->columns(
			array(
				'cb'    => '<input />',
				'title' => 'Title',
				'date'  => 'Date',
			)
		);

		$keys = array_keys( $out );
		$this->assertSame(
			array( 'cb', 'title', 'ffc_category', 'ffc_type', 'ffc_visible', 'date' ),
			$keys,
			'Category + Type + Visible columns sit immediately after the title, date stays last'
		);
	}

	public function test_render_column_type_reports_default_vs_custom(): void {
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => ( CertTemplateCpt::META_IS_DEFAULT === $key && 1 === $id ) ? '1' : ''
		);
		$screen = new CertTemplateAdminScreen();

		$this->assertSame( 'Default', $this->capture( fn() => $screen->render_column( 'ffc_type', 1 ) ) );
		$this->assertSame( 'Custom', $this->capture( fn() => $screen->render_column( 'ffc_type', 2 ) ) );
	}

	public function test_render_column_category_reports_kind(): void {
		// #945: the Category column reports the template kind.
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => ( CertTemplateCpt::META_KIND === $key && 1 === $id )
				? CertTemplateCpt::KIND_APPOINTMENT_RECEIPT
				: ''
		);
		$screen = new CertTemplateAdminScreen();

		$this->assertSame( 'Appointment receipt', $this->capture( fn() => $screen->render_column( 'ffc_category', 1 ) ) );
		// Absent kind meta reports the certificate category.
		$this->assertSame( 'Certificate', $this->capture( fn() => $screen->render_column( 'ffc_category', 2 ) ) );
	}

	public function test_render_column_visible_reflects_meta(): void {
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => ( CertTemplateCpt::META_VISIBLE === $key && 1 === $id ) ? '1' : ''
		);
		$screen = new CertTemplateAdminScreen();

		$this->assertSame( 'Visible', $this->capture( fn() => $screen->render_column( 'ffc_visible', 1 ) ) );
		$this->assertSame( 'Hidden', $this->capture( fn() => $screen->render_column( 'ffc_visible', 2 ) ) );
	}

	public function test_row_actions_adds_toggle_for_manager(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_post_meta' )->justReturn( '1' ); // visible → "Hide"
		$screen = new CertTemplateAdminScreen();

		$actions = $screen->row_actions( array( 'edit' => 'e' ), $this->pool_post( 7 ) );

		$this->assertArrayHasKey( 'ffc_toggle_visibility', $actions );
		$this->assertStringContainsString( 'Hide', $actions['ffc_toggle_visibility'] );
	}

	public function test_row_actions_removes_delete_for_defaults(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		// META_IS_DEFAULT → '1' so the row is a shipped default; visible flag '1'.
		Functions\when( 'get_post_meta' )->justReturn( '1' );
		$screen = new CertTemplateAdminScreen();

		$actions = $screen->row_actions(
			array(
				'edit'   => 'e',
				'trash'  => 't',
				'delete' => 'd',
			),
			$this->pool_post( 3 )
		);

		$this->assertArrayNotHasKey( 'trash', $actions );
		$this->assertArrayNotHasKey( 'delete', $actions );
	}

	public function test_row_actions_no_toggle_without_manage_cap(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'get_post_meta' )->justReturn( '' ); // not a default
		$screen = new CertTemplateAdminScreen();

		$actions = $screen->row_actions( array( 'edit' => 'e' ), $this->pool_post( 7 ) );

		$this->assertArrayNotHasKey( 'ffc_toggle_visibility', $actions );
	}

	public function test_row_actions_ignores_other_post_types(): void {
		$screen           = new CertTemplateAdminScreen();
		$other            = new \WP_Post();
		$other->ID        = 1;
		$other->post_type = 'page';

		$actions = $screen->row_actions( array( 'edit' => 'e' ), $other );
		$this->assertSame( array( 'edit' => 'e' ), $actions );
	}

	public function test_handle_toggle_denies_without_cap(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_die' )->alias(
			static function () {
				throw new \RuntimeException( 'wp_die' );
			}
		);

		$screen = new CertTemplateAdminScreen();
		$this->expectException( \RuntimeException::class );
		$screen->handle_toggle_visibility();
	}

	public function test_handle_toggle_flips_visibility(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'get_post' )->justReturn( $this->pool_post( 5 ) );
		// Currently visible → the handler should flip it to hidden ('0').
		Functions\when( 'get_post_meta' )->justReturn( '1' );

		$written = array();
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$written ) {
				$written[] = array( $id, $key, $value );
				return true;
			}
		);
		// Stop before the terminal exit by throwing from the redirect.
		Functions\when( 'wp_safe_redirect' )->alias(
			static function () {
				throw new \RuntimeException( 'redirect' );
			}
		);

		$_GET['post'] = '5';
		$screen       = new CertTemplateAdminScreen();

		try {
			$screen->handle_toggle_visibility();
		} catch ( \RuntimeException $e ) {
			// Expected — the redirect double throws in place of exit.
		}

		$this->assertContains( array( 5, CertTemplateCpt::META_VISIBLE, '0' ), $written );
	}

	public function test_ajax_toggle_denies_without_cap(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_send_json_error' )->alias(
			static function () {
				throw new \RuntimeException( 'json_error' );
			}
		);

		$this->expectException( \RuntimeException::class );
		( new CertTemplateAdminScreen() )->ajax_toggle_visibility();
	}

	public function test_ajax_toggle_sets_visibility_and_returns_success(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'get_post' )->justReturn( $this->pool_post( 9 ) );

		$written = array();
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$written ) {
				$written[] = array( $id, $key, $value );
				return true;
			}
		);
		$payload = null;
		Functions\when( 'wp_send_json_success' )->alias(
			static function ( $data ) use ( &$payload ) {
				$payload = $data;
				throw new \RuntimeException( 'json_success' );
			}
		);

		$_POST['post_id'] = '9';
		$_POST['visible'] = '1';

		try {
			( new CertTemplateAdminScreen() )->ajax_toggle_visibility();
		} catch ( \RuntimeException $e ) {
			// Expected — wp_send_json_success throws in place of the terminal exit.
		}

		$this->assertContains( array( 9, CertTemplateCpt::META_VISIBLE, '1' ), $written );
		$this->assertSame( array( 'visible' => true ), $payload );

		unset( $_POST['post_id'], $_POST['visible'] );
	}

	// ==================================================================
	// Edit-screen metabox (#865)
	// ==================================================================

	public function test_add_edit_metabox_registers_body_and_options_boxes(): void {
		$captured = array();
		Functions\when( 'add_meta_box' )->alias(
			static function ( $id, $title, $cb, $screen, $context = 'advanced' ) use ( &$captured ) {
				$captured[] = array( $id, $screen, $context );
			}
		);
		Functions\when( 'get_post_meta' )->justReturn( '' ); // not a default → no box removal
		Functions\expect( 'remove_meta_box' )->never();

		( new CertTemplateAdminScreen() )->add_edit_metabox( $this->pool_post( 5 ) );

		$this->assertCount( 2, $captured );
		// The body editor box (normal context) + the sidebar options box (side).
		$this->assertSame( 'ffc_cert_template_body', $captured[0][0] );
		$this->assertSame( CertTemplateCpt::POST_TYPE, $captured[0][1] );
		$this->assertSame( 'normal', $captured[0][2] );
		$this->assertSame( 'ffc_cert_template_options', $captured[1][0] );
		$this->assertSame( 'side', $captured[1][2] );
	}

	public function test_add_edit_metabox_removes_publish_box_for_default(): void {
		Functions\when( 'add_meta_box' )->justReturn( null );
		Functions\when( 'get_post_meta' )->justReturn( '1' ); // META_IS_DEFAULT → default

		$removed = array();
		Functions\when( 'remove_meta_box' )->alias(
			static function ( $id ) use ( &$removed ) {
				$removed[] = $id;
			}
		);

		( new CertTemplateAdminScreen() )->add_edit_metabox( $this->pool_post( 7 ) );

		// A shipped default drops the Publish/Update box (nothing but the toggle
		// is editable, and the toggle autosaves over AJAX).
		$this->assertContains( 'submitdiv', $removed );
	}

	public function test_render_edit_metabox_outputs_editor_bg_field_and_image_tools(): void {
		Functions\when( 'esc_html_e' )->alias( static fn( $t ) => print( $t ) );
		Functions\when( 'esc_textarea' )->returnArg();
		Functions\when( 'wp_nonce_field' )->alias( static fn() => print( '<input name="ffc_cert_template_nonce" />' ) );
		// Non-default (META_IS_DEFAULT is not '1') → editable, so the image
		// toolbar + editable bg field render.
		Functions\when( 'get_post_meta' )->justReturn( '<div>Body</div>' );

		$html = $this->capture(
			fn() => ( new CertTemplateEditor() )->render_edit_metabox( $this->pool_post( 5 ) )
		);

		$this->assertStringContainsString( 'name="ffc_template_html"', $html );
		$this->assertStringContainsString( '<div>Body</div>', $html );
		$this->assertStringContainsString( 'name="ffc_template_bg_image"', $html );
		$this->assertStringContainsString( 'id="ffc_btn_media_lib"', $html );
		$this->assertStringContainsString( 'id="ffc_btn_insert_image"', $html );
		$this->assertStringContainsString( 'name="ffc_cert_template_nonce"', $html );
		// The visibility control moved out of the body box into the sidebar box.
		$this->assertStringNotContainsString( 'name="ffc_template_visible"', $html );
	}

	public function test_render_edit_metabox_warns_about_a_font_the_site_lacks(): void {
		Functions\when( 'esc_html_e' )->alias( static fn( $t ) => print( $t ) );
		Functions\when( 'esc_textarea' )->returnArg();
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( '_n' )->alias( static fn( $single, $plural, $number ) => 1 === $number ? $single : $plural );
		Functions\when( 'post_type_exists' )->justReturn( false );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_is_block_theme' )->justReturn( false );
		\FreeFormCertificate\Core\CertificateFonts::reset();
		Functions\when( 'get_post_meta' )->justReturn( '<p style="font-family: Lobster, Georgia, serif">Body</p>' );

		$html = $this->capture(
			fn() => ( new CertTemplateEditor() )->render_edit_metabox( $this->pool_post( 5 ) )
		);

		$this->assertStringContainsString( 'ffc-template-fonts-missing', $html, 'A font the site lacks is named above the editor (#2573).' );
		$this->assertStringContainsString( '<strong>Lobster</strong>', $html );
		$this->assertLessThan( strpos( $html, 'name="ffc_template_html"' ), strpos( $html, 'ffc-template-fonts-missing' ) );
	}

	public function test_render_options_metabox_outputs_visibility_toggle(): void {
		Functions\when( 'esc_html_e' )->alias( static fn( $t ) => print( $t ) );
		Functions\when( 'checked' )->justReturn( 'checked' );
		Functions\when( 'get_post_meta' )->justReturn( '1' );

		$html = $this->capture(
			fn() => ( new CertTemplateAdminScreen() )->render_options_metabox( $this->pool_post( 5 ) )
		);

		$this->assertStringContainsString( 'name="ffc_template_visible"', $html );
		$this->assertStringContainsString( 'class="ffc-control-toggle ffc-control-toggle-mark"', $html, 'The hand-built toggle carries the default mark (#1873).' );
	}

	public function test_save_edit_metabox_persists_html_and_visibility(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_verify_nonce' )->justReturn( true );
		Functions\when( 'wp_kses' )->alias( static fn( $html ) => $html );
		Functions\when( 'get_post' )->justReturn( $this->pool_post( 5 ) );
		// A non-default template (is_default reads META_IS_DEFAULT): '' → editable.
		Functions\when( 'get_post_meta' )->justReturn( '' );

		$written = array();
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$written ) {
				$written[] = array( $id, $key, $value );
				return true;
			}
		);

		$_POST['ffc_cert_template_nonce'] = 'n';
		$_POST['ffc_template_html']       = '<div>New body</div>';
		$_POST['ffc_template_visible']    = '1';

		( new CertTemplateEditor() )->save_edit_metabox( 5, $this->pool_post( 5 ) );

		$this->assertContains( array( 5, CertTemplateCpt::META_HTML, '<div>New body</div>' ), $written );
		$this->assertContains( array( 5, CertTemplateCpt::META_VISIBLE, '1' ), $written );
	}

	public function test_save_edit_metabox_persists_background_image(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_verify_nonce' )->justReturn( true );
		Functions\when( 'wp_kses' )->alias( static fn( $html ) => $html );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'get_post' )->justReturn( $this->pool_post( 5 ) );
		// Non-default → editable.
		Functions\when( 'get_post_meta' )->justReturn( '' );

		$written = array();
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$written ) {
				$written[] = array( $id, $key, $value );
				return true;
			}
		);

		$_POST['ffc_cert_template_nonce'] = 'n';
		$_POST['ffc_template_html']       = '<div>Body</div>';
		$_POST['ffc_template_bg_image']   = 'https://example.com/bg.png';

		( new CertTemplateEditor() )->save_edit_metabox( 5, $this->pool_post( 5 ) );

		$this->assertContains( array( 5, CertTemplateCpt::META_BG_IMAGE, 'https://example.com/bg.png' ), $written );
	}

	public function test_save_edit_metabox_stamps_the_add_new_kind_preset(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_verify_nonce' )->justReturn( true );
		Functions\when( 'wp_kses' )->alias( static fn( $html ) => $html );
		Functions\when( 'get_post' )->justReturn( $this->pool_post( 5 ) );
		Functions\when( 'get_post_meta' )->justReturn( '' );

		$written = array();
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$written ) {
				$written[] = array( $id, $key, $value );
				return true;
			}
		);

		$_POST['ffc_cert_template_nonce'] = 'n';
		$_POST['ffc_template_html']       = '<div>Body</div>';
		$_POST['ffc_template_kind']       = CertTemplateCpt::KIND_APPOINTMENT_RECEIPT;

		( new CertTemplateEditor() )->save_edit_metabox( 5, $this->pool_post( 5 ) );

		$this->assertContains( array( 5, CertTemplateCpt::META_KIND, CertTemplateCpt::KIND_APPOINTMENT_RECEIPT ), $written );

		unset( $_POST['ffc_template_kind'] );
	}

	public function test_save_edit_metabox_ignores_an_unknown_kind_preset(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_verify_nonce' )->justReturn( true );
		Functions\when( 'wp_kses' )->alias( static fn( $html ) => $html );
		Functions\when( 'get_post' )->justReturn( $this->pool_post( 5 ) );
		Functions\when( 'get_post_meta' )->justReturn( '' );

		$written = array();
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$written ) {
				$written[] = array( $id, $key, $value );
				return true;
			}
		);

		$_POST['ffc_cert_template_nonce'] = 'n';
		$_POST['ffc_template_html']       = '<div>Body</div>';
		$_POST['ffc_template_kind']       = 'bogus';

		( new CertTemplateEditor() )->save_edit_metabox( 5, $this->pool_post( 5 ) );

		foreach ( $written as $w ) {
			$this->assertNotSame( CertTemplateCpt::META_KIND, $w[1] );
		}

		unset( $_POST['ffc_template_kind'] );
	}

	public function test_save_edit_metabox_bails_on_bad_nonce(): void {
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_verify_nonce' )->justReturn( false );

		$updated = false;
		Functions\when( 'update_post_meta' )->alias(
			static function () use ( &$updated ) {
				$updated = true;
				return true;
			}
		);

		$_POST['ffc_cert_template_nonce'] = 'bad';
		( new CertTemplateEditor() )->save_edit_metabox( 5, $this->pool_post( 5 ) );

		$this->assertFalse( $updated, 'no write on an invalid nonce' );
	}

	public function test_save_edit_metabox_ignores_other_post_types(): void {
		$updated = false;
		Functions\when( 'update_post_meta' )->alias(
			static function () use ( &$updated ) {
				$updated = true;
				return true;
			}
		);

		$other            = new \WP_Post();
		$other->ID        = 9;
		$other->post_type = 'page';
		( new CertTemplateEditor() )->save_edit_metabox( 9, $other );

		$this->assertFalse( $updated );
	}

	// ==================================================================
	// Default templates are read-only (#865 decision #11)
	// ==================================================================

	public function test_protect_default_caps_denies_delete_of_default(): void {
		Functions\when( 'get_post' )->justReturn( $this->pool_post( 5 ) );
		Functions\when( 'get_post_meta' )->justReturn( '1' ); // META_IS_DEFAULT → default

		$out = ( new CertTemplateAdminScreen() )->protect_default_caps(
			array( 'ffc_manage_forms' ),
			'delete_post',
			1,
			array( 5 )
		);

		$this->assertSame( array( 'do_not_allow' ), $out );
	}

	public function test_protect_default_caps_allows_delete_of_user_template(): void {
		Functions\when( 'get_post' )->justReturn( $this->pool_post( 6 ) );
		Functions\when( 'get_post_meta' )->justReturn( '' ); // not a default

		$out = ( new CertTemplateAdminScreen() )->protect_default_caps(
			array( 'ffc_manage_forms' ),
			'delete_post',
			1,
			array( 6 )
		);

		$this->assertSame( array( 'ffc_manage_forms' ), $out );
	}

	public function test_protect_default_caps_ignores_non_delete_caps(): void {
		$out = ( new CertTemplateAdminScreen() )->protect_default_caps(
			array( 'ffc_manage_forms' ),
			'edit_post',
			1,
			array( 5 )
		);

		$this->assertSame( array( 'ffc_manage_forms' ), $out );
	}

	public function test_preserve_default_title_restores_shipped_title(): void {
		Functions\when( 'get_post_meta' )->justReturn( '1' ); // is_default true
		Functions\when( 'get_post_field' )->justReturn( 'Certificate model 1' );
		Functions\when( 'wp_slash' )->returnArg();

		$data = ( new CertTemplateAdminScreen() )->preserve_default_title(
			array( 'post_type' => CertTemplateCpt::POST_TYPE, 'post_title' => 'Renamed!' ),
			array( 'ID' => 5 )
		);

		$this->assertSame( 'Certificate model 1', $data['post_title'] );
	}

	public function test_preserve_default_title_leaves_user_template_untouched(): void {
		Functions\when( 'get_post_meta' )->justReturn( '' ); // not a default

		$data = ( new CertTemplateAdminScreen() )->preserve_default_title(
			array( 'post_type' => CertTemplateCpt::POST_TYPE, 'post_title' => 'My new name' ),
			array( 'ID' => 6 )
		);

		$this->assertSame( 'My new name', $data['post_title'] );
	}

	public function test_save_edit_metabox_skips_html_for_default(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_verify_nonce' )->justReturn( true );
		Functions\when( 'wp_kses' )->alias( static fn( $html ) => $html );
		Functions\when( 'get_post' )->justReturn( $this->pool_post( 5 ) );
		Functions\when( 'get_post_meta' )->justReturn( '1' ); // is_default true

		$written = array();
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$written ) {
				$written[] = array( $id, $key, $value );
				return true;
			}
		);

		$_POST['ffc_cert_template_nonce'] = 'n';
		$_POST['ffc_template_html']       = '<div>hacked default</div>';
		$_POST['ffc_template_visible']    = '1';

		( new CertTemplateEditor() )->save_edit_metabox( 5, $this->pool_post( 5 ) );

		$keys = array_map( static fn( $w ) => $w[1], $written );
		$this->assertNotContains( CertTemplateCpt::META_HTML, $keys, 'a default HTML is never overwritten' );
		$this->assertNotContains( CertTemplateCpt::META_BG_IMAGE, $keys, 'a default background is never overwritten' );
		$this->assertContains( CertTemplateCpt::META_VISIBLE, $keys, 'visibility still applies to a default' );
	}

	public function test_render_edit_metabox_marks_default_readonly(): void {
		Functions\when( 'esc_html_e' )->alias( static fn( $t ) => print( $t ) );
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_textarea' )->returnArg();
		Functions\when( 'checked' )->justReturn( '' );
		Functions\when( 'wp_readonly' )->alias( static fn( $a ) => $a ? print( 'readonly' ) : null );
		Functions\when( 'wp_nonce_field' )->justReturn( null );
		Functions\when( 'get_post_meta' )->justReturn( '1' ); // is_default true

		$html = $this->capture(
			fn() => ( new CertTemplateEditor() )->render_edit_metabox( $this->pool_post( 5 ) )
		);

		$this->assertStringContainsString( 'readonly', $html );
		$this->assertStringContainsString( 'read-only', $html );
	}

	// ==================================================================
	// Management actions: Duplicate / Export / Restore defaults (#865)
	// ==================================================================

	public function test_row_actions_adds_duplicate_and_export_for_manager(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_post_meta' )->justReturn( '1' );
		$screen = new CertTemplateAdminScreen();

		$actions = $screen->row_actions( array( 'edit' => 'e' ), $this->pool_post( 7 ) );

		$this->assertArrayHasKey( 'ffc_duplicate', $actions );
		$this->assertArrayHasKey( 'ffc_export', $actions );
		$this->assertStringContainsString( 'Duplicate', $actions['ffc_duplicate'] );
		$this->assertStringContainsString( 'Export', $actions['ffc_export'] );
	}

	public function test_handle_duplicate_creates_copy_and_redirects(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'check_admin_referer' )->justReturn( true );

		$src             = $this->pool_post( 5 );
		$src->post_title = 'My Template';
		Functions\when( 'get_post' )->justReturn( $src );
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => \FreeFormCertificate\Admin\CertTemplateCpt::META_BG_COLOR === $key ? '#0a3d62' : '<div>Body</div>'
		);

		// CertTemplateWriter::create → wp_insert_post + update_post_meta.
		$created_title = null;
		Functions\when( 'wp_insert_post' )->alias(
			static function ( $arr ) use ( &$created_title ) {
				$created_title = $arr['post_title'];
				return 99;
			}
		);
		$copied = array();
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$copied ) {
				$copied[ $key ] = $value;
				return true;
			}
		);

		$redirected = null;
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( $url ) use ( &$redirected ) {
				$redirected = $url;
				throw new \RuntimeException( 'redirect' );
			}
		);

		$_GET['post'] = '5';
		try {
			( new CertTemplateAdminScreen() )->handle_duplicate();
		} catch ( \RuntimeException $e ) {
			// Expected — the redirect throws in place of exit.
		}

		$this->assertSame( 'My Template (copy)', $created_title );
		$this->assertSame( '#0a3d62', $copied[ \FreeFormCertificate\Admin\CertTemplateCpt::META_BG_COLOR ], 'The copy keeps the page colour.' );
		$this->assertStringContainsString( 'post=99', (string) $redirected );
	}

	public function test_handle_export_emits_download(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'sanitize_file_name' )->alias( static fn( $s ) => strtolower( str_replace( ' ', '-', (string) $s ) ) );

		$post             = $this->pool_post( 5 );
		$post->post_title = 'My Template';
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_meta' )->justReturn( '<div>Body</div>' );

		$_GET['post'] = '5';
		$screen       = new TestableCertTemplateAdminScreen();
		try {
			$screen->handle_export();
		} catch ( \RuntimeException $e ) {
			// Expected — emit_download override throws in place of header()/exit.
		}

		$this->assertSame( 'my-template.html', $screen->emitted_filename );
		$this->assertSame( '<div>Body</div>', $screen->emitted_body );
	}

	public function test_handle_restore_denies_without_cap(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_die' )->alias(
			static function () {
				throw new \RuntimeException( 'wp_die' );
			}
		);

		$this->expectException( \RuntimeException::class );
		( new CertTemplateAdminScreen() )->handle_restore_defaults();
	}

	public function test_render_restore_button_only_on_our_cpt_for_manager(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$screen = new CertTemplateAdminScreen();

		$out = $this->capture( fn() => $screen->render_restore_button( CertTemplateCpt::POST_TYPE ) );
		$this->assertStringContainsString( 'Restore defaults', $out );
		$this->assertStringContainsString( 'class="ffc-btn ffc-btn-caution ffc-icon-restore"', $out );

		$other = $this->capture( fn() => $screen->render_restore_button( 'page' ) );
		$this->assertSame( '', $other );
	}

	public function test_render_restore_button_hidden_without_cap(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$screen = new CertTemplateAdminScreen();

		$out = $this->capture( fn() => $screen->render_restore_button( CertTemplateCpt::POST_TYPE ) );
		$this->assertSame( '', $out );
	}

	public function test_render_options_metabox_new_template_defaults_visible(): void {
		// The visibility toggle lives in the sidebar "Template options" metabox
		// (moved out of the HTML-body metabox); assert its default-visible state
		// for a new auto-draft there.
		Functions\when( 'esc_html_e' )->alias( static fn( $t ) => print( $t ) );
		Functions\when( 'get_post_meta' )->justReturn( '' ); // no stored visibility yet
		Functions\when( 'checked' )->alias(
			static function ( $a, $b = true ) {
				// phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- mirrors WP core checked() loose comparison.
				return print( $a == $b ? 'checked' : '' );
			}
		);

		$new              = $this->pool_post( 0 );
		$new->post_status = 'auto-draft';

		$html = $this->capture(
			fn() => ( new CertTemplateAdminScreen() )->render_options_metabox( $new )
		);

		$this->assertStringContainsString( 'checked', $html, 'a new (auto-draft) template is visible by default' );
	}

	// ==================================================================
	// Sample-data preview (#865)
	// ==================================================================

	public function test_row_actions_adds_preview_even_for_view_only(): void {
		// View-only (no manage cap): toggle/duplicate/export are skipped, but the
		// read-only Preview link is still present.
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'get_post_meta' )->justReturn( '' ); // not a default
		$screen = new CertTemplateAdminScreen();

		$actions = $screen->row_actions( array( 'edit' => 'e' ), $this->pool_post( 7 ) );

		$this->assertArrayHasKey( 'ffc_preview', $actions );
		$this->assertStringContainsString( 'ffc-template-preview', $actions['ffc_preview'] );
		$this->assertArrayNotHasKey( 'ffc_toggle_visibility', $actions );
		$this->assertArrayNotHasKey( 'ffc_duplicate', $actions );
	}

	public function test_handle_preview_renders_sample_and_emits(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'check_admin_referer' )->justReturn( true );

		$post             = $this->pool_post( 5 );
		$post->post_title = 'My Template';
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => \FreeFormCertificate\Admin\CertTemplateCpt::META_BG_IMAGE === $key ? '' : '<div>Body</div>'
		);

		$_GET['post'] = '5';
		$screen       = new TestableCertTemplatePreview();
		try {
			$screen->handle_preview();
		} catch ( \RuntimeException $e ) {
			// Expected — emit_preview_page override throws in place of header()/exit.
		}

		$this->assertSame( 'My Template', $screen->preview_title );
		// Inside the PDF's own layers, so it takes their text styles (#2598).
		$this->assertSame( '<div class="ffc-pdf-wrapper"><div class="ffc-pdf-content"><rendered><div>Body</div></rendered></div></div>', $screen->preview_body );
	}

	public function test_handle_preview_places_the_background_behind_the_body(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'esc_url' )->returnArg();

		$post             = $this->pool_post( 5 );
		$post->post_title = 'My Template';
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => \FreeFormCertificate\Admin\CertTemplateCpt::META_BG_IMAGE === $key
				? 'https://example.test/bg.png'
				: '<div>Body</div>'
		);

		$_GET['post'] = '5';
		$screen       = new TestableCertTemplatePreview();
		try {
			$screen->handle_preview();
		} catch ( \RuntimeException $e ) {
			// Expected — emit_preview_page override throws in place of header()/exit.
		}

		$this->assertStringContainsString( 'src="https://example.test/bg.png"', $screen->preview_body );
		$this->assertStringContainsString( '<rendered><div>Body</div></rendered>', $screen->preview_body );
	}

	public function test_handle_preview_denies_without_view_cap(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_die' )->alias(
			static function () {
				throw new \RuntimeException( 'wp_die' );
			}
		);

		$this->expectException( \RuntimeException::class );
		( new CertTemplatePreview() )->handle_preview();
	}

	public function test_enqueue_preview_assets_gated_to_pool_list(): void {
		$enqueued = array();
		Functions\when( 'wp_enqueue_script' )->alias(
			static function ( $handle ) use ( &$enqueued ) {
				$enqueued[] = $handle;
			}
		);
		Functions\when( 'wp_localize_script' )->justReturn( true );
		$styles = array();
		Functions\when( 'wp_enqueue_style' )->alias(
			static function ( $handle ) use ( &$styles ) {
				$styles[] = $handle;
			}
		);
		Functions\when( 'get_option' )->justReturn( array( 'dark_mode' => 'on' ) );
		// CertificateFonts::installed() calls post_type_exists() once
		// get_posts exists, which an earlier test may have left defined, so
		// the branch is chosen here rather than inherited (#3070).
		Functions\when( 'post_type_exists' )->justReturn( false );

		// Wrong hook → never reaches the screen check, no enqueue.
		( new CertTemplatePreview() )->enqueue_preview_assets( 'post.php' );
		$this->assertSame( array(), $enqueued );

		// Right hook + our CPT screen → enqueues the overlay script.
		$screen            = new \WP_Screen();
		$screen->post_type = CertTemplateCpt::POST_TYPE;
		Functions\when( 'get_current_screen' )->justReturn( $screen );

		( new CertTemplatePreview() )->enqueue_preview_assets( 'edit.php' );
		$this->assertContains( 'ffc-cert-template-preview', $enqueued );

		// The list is a post screen AdminAssetsManager never reaches, so it
		// brings the palette and the dark-mode toggle itself.
		$this->assertContains( 'ffc-common', $styles );
		$this->assertContains( 'ffc-dark-mode', $enqueued );
	}

	public function test_enqueue_edit_assets_mounts_code_editor_on_edit_screen(): void {
		$scripts = array();
		Functions\when( 'wp_enqueue_style' )->justReturn( true );
		Functions\when( 'wp_enqueue_media' )->justReturn( true ); // image-tools path (non-default) mounts wp.media.
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' ); // ffcAjax localization in enqueue_image_tools().
		Functions\when( 'wp_enqueue_script' )->alias(
			static function ( $handle ) use ( &$scripts ) {
				$scripts[] = $handle;
				return true;
			}
		);
		Functions\when( 'wp_localize_script' )->justReturn( true );
		Functions\when( 'wp_enqueue_code_editor' )->justReturn( array( 'codemirror' => array() ) );
		Functions\when( 'get_option' )->justReturn( array( 'dark_mode' => 'on' ) );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) $v );
		Functions\when( 'get_post_meta' )->justReturn( '' ); // is_default → editable

		// Wrong screen base → returns early, nothing mounted.
		$wrong            = new \WP_Screen();
		$wrong->base      = 'edit';
		$wrong->post_type = CertTemplateCpt::POST_TYPE;
		Functions\when( 'get_current_screen' )->justReturn( $wrong );
		( new CertTemplateEditor() )->enqueue_edit_assets();
		$this->assertNotContains( 'ffc-admin-code-editor', $scripts );

		// The CPT edit screen (post base + our CPT) mounts the shared editor.
		$_GET['post']      = 5;
		$screen            = new \WP_Screen();
		$screen->base      = 'post';
		$screen->post_type = CertTemplateCpt::POST_TYPE;
		Functions\when( 'get_current_screen' )->justReturn( $screen );
		( new CertTemplateEditor() )->enqueue_edit_assets();
		$this->assertContains( 'ffc-admin-code-editor', $scripts );
		$this->assertContains( 'ffc-dark-mode', $scripts );
	}

	// ==================================================================
	// Refusals, not-found paths and the remaining render branches
	// ==================================================================

	/**
	 * Make wp_die() throw so a refusal stops the handler like the real exit.
	 */
	private function die_throws(): void {
		Functions\when( 'wp_die' )->alias(
			static function ( $message = '' ) {
				throw new \RuntimeException( 'wp_die: ' . $message );
			}
		);
	}

	/**
	 * Run a handler expected to stop through wp_die()/redirect and return the message.
	 */
	private function stop_message( callable $fn ): string {
		try {
			$fn();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		return '';
	}

	public function test_columns_appends_the_custom_columns_when_title_is_absent(): void {
		$out = ( new CertTemplateAdminScreen() )->columns( array( 'cb' => '<input />', 'date' => 'Date' ) );

		$this->assertSame( array( 'cb', 'date', 'ffc_category', 'ffc_type', 'ffc_visible' ), array_keys( $out ) );
	}

	public function test_render_column_category_reports_record_kind(): void {
		Functions\when( 'get_post_meta' )->justReturn( CertTemplateCpt::KIND_RECORD );

		$this->assertSame( 'Record', $this->capture( fn() => ( new CertTemplateAdminScreen() )->render_column( 'ffc_category', 4 ) ) );
	}

	public function test_render_column_ignores_unknown_columns(): void {
		Functions\expect( 'get_post_meta' )->never();

		$this->assertSame( '', $this->capture( fn() => ( new CertTemplateAdminScreen() )->render_column( 'date', 4 ) ) );
	}

	public function test_ajax_toggle_reports_not_found_for_a_foreign_post(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		$page            = new \WP_Post();
		$page->ID        = 9;
		$page->post_type = 'page';
		Functions\when( 'get_post' )->justReturn( $page );
		Functions\expect( 'update_post_meta' )->never();

		$status = null;
		Functions\when( 'wp_send_json_error' )->alias(
			static function ( $data, $code ) use ( &$status ) {
				$status = $code;
				throw new \RuntimeException( 'json_error' );
			}
		);

		$_POST['post_id'] = '9';
		$this->stop_message( fn() => ( new CertTemplateAdminScreen() )->ajax_toggle_visibility() );
		unset( $_POST['post_id'] );

		$this->assertSame( 404, $status );
	}

	public function test_handle_duplicate_denies_without_cap(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'check_admin_referer' )->never();
		$this->die_throws();

		$this->assertStringContainsString( 'permission', $this->stop_message( fn() => ( new CertTemplateAdminScreen() )->handle_duplicate() ) );
	}

	public function test_handle_duplicate_dies_when_the_post_is_not_a_template(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'get_post' )->justReturn( null );
		Functions\expect( 'wp_insert_post' )->never();
		$this->die_throws();

		$_GET['post'] = '404';
		$this->assertStringContainsString( 'Template not found', $this->stop_message( fn() => ( new CertTemplateAdminScreen() )->handle_duplicate() ) );
	}

	public function test_handle_duplicate_falls_back_to_the_list_when_create_fails(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'get_post' )->justReturn( $this->pool_post( 5 ) );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		// wp_insert_post( …, true ) failing yields a WP_Error → create() returns 0.
		Functions\when( 'wp_insert_post' )->justReturn( new \WP_Error( 'db', 'fail' ) );

		$redirected = null;
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( $url ) use ( &$redirected ) {
				$redirected = $url;
				throw new \RuntimeException( 'redirect' );
			}
		);

		$_GET['post'] = '5';
		$this->stop_message( fn() => ( new CertTemplateAdminScreen() )->handle_duplicate() );

		$this->assertSame( 'edit.php?post_type=' . CertTemplateCpt::POST_TYPE, $redirected );
	}

	public function test_handle_export_denies_without_cap(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'check_admin_referer' )->never();
		$this->die_throws();

		$this->assertStringContainsString( 'permission', $this->stop_message( fn() => ( new TestableCertTemplateAdminScreen() )->handle_export() ) );
	}

	public function test_handle_export_dies_when_the_post_is_not_a_template(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'get_post' )->justReturn( null );
		$this->die_throws();

		$screen       = new TestableCertTemplateAdminScreen();
		$_GET['post'] = '404';
		$this->assertStringContainsString( 'Template not found', $this->stop_message( fn() => $screen->handle_export() ) );
		$this->assertSame( '', $screen->emitted_filename, 'nothing is downloaded for a missing template' );
	}

	public function test_handle_export_falls_back_to_a_generic_filename(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'check_admin_referer' )->justReturn( true );
		// A title made only of characters the sanitiser strips yields an empty slug.
		Functions\when( 'sanitize_file_name' )->justReturn( '' );
		$post             = $this->pool_post( 5 );
		$post->post_title = '???';
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_meta' )->justReturn( '<p>x</p>' );

		$screen       = new TestableCertTemplateAdminScreen();
		$_GET['post'] = '5';
		$this->stop_message( fn() => $screen->handle_export() );

		$this->assertSame( 'template.html', $screen->emitted_filename );
	}

	public function test_handle_restore_defaults_reseeds_and_redirects(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$referer = null;
		Functions\when( 'check_admin_referer' )->alias(
			static function ( $action ) use ( &$referer ) {
				$referer = $action;
				return true;
			}
		);
		// No default exists yet, and every insert fails: restore() reads each seed
		// file and tries to insert it. The visual defaults (#2586) validate first.
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ) );
		Functions\when( 'sanitize_hex_color' )->alias( static fn( $c ) => preg_match( '/^#([0-9a-f]{3}){1,2}$/i', (string) $c ) ? $c : null );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $flags = 0 ) => json_encode( $v, $flags ) );
		Functions\when( 'wp_get_attachment_url' )->justReturn( false );
		$inserted = array();
		Functions\when( 'wp_insert_post' )->alias(
			static function ( $arr ) use ( &$inserted ) {
				$inserted[] = $arr['post_title'];
				return new \WP_Error( 'db', 'fail' );
			}
		);
		$redirected = null;
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( $url ) use ( &$redirected ) {
				$redirected = $url;
				throw new \RuntimeException( 'redirect' );
			}
		);

		$this->stop_message( fn() => ( new CertTemplateAdminScreen() )->handle_restore_defaults() );

		$this->assertSame( 'ffc_restore_cert_templates', $referer );
		$this->assertNotEmpty( $inserted, 'restore() tried to seed the shipped defaults' );
		$this->assertStringContainsString( 'ffc_restored=1', (string) $redirected );
	}

	public function test_render_kind_filter_lists_every_kind_and_marks_the_current_one(): void {
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'selected' )->alias( static fn( $a, $b ) => (string) $a === (string) $b ? ' selected' : '' );

		$_GET['ffc_kind'] = CertTemplateCpt::KIND_RECORD;
		$html             = $this->capture( fn() => ( new CertTemplateAdminScreen() )->render_kind_filter( CertTemplateCpt::POST_TYPE ) );
		unset( $_GET['ffc_kind'] );

		$this->assertStringContainsString( '<select name="ffc_kind">', $html );
		$this->assertStringContainsString( 'All categories', $html );
		$this->assertStringContainsString( 'Appointment receipt', $html );
		$this->assertStringContainsString( 'value="' . CertTemplateCpt::KIND_RECORD . '" selected>Record', $html );
		$this->assertSame( 4, substr_count( $html, '<option' ) );
	}

	public function test_render_kind_filter_is_silent_on_other_post_types(): void {
		$this->assertSame( '', $this->capture( fn() => ( new CertTemplateAdminScreen() )->render_kind_filter( 'page' ) ) );
	}

	/**
	 * A WP_Query double that records every set() call.
	 *
	 * @param string             $post_type Value get( 'post_type' ) answers.
	 * @param array<int, mixed>  $sets      Receives each set() call.
	 */
	private function recording_query( string $post_type, array &$sets ) {
		$query = \Mockery::mock( '\WP_Query' );
		$query->shouldReceive( 'is_main_query' )->andReturn( true );
		$query->shouldReceive( 'get' )->with( 'post_type' )->andReturn( $post_type );
		$query->shouldReceive( 'set' )->andReturnUsing(
			static function ( $key, $value ) use ( &$sets ) {
				$sets[] = array( $key, $value );
			}
		);
		return $query;
	}

	public function test_filter_by_kind_ignores_front_end_queries(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		$sets = array();

		$_GET['ffc_kind'] = CertTemplateCpt::KIND_RECORD;
		( new CertTemplateAdminScreen() )->filter_by_kind( $this->recording_query( CertTemplateCpt::POST_TYPE, $sets ) );
		unset( $_GET['ffc_kind'] );

		$this->assertSame( array(), $sets );
	}

	public function test_filter_by_kind_ignores_other_post_types(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		$sets = array();

		$_GET['ffc_kind'] = CertTemplateCpt::KIND_RECORD;
		( new CertTemplateAdminScreen() )->filter_by_kind( $this->recording_query( 'page', $sets ) );
		unset( $_GET['ffc_kind'] );

		$this->assertSame( array(), $sets );
	}

	public function test_filter_by_kind_without_a_selected_kind_leaves_the_query_alone(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		$sets = array();

		( new CertTemplateAdminScreen() )->filter_by_kind( $this->recording_query( CertTemplateCpt::POST_TYPE, $sets ) );

		$this->assertSame( array(), $sets );
	}

	public function test_filter_by_kind_certificate_also_matches_templates_without_kind_meta(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		$query = \Mockery::mock( '\WP_Query' );
		$query->shouldReceive( 'is_main_query' )->andReturn( true );
		$query->shouldReceive( 'get' )->with( 'post_type' )->andReturn( CertTemplateCpt::POST_TYPE );
		$captured = null;
		$query->shouldReceive( 'set' )->once()->with(
			'meta_query',
			\Mockery::on(
				static function ( $mq ) use ( &$captured ) {
					$captured = $mq;
					return true;
				}
			)
		);

		$_GET['ffc_kind'] = CertTemplateCpt::KIND_CERTIFICATE;
		( new CertTemplateAdminScreen() )->filter_by_kind( $query );
		unset( $_GET['ffc_kind'] );

		$this->assertSame( 'OR', $captured['relation'] );
		$this->assertSame( CertTemplateCpt::KIND_CERTIFICATE, $captured[0]['value'] );
		$this->assertSame( 'NOT EXISTS', $captured[1]['compare'] );
	}

	public function test_filter_by_kind_other_kinds_match_the_meta_exactly(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		$sets = array();

		$_GET['ffc_kind'] = CertTemplateCpt::KIND_RECORD;
		( new CertTemplateAdminScreen() )->filter_by_kind( $this->recording_query( CertTemplateCpt::POST_TYPE, $sets ) );
		unset( $_GET['ffc_kind'] );

		$this->assertSame(
			array(
				array(
					'meta_query',
					array(
						array(
							'key'   => CertTemplateCpt::META_KIND,
							'value' => CertTemplateCpt::KIND_RECORD,
						),
					),
				),
			),
			$sets
		);
	}

	public function test_handle_preview_dies_when_the_post_is_not_a_template(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'get_post' )->justReturn( null );
		$this->die_throws();

		$screen       = new TestableCertTemplatePreview();
		$_GET['post'] = '404';
		$this->assertStringContainsString( 'Template not found', $this->stop_message( fn() => $screen->handle_preview() ) );
		$this->assertSame( '', $screen->preview_body );
	}

	public function test_enqueue_preview_assets_skips_the_list_of_another_post_type(): void {
		$screen            = new \WP_Screen();
		$screen->post_type = 'page';
		Functions\when( 'get_current_screen' )->justReturn( $screen );
		$enqueued = array();
		Functions\when( 'wp_enqueue_script' )->alias(
			static function ( $handle ) use ( &$enqueued ) {
				$enqueued[] = $handle;
			}
		);

		( new CertTemplatePreview() )->enqueue_preview_assets( 'edit.php' );

		$this->assertSame( array(), $enqueued );
	}

	public function test_render_edit_metabox_carries_the_kind_preset_on_a_new_receipt(): void {
		Functions\when( 'esc_html_e' )->alias( static fn( $t ) => print( $t ) );
		Functions\when( 'esc_textarea' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_nonce_field' )->justReturn( null );
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => CertTemplateCpt::META_KIND === $key ? CertTemplateCpt::KIND_APPOINTMENT_RECEIPT : ''
		);

		$post              = $this->pool_post( 12 );
		$post->post_status = 'auto-draft';
		$_GET['ffc_kind']  = CertTemplateCpt::KIND_APPOINTMENT_RECEIPT;
		$html              = $this->capture( fn() => ( new CertTemplateEditor() )->render_edit_metabox( $post ) );
		unset( $_GET['ffc_kind'] );

		$this->assertStringContainsString( 'name="ffc_template_kind" value="' . CertTemplateCpt::KIND_APPOINTMENT_RECEIPT . '"', $html );
		$this->assertStringContainsString( 'Receipt HTML', $html );
		$this->assertStringContainsString( '{{appointment_date}}', $html );
		$this->assertStringNotContainsString( 'Mandatory Tags', $html );
	}

	public function test_render_edit_metabox_ignores_an_invalid_kind_preset_and_labels_a_record(): void {
		Functions\when( 'esc_html_e' )->alias( static fn( $t ) => print( $t ) );
		Functions\when( 'esc_textarea' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_nonce_field' )->justReturn( null );
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => CertTemplateCpt::META_KIND === $key ? CertTemplateCpt::KIND_RECORD : ''
		);

		$post              = $this->pool_post( 12 );
		$post->post_status = 'auto-draft';
		$_GET['ffc_kind']  = 'bogus';
		$html              = $this->capture( fn() => ( new CertTemplateEditor() )->render_edit_metabox( $post ) );
		unset( $_GET['ffc_kind'] );

		$this->assertStringNotContainsString( 'name="ffc_template_kind"', $html );
		$this->assertStringContainsString( 'Record HTML', $html );
		$this->assertStringContainsString( '{{custom_fields_section}}', $html );
	}

	public function test_render_options_metabox_labels_follow_the_template_kind(): void {
		Functions\when( 'checked' )->justReturn( '' );
		$kind = CertTemplateCpt::KIND_APPOINTMENT_RECEIPT;
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) use ( &$kind ) {
				return CertTemplateCpt::META_KIND === $key ? $kind : '';
			}
		);
		$screen = new CertTemplateAdminScreen();

		$receipt = $this->capture( fn() => $screen->render_options_metabox( $this->pool_post( 3 ) ) );
		$kind    = CertTemplateCpt::KIND_RECORD;
		$record  = $this->capture( fn() => $screen->render_options_metabox( $this->pool_post( 3 ) ) );

		$this->assertStringContainsString( 'appointment-receipt selection', $receipt );
		$this->assertStringContainsString( 'Personal Calendars settings', $receipt );
		$this->assertStringContainsString( 'record selection', $record );
		$this->assertStringContainsString( 'Reregistration settings', $record );
	}

	public function test_save_edit_metabox_without_a_nonce_writes_nothing(): void {
		$verified = null;
		Functions\when( 'wp_verify_nonce' )->alias(
			static function ( $nonce ) use ( &$verified ) {
				$verified = $nonce;
				return false;
			}
		);
		Functions\expect( 'update_post_meta' )->never();

		( new CertTemplateEditor() )->save_edit_metabox( 5, $this->pool_post( 5 ) );

		$this->assertSame( '', $verified, 'a missing nonce field is verified as the empty string' );
	}

	public function test_save_edit_metabox_without_manage_cap_writes_nothing(): void {
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_verify_nonce' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( false );
		$updated = false;
		Functions\when( 'update_post_meta' )->alias(
			static function () use ( &$updated ) {
				$updated = true;
				return true;
			}
		);

		$_POST['ffc_cert_template_nonce'] = 'n';
		$_POST['ffc_template_html']       = '<div>x</div>';
		( new CertTemplateEditor() )->save_edit_metabox( 5, $this->pool_post( 5 ) );

		$this->assertFalse( $updated, 'a user without the manage cap cannot save a template' );
	}

	public function test_protect_default_caps_passes_through_without_a_post_id(): void {
		Functions\expect( 'get_post' )->never();

		$out = ( new CertTemplateAdminScreen() )->protect_default_caps( array( 'delete_posts' ), 'delete_post', 1, array() );

		$this->assertSame( array( 'delete_posts' ), $out );
	}

	public function test_preserve_default_title_ignores_other_post_types(): void {
		Functions\expect( 'get_post_meta' )->never();

		$data = ( new CertTemplateAdminScreen() )->preserve_default_title(
			array( 'post_type' => 'page', 'post_title' => 'Anything' ),
			array( 'ID' => 5 )
		);

		$this->assertSame( 'Anything', $data['post_title'] );
	}

	/**
	 * Capture echoed output of a callable.
	 */
	/**
	 * Stubs for the visual-template save (#2584), over a meta store.
	 *
	 * @param array<string, mixed> $meta Template meta.
	 * @return array<string, mixed> The store, by reference.
	 */
	private function &visual_save_stubs( array $meta ): array {
		$store = $meta;
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ) );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_verify_nonce' )->justReturn( true );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'sanitize_hex_color' )->alias( static fn( $c ) => preg_match( '/^#[0-9a-f]{6}$/i', (string) $c ) ? $c : null );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		Functions\when( 'get_post' )->justReturn( $this->pool_post( 5 ) );
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) use ( &$store ) {
				return $store[ $key ] ?? '';
			}
		);
		// As WordPress does: update_post_meta() unslashes what it stores (#2586).
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$store ) {
				$store[ $key ] = is_string( $value ) ? stripslashes( $value ) : $value;
				return true;
			}
		);
		$_POST['ffc_cert_template_nonce'] = 'n';
		return $store;
	}

	public function test_a_new_certificate_template_can_be_created_visual(): void {
		$store                        = &$this->visual_save_stubs( array() );
		$_POST['ffc_template_editor'] = 'visual';
		$_POST['ffc_template_html']   = '<p>ignored</p>';

		( new CertTemplateEditor() )->save_edit_metabox( 5, $this->pool_post( 5 ) );

		$this->assertSame( 'visual', $store[ \FreeFormCertificate\Core\VisualLayout::META_EDITOR ] );
		$this->assertSame( \FreeFormCertificate\Core\VisualLayout::blank(), json_decode( $store[ \FreeFormCertificate\Core\VisualLayout::META_LAYOUT ], true ) );
		$this->assertStringContainsString( 'ffc-visual-page', $store[ CertTemplateCpt::META_HTML ], 'the HTML every reader uses is generated' );
		$this->assertStringNotContainsString( 'ignored', $store[ CertTemplateCpt::META_HTML ] );
	}

	public function test_a_visual_template_saves_its_layout_and_regenerates_the_html(): void {
		$store                        = &$this->visual_save_stubs( array( \FreeFormCertificate\Core\VisualLayout::META_EDITOR => 'visual' ) );
		$_POST['ffc_template_layout'] = '{"version":1,"elements":[{"type":"field","token":"{{name}}","x":10,"y":20,"w":300,"h":40}]}';
		$_POST['ffc_template_html']   = '<script>never read</script>';

		( new CertTemplateEditor() )->save_edit_metabox( 5, $this->pool_post( 5 ) );

		$this->assertStringContainsString( '"token": "{{name}}"', $store[ \FreeFormCertificate\Core\VisualLayout::META_LAYOUT ] );
		$this->assertStringContainsString( 'left:10px;top:20px;width:300px;height:40px', $store[ CertTemplateCpt::META_HTML ] );
		$this->assertStringNotContainsString( 'never read', $store[ CertTemplateCpt::META_HTML ] );
	}

	/**
	 * A layout carries backslashes — every quote in an HTML block is `\"` in
	 * JSON — and update_post_meta() unslashes what it stores, so an unslashed
	 * write left JSON that no longer parsed (#2586).
	 */
	public function test_a_layout_with_quotes_survives_the_unslashing_store(): void {
		$store                        = &$this->visual_save_stubs( array( \FreeFormCertificate\Core\VisualLayout::META_EDITOR => 'visual' ) );
		$_POST['ffc_template_layout'] = wp_json_encode(
			array(
				'version'  => 1,
				'elements' => array(
					array(
						'type' => 'html',
						'html' => '<p class="seal">Seal</p>',
						'x'    => 0,
						'y'    => 0,
						'w'    => 100,
						'h'    => 40,
					),
					array(
						'type'        => 'text',
						'text'        => 'Name',
						'font_family' => '"Great Vibes", cursive',
						'x'           => 0,
						'y'           => 50,
						'w'           => 100,
						'h'           => 40,
					),
				),
			)
		);

		( new CertTemplateEditor() )->save_edit_metabox( 5, $this->pool_post( 5 ) );

		$stored = \FreeFormCertificate\Core\VisualLayout::validate( $store[ \FreeFormCertificate\Core\VisualLayout::META_LAYOUT ] );
		$this->assertIsArray( $stored, 'the stored JSON still parses' );
		$this->assertSame( '<p class="seal">Seal</p>', $stored['elements'][0]['html'] );
		$this->assertSame( '"Great Vibes", cursive', $stored['elements'][1]['font_family'] );
	}

	public function test_a_layout_that_does_not_validate_keeps_the_stored_one_and_says_why(): void {
		$store                        = &$this->visual_save_stubs(
			array(
				\FreeFormCertificate\Core\VisualLayout::META_EDITOR => 'visual',
				\FreeFormCertificate\Core\VisualLayout::META_LAYOUT => '{"version":1,"elements":[]}',
				CertTemplateCpt::META_HTML                           => '<div class="ffc-visual-page"></div>',
			)
		);
		$transients                   = array();
		Functions\when( 'set_transient' )->alias(
			static function ( $key, $value ) use ( &$transients ) {
				$transients[ $key ] = $value;
				return true;
			}
		);
		$_POST['ffc_template_layout'] = '{"version":1,"elements":[{"type":"marquee"}]}';

		( new CertTemplateEditor() )->save_edit_metabox( 5, $this->pool_post( 5 ) );

		$this->assertSame( '{"version":1,"elements":[]}', $store[ \FreeFormCertificate\Core\VisualLayout::META_LAYOUT ] );
		$this->assertSame( '<div class="ffc-visual-page"></div>', $store[ CertTemplateCpt::META_HTML ] );
		$this->assertSame( array( 'ffc_layout_error_3_5' => 'Element 1 has an unknown type "marquee".' ), $transients, 'the reason waits for the next screen, per user' );
	}

	public function test_an_html_template_ignores_a_posted_layout(): void {
		$store                        = &$this->visual_save_stubs( array() );
		$_POST['ffc_template_layout'] = '{"version":1,"elements":[]}';
		$_POST['ffc_template_html']   = '<p>Body</p>';

		( new CertTemplateEditor() )->save_edit_metabox( 5, $this->pool_post( 5 ) );

		$this->assertSame( '<p>Body</p>', $store[ CertTemplateCpt::META_HTML ] );
		$this->assertArrayNotHasKey( \FreeFormCertificate\Core\VisualLayout::META_LAYOUT, $store );
	}

	public function test_a_visual_template_shows_its_layout_instead_of_the_html_editor(): void {
		Functions\when( 'esc_html_e' )->alias( static fn( $t ) => print( $t ) );
		Functions\when( 'esc_attr_e' )->alias( static fn( $t ) => print( $t ) );
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'wp_nonce_url' )->alias( static fn( $url ) => $url );
		Functions\when( 'esc_textarea' )->alias( static fn( $v ) => htmlspecialchars( (string) $v ) );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		Functions\when( 'get_transient' )->justReturn( false );
		$meta = array(
			\FreeFormCertificate\Core\VisualLayout::META_EDITOR => 'visual',
			\FreeFormCertificate\Core\VisualLayout::META_LAYOUT => '{"version":1,"elements":[]}',
		);
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => $meta[ $key ] ?? '' );
		Functions\when( 'wp_kses_post' )->returnArg();

		$html = $this->capture( fn() => ( new CertTemplateEditor() )->render_edit_metabox( $this->pool_post( 5 ) ) );

		// An empty page carries none of the required tags (#2586).
		$this->assertStringContainsString( 'ffc-ve-required-missing', $html );
		$this->assertStringContainsString( '<code>{{auth_code}}</code>', $html );
		// The preview and the one-way conversion (#2586).
		$this->assertStringContainsString( 'data-ffc-ve-preview="1"', $html );
		$this->assertStringContainsString( '<dialog class="ffc-ve-preview"', $html );
		$this->assertStringContainsString( 'action=ffc_convert_cert_template_to_html&post=5', $html );
		$this->assertStringContainsString( 'data-confirm="Convert this template to HTML?', $html );
		$this->assertStringContainsString( 'name="ffc_template_layout"', $html );
		$this->assertStringContainsString( '{&quot;version&quot;:1,&quot;elements&quot;:[]}', $html );
		$this->assertStringNotContainsString( 'name="ffc_template_html"', $html );
		$this->assertStringContainsString( 'name="ffc_template_bg_image"', $html );
		// The page canvas (#2585) edits the same field, hidden until its script boots.
		$this->assertStringContainsString( 'data-ffc-visual-editor="ffc_template_layout" hidden', $html );
		foreach ( array( 'text', 'field', 'image', 'qr', 'frame', 'html' ) as $type ) {
			$this->assertStringContainsString( 'data-ffc-ve-insert="' . $type . '"', $html );
		}
		foreach ( array( 'left', 'center', 'right', 'top', 'middle', 'bottom' ) as $mode ) {
			$this->assertStringContainsString( 'data-ffc-ve-align="' . $mode . '"', $html );
		}
		// The refinements (#2588): history, the clipboard, distribution and the keyboard.
		foreach ( array( 'undo', 'redo', 'copy', 'paste', 'duplicate' ) as $command ) {
			$this->assertStringContainsString( 'data-ffc-ve-cmd="' . $command . '"', $html );
		}
		$this->assertStringContainsString( 'data-ffc-ve-distribute="x"', $html );
		$this->assertStringContainsString( 'data-ffc-ve-distribute="y"', $html );
		$this->assertStringContainsString( 'aria-live="polite" data-ffc-ve-status', $html, 'selection and history changes are announced' );
		$this->assertStringContainsString( '<details class="ffc-ve-keys">', $html );
		$this->assertStringContainsString( 'Keyboard shortcuts', $html );
		$this->assertStringContainsString( 'class="ffc-ve-gate', $html, 'a narrow window is told why' );
		$this->assertStringContainsString( 'action=ffc_preview_cert_template&post=5', $html, 'and still reaches the test PDF' );
	}

	// ==================================================================
	// Visual editor: preview, conversion, properties (#2586)
	// ==================================================================

	/**
	 * Stubs for the preview endpoint; returns the JSON reply by reference.
	 *
	 * @return array<string, mixed>
	 */
	private function &preview_stubs(): array {
		$reply = array();
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ) );
		Functions\when( 'sanitize_hex_color' )->alias( static fn( $c ) => preg_match( '/^#[0-9a-f]{6}$/i', (string) $c ) ? $c : null );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'get_post_type' )->justReturn( CertTemplateCpt::POST_TYPE );
		Functions\when( 'get_post' )->justReturn( $this->pool_post( 5 ) );
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'get_post_meta' )->justReturn( '#fafafa' );
		Functions\when( 'post_type_exists' )->justReturn( false );
		Functions\when( 'wp_send_json_success' )->alias(
			static function ( $data ) use ( &$reply ) {
				$reply = array(
					'success' => true,
					'data'    => $data,
				);
				throw new \RuntimeException( 'json' );
			}
		);
		Functions\when( 'wp_send_json_error' )->alias(
			static function ( $data = null, $status = null ) use ( &$reply ) {
				$reply = array(
					'success' => false,
					'data'    => $data,
					'status'  => $status,
				);
				throw new \RuntimeException( 'json' );
			}
		);
		return $reply;
	}

	public function test_the_preview_refuses_without_the_capability(): void {
		$reply = &$this->preview_stubs();
		Functions\when( 'current_user_can' )->justReturn( false );

		$this->stop_message( fn() => ( new TestableCertTemplatePreview() )->ajax_preview_visual_layout() );

		$this->assertFalse( $reply['success'] );
		$this->assertSame( 403, $reply['status'] );
	}

	public function test_the_preview_says_why_a_layout_does_not_validate(): void {
		$reply           = &$this->preview_stubs();
		$_POST['layout'] = '{"version":1,"elements":[{"type":"marquee"}]}';

		$this->stop_message( fn() => ( new TestableCertTemplatePreview() )->ajax_preview_visual_layout() );
		unset( $_POST['layout'] );

		$this->assertFalse( $reply['success'] );
		$this->assertSame( 400, $reply['status'] );
		$this->assertSame( 'Element 1 has an unknown type "marquee".', $reply['data']['message'] );
	}

	public function test_the_preview_draws_the_unsaved_layout_and_names_what_it_lacks(): void {
		$reply             = &$this->preview_stubs();
		$_POST['layout']   = '{"version":1,"page":{"orientation":"portrait"},"elements":[{"type":"field","token":"{{name}}","x":10,"y":20,"w":300,"h":40,"font_family":"Nowhere Sans, Georgia, serif"}]}';
		$_POST['post_id']  = '5';
		$_POST['bg_image'] = 'https://example.test/bg.png';
		$_POST['title']    = 'Draft';
		$screen            = new TestableCertTemplatePreview();

		$this->stop_message( fn() => $screen->ajax_preview_visual_layout() );
		unset( $_POST['layout'], $_POST['post_id'], $_POST['bg_image'], $_POST['title'] );

		$this->assertTrue( $reply['success'] );
		$this->assertStringStartsWith( '<page><div class="ffc-visual-page', $reply['data']['html'] );
		$this->assertSame( 'Draft', $screen->preview_page_args[1] );
		$this->assertSame( 'https://example.test/bg.png', $screen->preview_page_args[2] );
		$this->assertSame( '#fafafa', $screen->preview_page_args[3], 'the template\'s page colour' );
		$this->assertTrue( $screen->preview_page_args[4], 'a portrait layout previews portrait' );
		$this->assertLessThan( $reply['data']['height'], $reply['data']['width'] );
		$this->assertContains( '{{auth_code}}', $reply['data']['missing'], 'the required tags the layout lacks' );
		$this->assertNotContains( '{{name}}', $reply['data']['missing'] );
		$this->assertSame( array( 'Nowhere Sans' ), $reply['data']['fonts'], 'and the font the site lacks' );
	}

	/**
	 * Stubs for the conversion handler; returns the deleted meta keys by reference.
	 *
	 * @param array<string, string> $meta Stored meta.
	 * @return array<int, string>
	 */
	private function &convert_stubs( array $meta ): array {
		$deleted = array();
		$this->die_throws();
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'get_post' )->justReturn( $this->pool_post( 5 ) );
		Functions\when( 'get_post_type' )->justReturn( CertTemplateCpt::POST_TYPE );
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => $meta[ $key ] ?? '' );
		Functions\when( 'delete_post_meta' )->alias(
			static function ( $id, $key ) use ( &$deleted ) {
				$deleted[] = $key;
				return true;
			}
		);
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( $url ) {
				throw new \RuntimeException( 'redirect: ' . $url );
			}
		);
		$_GET['post'] = '5';
		return $deleted;
	}

	public function test_convert_to_html_drops_the_layout_and_keeps_the_html(): void {
		$deleted = &$this->convert_stubs(
			array(
				\FreeFormCertificate\Core\VisualLayout::META_EDITOR => 'visual',
				CertTemplateCpt::META_HTML                           => '<div class="ffc-visual-page">kept</div>',
			)
		);
		$written = array();
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key ) use ( &$written ) {
				$written[] = $key;
				return true;
			}
		);

		$message = $this->stop_message( fn() => ( new CertTemplateAdminScreen() )->handle_convert_to_html() );
		unset( $_GET['post'] );

		$this->assertSame(
			array( \FreeFormCertificate\Core\VisualLayout::META_LAYOUT, \FreeFormCertificate\Core\VisualLayout::META_EDITOR ),
			$deleted
		);
		$this->assertSame( array(), $written, 'the HTML the layout generated is what prints from then on, untouched' );
		$this->assertStringContainsString( 'post.php?post=5&action=edit&ffc_converted=1', $message );
	}

	public function test_convert_to_html_refuses_a_default_or_an_html_template(): void {
		$deleted = &$this->convert_stubs( array( CertTemplateCpt::META_IS_DEFAULT => '' ) );

		$message = $this->stop_message( fn() => ( new CertTemplateAdminScreen() )->handle_convert_to_html() );

		$this->assertStringStartsWith( 'wp_die:', $message, 'an HTML template has nothing to convert' );

		$deleted = &$this->convert_stubs(
			array(
				\FreeFormCertificate\Core\VisualLayout::META_EDITOR => 'visual',
				CertTemplateCpt::META_IS_DEFAULT                     => '1',
			)
		);
		$message = $this->stop_message( fn() => ( new CertTemplateAdminScreen() )->handle_convert_to_html() );
		unset( $_GET['post'] );

		$this->assertStringStartsWith( 'wp_die:', $message, 'a shipped default stays visual' );
		$this->assertSame( array(), $deleted );
	}

	public function test_convert_to_html_refuses_without_the_capability(): void {
		$deleted = &$this->convert_stubs( array( \FreeFormCertificate\Core\VisualLayout::META_EDITOR => 'visual' ) );
		Functions\when( 'current_user_can' )->justReturn( false );

		$message = $this->stop_message( fn() => ( new CertTemplateAdminScreen() )->handle_convert_to_html() );
		unset( $_GET['post'] );

		$this->assertStringStartsWith( 'wp_die:', $message );
		$this->assertSame( array(), $deleted );
	}

	public function test_the_properties_panel_has_one_set_of_controls_per_type_and_posts_nothing(): void {
		Functions\when( 'esc_html_e' )->alias( static fn( $t ) => print( $t ) );
		Functions\when( 'post_type_exists' )->justReturn( false );

		$html = $this->capture( fn() => ( new CertTemplateEditor() )->render_properties_metabox() );

		foreach ( array( 'text', 'field', 'text field', 'image', 'qr', 'frame', 'html' ) as $types ) {
			$this->assertStringContainsString( 'data-ffc-ve-for="' . $types . '"', $html );
		}
		foreach ( array( 'x', 'y', 'w', 'h', 'rotation', 'text', 'token', 'font_family', 'font_size', 'font_weight', 'font_style', 'color', 'align', 'letter_spacing', 'line_height', 'text_transform', 'fit', 'margin', 'border_width', 'border_style', 'border_color', 'radius', 'fill', 'html' ) as $prop ) {
			$this->assertStringContainsString( 'data-ffc-ve-prop="' . $prop . '"', $html, $prop );
		}
		$this->assertDoesNotMatchRegularExpression( '/<(input|select|textarea)\b[^>]*\sname=/', $html, 'only the layout JSON posts' );
		$this->assertStringContainsString( '<option value="{{auth_code}}">', $html, 'the token picker offers the required tags' );
		$this->assertStringContainsString( '<option value="Georgia, serif">Georgia</option>', $html, 'and the system fonts' );
	}

	public function test_a_converted_template_says_so_on_its_html_screen(): void {
		Functions\when( 'esc_html_e' )->alias( static fn( $t ) => print( $t ) );
		Functions\when( 'esc_textarea' )->returnArg();
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'post_type_exists' )->justReturn( false );
		$_GET['ffc_converted'] = '1';

		$html = $this->capture( fn() => ( new CertTemplateEditor() )->render_edit_metabox( $this->pool_post( 5 ) ) );
		unset( $_GET['ffc_converted'] );

		$this->assertStringContainsString( 'The template is now an HTML template.', $html );
		$this->assertStringContainsString( 'name="ffc_template_html"', $html );
	}

	// ==================================================================
	// Visual copy of an HTML template (#2587)
	// ==================================================================

	/**
	 * Stubs for the visual copy: an HTML certificate with a positioned name
	 * and a page colour; returns the new template's stored meta by reference.
	 *
	 * @return array<string, mixed>
	 */
	private function &visual_copy_stubs( array $source_meta ): array {
		$written = array();
		$this->die_throws();
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		Functions\when( 'get_post' )->justReturn( $this->pool_post( 5 ) );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ) );
		Functions\when( 'sanitize_hex_color' )->alias( static fn( $c ) => preg_match( '/^#[0-9a-f]{6}$/i', (string) $c ) ? $c : null );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'attachment_url_to_postid' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => 5 === $id ? ( $source_meta[ $key ] ?? '' ) : '' );
		Functions\when( 'wp_insert_post' )->justReturn( 77 );
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$written ) {
				$written[ $id ][ $key ] = is_string( $value ) ? stripslashes( $value ) : $value;
				return true;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function ( $key, $value ) use ( &$written ) {
				$written['transient'][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( $url ) {
				throw new \RuntimeException( 'redirect: ' . $url );
			}
		);
		$_GET['post'] = '5';
		return $written;
	}

	public function test_a_visual_copy_is_a_new_visual_template_and_the_original_is_untouched(): void {
		$written = &$this->visual_copy_stubs(
			array(
				CertTemplateCpt::META_HTML     => '<div style="width: 1123px; height: 794px; background: #fafafa"><p style="position: absolute; left: 10px; top: 20px; width: 300px; height: 40px; text-shadow: 1px 1px #000">{{name}}</p></div>',
				CertTemplateCpt::META_BG_IMAGE => 'https://example.test/bg.png',
			)
		);

		$message = $this->stop_message( fn() => CertTemplateVisualCopy::handle_visual_copy() );
		unset( $_GET['post'] );

		$this->assertStringContainsString( 'post.php?post=77&action=edit', $message, 'the new template opens' );
		$this->assertArrayNotHasKey( 5, $written, 'the original is not written' );
		$this->assertSame( 'visual', $written[77][ \FreeFormCertificate\Core\VisualLayout::META_EDITOR ] );
		$layout = \FreeFormCertificate\Core\VisualLayout::validate( $written[77][ \FreeFormCertificate\Core\VisualLayout::META_LAYOUT ] );
		$this->assertIsArray( $layout );
		$this->assertSame( '{{name}}', $layout['elements'][0]['token'] );
		$this->assertStringContainsString( '{{name}}', $written[77][ CertTemplateCpt::META_HTML ] );
		$this->assertSame( 'https://example.test/bg.png', $written[77][ CertTemplateCpt::META_BG_IMAGE ] );
		$this->assertSame( '#fafafa', $written[77][ CertTemplateCpt::META_BG_COLOR ], 'the page colour becomes the template\'s' );
		$report = $written['transient']['ffc_visual_copy_report_3_77'];
		$this->assertContains( 'dropped', array_column( $report, 'status' ), 'the report waits for the new template\'s screen' );
	}

	public function test_a_visual_copy_is_refused_for_a_visual_template_or_a_receipt(): void {
		$written = &$this->visual_copy_stubs( array( \FreeFormCertificate\Core\VisualLayout::META_EDITOR => 'visual' ) );
		$message = $this->stop_message( fn() => CertTemplateVisualCopy::handle_visual_copy() );
		$this->assertStringStartsWith( 'wp_die:', $message );

		$written = &$this->visual_copy_stubs( array( CertTemplateCpt::META_KIND => CertTemplateCpt::KIND_APPOINTMENT_RECEIPT ) );
		$message = $this->stop_message( fn() => CertTemplateVisualCopy::handle_visual_copy() );
		unset( $_GET['post'] );
		$this->assertStringStartsWith( 'wp_die:', $message );
		$this->assertSame( array(), $written );
	}

	public function test_a_visual_copy_is_refused_without_the_capability(): void {
		$written = &$this->visual_copy_stubs( array() );
		Functions\when( 'current_user_can' )->justReturn( false );

		$message = $this->stop_message( fn() => CertTemplateVisualCopy::handle_visual_copy() );
		unset( $_GET['post'] );

		$this->assertStringStartsWith( 'wp_die:', $message );
		$this->assertSame( array(), $written );
	}

	public function test_an_html_certificate_offers_a_visual_copy_in_its_row_and_screen(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'esc_html_e' )->alias( static fn( $t ) => print( $t ) );
		Functions\when( 'esc_textarea' )->returnArg();
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'post_type_exists' )->justReturn( false );

		$actions = ( new CertTemplateAdminScreen() )->row_actions( array(), $this->pool_post( 5 ) );
		$this->assertStringContainsString( 'action=ffc_visual_copy_cert_template&post=5', $actions['ffc_visual_copy'] );

		$html = $this->capture( fn() => ( new CertTemplateEditor() )->render_edit_metabox( $this->pool_post( 5 ) ) );
		$this->assertStringContainsString( 'action=ffc_visual_copy_cert_template&post=5', $html );
		$this->assertStringContainsString( 'Create visual version', $html );
		// Measured in the browser when it can be (#2606), on both links.
		$this->assertStringContainsString( 'data-ffc-visual-measure="5"', $actions['ffc_visual_copy'] );
		$this->assertStringContainsString( 'data-ffc-visual-measure="5"', $html );
	}

	/**
	 * Run a measured-copy AJAX handler (#2606) and return its JSON reply.
	 *
	 * @return array{success: bool, data: mixed, status: int}
	 */
	private function measured_reply( string $method, array $post ): array {
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'wp_send_json_success' )->alias(
			static function ( $data = null ) {
				throw new \RuntimeException( (string) json_encode( array( 'success' => true, 'data' => $data, 'status' => 200 ) ) );
			}
		);
		Functions\when( 'wp_send_json_error' )->alias(
			static function ( $data = null, $status = 400 ) {
				throw new \RuntimeException( (string) json_encode( array( 'success' => false, 'data' => $data, 'status' => $status ) ) );
			}
		);
		$_POST = $post + array( 'post' => '5' );
		try {
			CertTemplateVisualCopy::$method();
		} catch ( \RuntimeException $e ) {
			return json_decode( $e->getMessage(), true );
		} finally {
			$_POST = array();
		}
		$this->fail( 'the handler answered' );
	}

	public function test_a_measured_copy_reads_the_saved_html(): void {
		$this->visual_copy_stubs( array( CertTemplateCpt::META_HTML => '<p>{{name}}</p>' ) );
		unset( $_GET['post'] );

		$reply = $this->measured_reply( 'ajax_visual_copy_source', array() );

		$this->assertTrue( $reply['success'] );
		$this->assertSame( '<p>{{name}}</p>', $reply['data']['html'] );
	}

	public function test_a_measured_copy_is_saved_as_a_new_visual_template(): void {
		$written = &$this->visual_copy_stubs( array( CertTemplateCpt::META_HTML => '<p>{{name}}</p>' ) );
		unset( $_GET['post'] );
		// The Media Library knows the logo, not the other file.
		Functions\when( 'attachment_url_to_postid' )->alias( static fn( $url ) => str_ends_with( (string) $url, 'logo.png' ) ? 42 : 0 );
		Functions\when( 'wp_get_attachment_url' )->justReturn( 'https://example.test/wp-content/uploads/logo.png' );
		Functions\when( 'wp_get_attachment_metadata' )->justReturn( array( 'width' => 200, 'height' => 200 ) );
		$layout = array(
			'version'  => 1,
			'page'     => array( 'orientation' => 'landscape' ),
			'elements' => array(
				array( 'type' => 'field', 'x' => 10, 'y' => 20, 'w' => 300, 'h' => 40, 'token' => '{{name}}', 'font_size' => 32, 'font_family' => '"Great Vibes", serif' ),
				array( 'type' => 'html', 'x' => 0, 'y' => 0, 'w' => 80, 'h' => 80, 'src' => 'https://example.test/wp-content/uploads/logo.png', 'fit' => 'cover', 'html' => '<img src="https://example.test/wp-content/uploads/logo.png" alt="">' ),
				array( 'type' => 'html', 'x' => 0, 'y' => 100, 'w' => 80, 'h' => 80, 'src' => 'https://example.test/elsewhere.png', 'html' => '<img src="https://example.test/elsewhere.png" alt="">' ),
			),
		);

		$reply = $this->measured_reply(
			'ajax_visual_copy_save',
			array(
				'layout'   => json_encode( $layout ),
				'report'   => json_encode(
					array(
						array( 'status' => 'converted', 'label' => 'Data field: {{name}}' ),
						array( 'status' => 'bogus', 'label' => 'ignored' ),
						array( 'status' => 'dropped', 'label' => '<b>Word spacing</b> (4.8px): Name' ),
					)
				),
				'bg_color' => '#fdfbf5',
			)
		);

		$this->assertTrue( $reply['success'] );
		$this->assertStringContainsString( 'post.php?post=77&action=edit', $reply['data']['edit_url'] );
		$this->assertArrayNotHasKey( 5, $written, 'the original is not written' );
		$this->assertSame( 'visual', $written[77][ \FreeFormCertificate\Core\VisualLayout::META_EDITOR ] );
		$saved = json_decode( $written[77][ \FreeFormCertificate\Core\VisualLayout::META_LAYOUT ], true );
		$this->assertSame( array( 'field', 'image', 'html' ), array_column( $saved['elements'], 'type' ), 'a library image becomes an image element' );
		$this->assertSame( 42, $saved['elements'][1]['attachment_id'] );
		$this->assertSame( 'cover', $saved['elements'][1]['fit'] );
		$this->assertArrayNotHasKey( 'src', $saved['elements'][2], 'the hint does not reach the layout' );
		$this->assertSame( '#fdfbf5', $written[77][ CertTemplateCpt::META_BG_COLOR ] );
		$this->assertSame(
			array(
				array( 'status' => 'converted', 'label' => 'Data field: {{name}}' ),
				array( 'status' => 'dropped', 'label' => 'Word spacing (4.8px): Name' ),
			),
			$written['transient']['ffc_visual_copy_report_3_77'],
			'the report keeps known statuses and plain labels'
		);
	}

	public function test_a_measured_copy_refuses_a_bad_layout_or_a_visual_template(): void {
		$written = &$this->visual_copy_stubs( array( CertTemplateCpt::META_HTML => '<p>x</p>' ) );
		unset( $_GET['post'] );
		$reply = $this->measured_reply( 'ajax_visual_copy_save', array( 'layout' => '{"version":9,"elements":[]}' ) );
		$this->assertFalse( $reply['success'] );
		$this->assertSame( 400, $reply['status'] );

		$written = &$this->visual_copy_stubs( array( \FreeFormCertificate\Core\VisualLayout::META_EDITOR => 'visual' ) );
		unset( $_GET['post'] );
		$reply = $this->measured_reply( 'ajax_visual_copy_source', array() );
		$this->assertFalse( $reply['success'] );
		$this->assertSame( array(), $written );

		Functions\when( 'current_user_can' )->justReturn( false );
		$written = &$this->visual_copy_stubs( array() );
		Functions\when( 'current_user_can' )->justReturn( false );
		unset( $_GET['post'] );
		$reply = $this->measured_reply( 'ajax_visual_copy_save', array( 'layout' => '{}' ) );
		$this->assertSame( 403, $reply['status'] );
		$this->assertSame( array(), $written );
	}

	public function test_the_new_visual_template_shows_its_report_once(): void {
		Functions\when( 'esc_html_e' )->alias( static fn( $t ) => print( $t ) );
		Functions\when( 'esc_attr_e' )->alias( static fn( $t ) => print( $t ) );
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'esc_textarea' )->alias( static fn( $v ) => htmlspecialchars( (string) $v ) );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		Functions\when( 'post_type_exists' )->justReturn( false );
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => array(
				\FreeFormCertificate\Core\VisualLayout::META_EDITOR => 'visual',
				\FreeFormCertificate\Core\VisualLayout::META_LAYOUT => '{"version":1,"elements":[]}',
			)[ $key ] ?? ''
		);
		$deleted = array();
		Functions\when( 'get_transient' )->alias(
			static fn( $key ) => 'ffc_visual_copy_report_3_5' === $key ? array(
				array(
					'status' => 'converted',
					'label'  => '“{{name}}”',
				),
				array(
					'status' => 'kept',
					'label'  => '“Signatures”',
				),
				array(
					'status' => 'dropped',
					'label'  => 'The rule text-shadow: 1px 1px #000, which a visual element does not draw',
				),
			) : false
		);
		Functions\when( 'delete_transient' )->alias(
			static function ( $key ) use ( &$deleted ) {
				$deleted[] = $key;
				return true;
			}
		);

		$html = $this->capture( fn() => ( new CertTemplateEditor() )->render_edit_metabox( $this->pool_post( 5 ) ) );

		$this->assertStringContainsString( 'Visual version created', $html );
		$this->assertStringContainsString( 'Converted to elements (1)', $html );
		$this->assertStringContainsString( 'Kept as HTML blocks (1)', $html );
		$this->assertStringContainsString( 'Dropped (1)', $html );
		$this->assertStringContainsString( '<li>The rule text-shadow: 1px 1px #000, which a visual element does not draw</li>', $html );
		$this->assertContains( 'ffc_visual_copy_report_3_5', $deleted, 'shown once' );
	}

	/**
	 * A shipped visual model is drawn as its sample preview, at the page's
	 * shape, because it has no canvas to edit (#2628).
	 *
	 * @dataProvider default_page_orientations
	 */
	public function test_a_default_visual_model_shows_its_sample_preview( string $orientation, bool $portrait ): void {
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'get_post_meta' )->justReturn( '{"version":1,"page":{"orientation":"' . $orientation . '"},"elements":[]}' );

		$method = new \ReflectionMethod( CertTemplateAdminScreen::class, 'render_default_page' );
		$method->setAccessible( true );
		$html = $this->capture( fn() => $method->invoke( null, 12 ) );

		$this->assertStringContainsString( '<iframe class="ffc-ve-default-page', $html );
		$this->assertStringContainsString( 'action=' . CertTemplateAdminScreen::PREVIEW_ACTION . '&post=12', $html );
		$this->assertSame( $portrait, str_contains( $html, 'ffc-ve-default-page-portrait' ) );
		$this->assertStringContainsString( 'title="The model with sample data"', $html );
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function default_page_orientations(): array {
		return array(
			'landscape' => array( 'landscape', false ),
			'portrait'  => array( 'portrait', true ),
		);
	}

	private function capture( callable $fn ): string {
		ob_start();
		$fn();
		return (string) ob_get_clean();
	}
}

/**
 * Subclass that intercepts the terminal file-download so the export handler can
 * be asserted without emitting real headers or calling exit.
 */
class TestableCertTemplateAdminScreen extends CertTemplateAdminScreen {

	/** @var string */
	public string $emitted_filename = '';

	/** @var string */
	public string $emitted_body = '';

	protected function emit_download( string $filename, string $body ): void {
		$this->emitted_filename = $filename;
		$this->emitted_body     = $body;
		throw new \RuntimeException( 'emit' );
	}
}

/**
 * Subclass that stubs the render pipeline and intercepts the terminal preview
 * page, so the preview handlers can be asserted without emitting real headers
 * or calling exit (#3044).
 */
class TestableCertTemplatePreview extends CertTemplatePreview {

	/** @var string */
	public string $preview_title = '';

	/** @var string */
	public string $preview_body = '';

	protected function render_sample( string $template_html, string $title ): string {
		// Stub the real PdfHtmlRenderer/CertificatePreviewSamples pipeline.
		return '<rendered>' . $template_html . '</rendered>';
	}

	/** @var array<int, mixed> */
	public array $preview_page_args = array();

	protected function preview_page( string $html, string $title, string $image, string $color, bool $portrait ): string {
		$this->preview_page_args = array( $html, $title, $image, $color, $portrait );
		return '<page>' . $html . '</page>';
	}

	protected function emit_preview_page( string $title, string $body ): void {
		$this->preview_title = $title;
		$this->preview_body  = $body;
		throw new \RuntimeException( 'preview' );
	}
}
