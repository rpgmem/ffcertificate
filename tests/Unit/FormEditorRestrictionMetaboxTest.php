<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Admin\FormEditorRestrictionMetabox;

/**
 * @covers \FreeFormCertificate\Admin\FormEditorRestrictionMetabox
 */
class FormEditorRestrictionMetaboxTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private FormEditorRestrictionMetabox $metabox;

	/** @var mixed The `$wpdb` global an earlier test left, restored afterwards. */
	private $wpdb_backup;

	/** @var bool Whether `$wpdb` was set before this test. */
	private bool $had_wpdb = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'admin_url' )->alias( function ( $p = '' ) { return '/wp-admin/' . $p; } );
		Functions\when( 'esc_html_e' )->alias( function ( $text ) { echo $text; } );
		Functions\when( 'esc_attr_e' )->alias( function ( $text ) { echo $text; } );
		Functions\when( 'esc_textarea' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'checked' )->justReturn( '' );
		Functions\when( 'selected' )->justReturn( '' );
		$this->audiences_module( false );

		$this->had_wpdb    = array_key_exists( 'wpdb', $GLOBALS );
		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;

		$this->metabox = new FormEditorRestrictionMetabox();
	}

	protected function tearDown(): void {
		if ( $this->had_wpdb ) {
			$GLOBALS['wpdb'] = $this->wpdb_backup;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	private function render( $config = array() ): string {
		Functions\when( 'get_post_meta' )->justReturn( $config );
		$post     = Mockery::mock( 'WP_Post' );
		$post->ID = 55;
		ob_start();
		$this->metabox->render( $post );
		return (string) ob_get_clean();
	}

	public function test_render_outputs_restriction_section_table(): void {
		$html = $this->render();

		$this->assertStringContainsString( 'Form Restrictions', $html );
		$this->assertStringContainsString( 'form-table', $html );
	}

	public function test_render_includes_restriction_label_rows(): void {
		$html = $this->render();

		// Each toggle ships inside a .ffc-restriction-label row.
		$this->assertStringContainsString( 'ffc-restriction-label', $html );
	}

	public function test_render_does_not_throw_when_config_is_empty_string(): void {
		// get_post_meta returning '' must coerce safely.
		$html = $this->render( '' );

		$this->assertNotSame( '', $html );
	}

	public function test_render_does_not_throw_when_config_is_array(): void {
		$html = $this->render(
			array(
				'one_per_cpf'   => '1',
				'one_per_ip'    => '1',
				'require_login' => '1',
			)
		);

		$this->assertNotSame( '', $html );
	}

	private function audiences_module( bool $on ): void {
		Functions\when( 'get_option' )->alias(
			static fn( $key, $fallback = false ) => 'ffc_settings' === $key ? array( 'module_audiences_enabled' => $on ? '1' : '0' ) : $fallback
		);
	}

	/**
	 * A `$wpdb` double holding the active audiences 3 (with child 4) and 9,
	 * for the picker's reads and the save's id list.
	 */
	private function install_wpdb(): void {
		$rows = array(
			(object) array( 'id' => '3', 'name' => 'School', 'color' => '#111', 'parent_id' => null, 'status' => 'active' ),
			(object) array( 'id' => '4', 'name' => 'Grade 5', 'color' => '#222', 'parent_id' => '3', 'status' => 'active' ),
			(object) array( 'id' => '9', 'name' => 'Staff', 'color' => '#333', 'parent_id' => null, 'status' => 'active' ),
		);
		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql, ...$args ) => $sql );
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			static fn( $sql ) => false !== strpos( (string) $sql, 'SELECT audience_id, user_id' ) ? array() : $rows
		);
		$wpdb->shouldReceive( 'get_col' )->andReturn( array( '3', '4', '9' ) );
		$GLOBALS['wpdb'] = $wpdb;
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, (array) $args ) );
		Functions\when( 'sanitize_sql_orderby' )->returnArg();
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'esc_attr__' )->returnArg();
	}

	public function test_the_audience_restriction_is_not_drawn_while_the_module_is_off(): void {
		$html = $this->render( array( 'restrictions' => array( 'audience' => '1' ) ) );

		$this->assertStringNotContainsString( 'ffc_restriction_audience', $html );
		$this->assertStringNotContainsString( 'ffc_audience_restriction_field', $html );
	}

	public function test_the_audience_restriction_draws_its_toggle_and_picker_while_the_module_is_on(): void {
		$this->audiences_module( true );
		$this->install_wpdb();

		$html = $this->render(
			array(
				'restrictions'         => array( 'audience' => '1' ),
				'restricted_audiences' => array( 9, 77 ),
			)
		);

		$this->assertStringContainsString( 'id="ffc_restriction_audience"', $html );
		$this->assertStringContainsString( 'Audience members only', $html );
		$this->assertMatchesRegularExpression( '/id="ffc_audience_restriction_field"\s+class="ffc-collapsed-target"/', $html, 'An active restriction shows its picker.' );
		$this->assertMatchesRegularExpression( '/data-selected="\\[9[,\\]]/', $html, 'The stored choice is shown chosen.' );
		$this->assertStringContainsString( 'name="' . FormEditorRestrictionMetabox::AUDIENCES_FIELD . '" value="9"', $html );
		$this->assertStringNotContainsString( 'value="77"', $html, 'An audience that is gone never posts.' );
	}

	public function test_an_inactive_audience_restriction_keeps_its_picker_collapsed(): void {
		$this->audiences_module( true );
		$this->install_wpdb();

		$html = $this->render( array() );

		$this->assertMatchesRegularExpression( '/id="ffc_audience_restriction_field"\s+class="ffc-collapsed-target ffc-collapsed"/', $html );
	}

	public function test_sanitize_audiences_keeps_only_existing_audiences(): void {
		$this->install_wpdb();

		$this->assertSame( array( 9, 3 ), FormEditorRestrictionMetabox::sanitize_audiences( array( 'restricted_audiences' => array( '9', 77, 3, 'x' ) ) ) );
		$this->assertSame( array(), FormEditorRestrictionMetabox::sanitize_audiences( array() ) );
	}
}
