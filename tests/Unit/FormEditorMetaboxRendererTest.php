<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Tests\Support\FormSubmissionCountWpdb;
use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Admin\FormEditorMetaboxRenderer;

/**
 * @covers \FreeFormCertificate\Admin\FormEditorMetaboxRenderer
 */
class FormEditorMetaboxRendererTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private FormEditorMetaboxRenderer $renderer;

	protected function setUp(): void {
		parent::setUp();
		FormSubmissionCountWpdb::install();
		Monkey\setUp();
		// The certificate renderers take the site's Font Library fonts (#2569):
		// a site with none, read the same way whatever ran before.
		Functions\when( 'post_type_exists' )->justReturn( false );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_is_block_theme' )->justReturn( false );
		\FreeFormCertificate\Core\CertificateFonts::reset();
		// The layout box normalises the form's background colour on render; null falls back to white.
		Functions\when( 'sanitize_hex_color' )->justReturn( null );
		// The Bulk issue tab (#1967) is listed only for users who may import certificates.
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_nonce_url' )->returnArg();
		Functions\when( 'admin_url' )->returnArg();
		// Shared scripts are enqueued through AssetRegistry, which registers
		// them first; false is WordPress's answer for a handle already
		// registered, so nothing is localized twice (#1931).
		Functions\when( 'wp_register_script' )->justReturn( false );

		// `LabelSorter::locale()` is guarded by `function_exists( 'get_locale' )`,
		// so this used to take the no-WordPress branch only because nothing in
		// the process had defined that function yet. That is an accident of
		// file ordering, not a property of these tests: the moment any other
		// suite stubs `get_locale`, the guard passes here too and the call
		// lands unmocked. Pin it to the same locale the fallback would have
		// produced, so the behaviour under test is chosen rather than inherited.
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		// The Audience tab (#3209) reads the audiences; the double answers none.
		Functions\when( 'sanitize_sql_orderby' )->returnArg();

		Functions\when( '__' )->returnArg();
		Functions\when( '_x' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_textarea' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( function ( $text ) { echo $text; } );
		Functions\when( 'esc_attr_e' )->alias( function ( $text ) { echo $text; } );
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'get_post_meta' )->justReturn( '' );
		// The Terminal tab names the page the form is on (#2968): the
		// shortcode-page lookup has already answered that it is on none.
		Functions\when( 'get_transient' )->justReturn( array( 'ffc_form:10' => 0, 'ffc_form:42' => 0 ) );
		// The layout metabox's "Load" dropdown now lists the DB template pool
		// (#865) via CertTemplateReader::list_for_editor() → get_posts(); an
		// empty pool keeps the rendered <select> absent for these tests.
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'checked' )->justReturn( '' );
		Functions\when( 'selected' )->justReturn( '' );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_parse_args' )->alias(
			function ( $args, $defaults = array() ) {
				return is_array( $args ) ? array_merge( $defaults, $args ) : $defaults;
			}
		);
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		// The email metabox's Global/Custom heuristic (#964) normalises via
		// wp_strip_all_tags when deciding whether a form has a custom email.
		Functions\when( 'wp_strip_all_tags' )->alias( static function ( $s ) {
			return trim( (string) strip_tags( (string) $s ) );
		} );
		Functions\when( 'absint' )->alias( fn( $v ) => abs( (int) $v ) );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'number_format_i18n' )->alias( fn( $n ) => (string) $n );
		Functions\when( 'wp_json_encode' )->alias( fn( $d ) => json_encode( $d ) );
		Functions\when( 'admin_url' )->alias( fn( $p = '' ) => 'https://example.com/wp-admin/' . $p );
		Functions\when( 'wp_editor' )->alias(
			function ( $content, $id ) {
				echo '<textarea id="' . $id . '">' . $content . '</textarea>';
			}
		);
		// The geofence metabox (rendered through this renderer) now enqueues
		// its UI-wiring asset instead of echoing inline <script>; stub the
		// enqueue so the render path doesn't fatal under Brain\Monkey.
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		// The email metabox now also localizes the "Restore Default Text"
		// button data; stub it alongside the enqueue.
		Functions\when( 'wp_localize_script' )->justReturn( null );

		$this->renderer = new FormEditorMetaboxRenderer();
	}

	protected function tearDown(): void {
		FormSubmissionCountWpdb::restore();
		Monkey\tearDown();
		parent::tearDown();
	}

	// ==================================================================
	// render_shortcode_metabox()
	// ==================================================================

	public function test_render_shortcode_metabox_shows_shortcode(): void {
		$post = Mockery::mock( 'WP_Post' );
		$post->ID = 42;

		ob_start();
		$this->renderer->render_shortcode_metabox( $post );
		$output = ob_get_clean();

		$this->assertStringContainsString( '[ffc_form id="42"]', $output );
		$this->assertStringContainsString( 'ffc-shortcode-display', $output );
		$this->assertStringContainsString( '{{field_name}}', $output );
	}

	// ==================================================================
	// render_box_layout()
	// ==================================================================

	public function test_render_box_layout_outputs_html(): void {
		$post = Mockery::mock( 'WP_Post' );
		$post->ID = 10;

		ob_start();
		$this->renderer->render_box_layout( $post );
		$output = ob_get_clean();

		$this->assertNotEmpty( $output );
	}

	// ==================================================================
	// render_box_builder()
	// ==================================================================

	public function test_render_box_builder_outputs_html(): void {
		$post = Mockery::mock( 'WP_Post' );
		$post->ID = 10;
		$post->post_status = 'publish';

		Functions\when( 'get_post_meta' )->alias( function ( $id, $key, $single ) {
			if ( $key === '_ffc_form_fields' ) return array();
			return '';
		} );

		ob_start();
		$this->renderer->render_box_builder( $post );
		$output = ob_get_clean();

		$this->assertNotEmpty( $output );
	}

	// ==================================================================
	// render_box_restriction()
	// ==================================================================

	public function test_render_box_restriction_outputs_html(): void {
		$post = Mockery::mock( 'WP_Post' );
		$post->ID = 10;

		ob_start();
		$this->renderer->render_box_restriction( $post );
		$output = ob_get_clean();

		$this->assertNotEmpty( $output );
	}

	// ==================================================================
	// render_field_row()
	// ==================================================================

	public function test_render_field_row_outputs_field_html(): void {
		$field = array(
			'type'    => 'text',
			'name'    => 'test_field',
			'label'   => 'Test Field',
			'required' => true,
		);

		ob_start();
		$this->renderer->render_field_row( 0, $field );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'test_field', $output );
		$this->assertStringContainsString( 'Test Field', $output );
	}

	// ==================================================================
	// render_tabbed_container()
	// ==================================================================

	public function test_render_tabbed_container_outputs_nav_and_panels(): void {
		$post = Mockery::mock( 'WP_Post' );
		$post->ID = 10;
		$post->post_status = 'publish';

		Functions\when( 'get_post_meta' )->alias( function ( $id, $key, $single ) {
			if ( $key === '_ffc_form_fields' ) return array();
			return '';
		} );

		ob_start();
		$this->renderer->render_tabbed_container( $post );
		$output = ob_get_clean();

		// Vertical tab nav with all seven tabs.
		$this->assertStringContainsString( 'role="tablist"', $output );
		$this->assertStringContainsString( 'aria-orientation="vertical"', $output );
		foreach ( array( 'layout', 'builder', 'restriction', 'email', 'time', 'geolocation', 'quiz', 'operator' ) as $key ) {
			$this->assertStringContainsString( 'id="ffc-tabnav-' . $key . '"', $output );
			$this->assertStringContainsString( 'id="ffc-tabpanel-' . $key . '"', $output );
		}

		// First tab is the active/selected one; the rest are not.
		$this->assertStringContainsString( 'aria-selected="true"', $output );
		$this->assertStringContainsString( 'aria-selected="false"', $output );

		// Registry icons are present in the nav and in each panel title.
		$this->assertStringContainsString( 'ffc-vtabs__icon ffc-icon-file', $output );
		$this->assertStringNotContainsString( 'dashicons', $output );
	}

	public function test_every_tab_master_names_a_toggle_the_panels_render(): void {
		$post              = Mockery::mock( 'WP_Post' );
		$post->ID          = 10;
		$post->post_status = 'publish';
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => '_ffc_form_fields' === $key ? array() : '' );

		ob_start();
		$this->renderer->render_tabbed_container( $post );
		$output = (string) ob_get_clean();

		preg_match_all( '/id="ffc-tabnav-([a-z]+)"[^>]*?data-ffc-tab-masters="([^"]+)"/', $output, $m, PREG_SET_ORDER );
		$tabs = array_column( $m, 1 );
		$this->assertSame( array( 'restriction', 'email', 'time', 'geolocation', 'terminal', 'quiz', 'operator' ), $tabs, 'Layout and Fields have no master; every other tab does' );
		foreach ( $m as $match ) {
			foreach ( explode( ' ', $match[2] ) as $id ) {
				$this->assertStringContainsString( 'id="' . $id . '"', $output, $match[1] . ' names a master no panel renders, so its dot would never light' );
			}
		}
		$this->assertStringContainsString( 'data-ffc-state-on="On" data-ffc-state-off="Off"', $output );
	}

	/**
	 * Every field a dot waits for (#1755) must exist in the panels, or the tab
	 * reads as pending forever. Selectors are `#id` or `[name="…"]` only, so
	 * each part can be checked against the markup.
	 */
	public function test_every_requirement_names_a_field_the_panels_render(): void {
		// The selectors carry quotes, so escape attributes as WordPress does.
		Functions\when( 'esc_attr' )->alias( static fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES ) );
		$post              = Mockery::mock( 'WP_Post' );
		$post->ID          = 10;
		$post->post_status = 'publish';
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => '_ffc_form_fields' === $key ? array() : '' );

		ob_start();
		$this->renderer->render_tabbed_container( $post );
		$output = (string) ob_get_clean();

		preg_match_all( '/data-ffc-(?:requires|tab-needs)="([^"]+)"/', $output, $m );
		$this->assertGreaterThanOrEqual( 7, count( $m[1] ), 'Four restrictions, the date window and GPS require a field, and the Time tab needs the schedule.' );
		// A part may be absent on purpose -- the location picker prints only
		// when locations are registered -- but every list must reach a field.
		foreach ( $m[1] as $list ) {
			$found = 0;
			foreach ( array_map( 'trim', explode( ',', html_entity_decode( $list, ENT_QUOTES ) ) ) as $selector ) {
				if ( 1 === preg_match( '/^#([\w-]+)$/', $selector, $id ) ) {
					$found += (int) str_contains( $output, 'id="' . $id[1] . '"' );
					continue;
				}
				$this->assertSame( 1, preg_match( '/^\[name="([^"]+)"\]$/', $selector, $name ), "$selector is neither #id nor [name]" );
				$found += (int) str_contains( $output, 'name="' . htmlspecialchars( $name[1], ENT_QUOTES ) . '"' );
			}
			$this->assertGreaterThan( 0, $found, "No field of '$list' is in the panels, so its dot would read as pending forever" );
		}
		$this->assertStringContainsString( 'data-ffc-state-pending="Incomplete"', $output );
	}

	public function test_the_time_tab_needs_the_schedule_only_while_the_tag_is_required(): void {
		Functions\when( 'esc_attr' )->alias( static fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES ) );
		$post              = Mockery::mock( 'WP_Post' );
		$post->ID          = 10;
		$post->post_status = 'publish';
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => '_ffc_form_fields' === $key ? array() : '' );

		Functions\when( 'get_option' )->justReturn( array( 'required_certificate_tags' => "{{auth_code}}\n{{schedule}}" ) );
		ob_start();
		$this->renderer->render_tabbed_container( $post );
		$this->assertMatchesRegularExpression( '/id="ffc-tabnav-time"[^>]*data-ffc-tab-needs="[^"]*class_time_start/', (string) ob_get_clean() );

		Functions\when( 'get_option' )->justReturn( array( 'required_certificate_tags' => '{{auth_code}}', 'required_form_fields' => array() ) );
		ob_start();
		$this->renderer->render_tabbed_container( $post );
		$this->assertDoesNotMatchRegularExpression( '/data-ffc-tab-needs=/', (string) ob_get_clean() );
	}
}
