<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Generators\QRCodeGenerator;

/**
 * Tests for QRCodeGenerator: placeholder parsing, parameter validation,
 * error correction mapping, HTML formatting, and cache logic.
 *
 * @covers \FreeFormCertificate\Generators\QRCodeGenerator
 */
class QRCodeGeneratorTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private QRCodeGenerator $generator;
	private \ReflectionClass $ref;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		// Mock $wpdb for DatabaseHelperTrait
		global $wpdb;
		$wpdb = Mockery::mock( 'wpdb' )->makePartial();
		$wpdb->prefix = 'wp_';
		$wpdb->last_error = '';
		$wpdb->shouldReceive( 'prepare' )->andReturn( 'QUERY' )->byDefault();
		$wpdb->shouldReceive( 'get_var' )->andReturn( null )->byDefault();
		$wpdb->shouldReceive( 'get_row' )->andReturn( null )->byDefault();
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() )->byDefault();
		$wpdb->shouldReceive( 'query' )->andReturn( 0 )->byDefault();
		$wpdb->shouldReceive( 'update' )->andReturn( 1 )->byDefault();

		// Global WP stubs
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'absint' )->alias( function( $val ) { return abs( intval( $val ) ); } );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'apply_filters' )->alias( function() { $args = func_get_args(); return $args[1] ?? null; } );
		Functions\when( 'wp_delete_file' )->alias( function( $f ) { if ( file_exists( $f ) ) { @unlink( $f ); } } );
		// generate() prefers wp_tempnam() when it exists. Stubbed here so the
		// branch is chosen rather than inherited from whichever earlier class
		// taught Patchwork the function (#2091); the fallback without it is
		// QRCodeGeneratorTempFileTest's, in a process of its own.
		Functions\when( 'wp_tempnam' )->alias( static fn( $prefix = '' ) => tempnam( sys_get_temp_dir(), (string) $prefix ) );

		$this->generator = new QRCodeGenerator();
		$this->ref = new \ReflectionClass( QRCodeGenerator::class );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Helper: invoke private method
	 */
	private function invokePrivate( string $method, array $args = [] ) {
		$m = $this->ref->getMethod( $method );
		$m->setAccessible( true );
		return $m->invoke( $this->generator, ...$args );
	}

	// ==================================================================
	// parse_placeholder_params() — Placeholder parsing
	// ==================================================================

	public function test_parse_default_placeholder(): void {
		$params = $this->invokePrivate( 'parse_placeholder_params', [ '{{qr_code}}' ] );

		$this->assertSame( 200, $params['size'] );
		$this->assertSame( 2, $params['margin'] );
		$this->assertSame( 'M', $params['error_level'] );
	}

	public function test_parse_single_size_param(): void {
		$params = $this->invokePrivate( 'parse_placeholder_params', [ '{{qr_code:size=150}}' ] );

		$this->assertSame( 150, $params['size'] );
		$this->assertSame( 2, $params['margin'] );   // default
		$this->assertSame( 'M', $params['error_level'] ); // default
	}

	public function test_parse_all_params(): void {
		$params = $this->invokePrivate( 'parse_placeholder_params', [ '{{qr_code:size=300:margin=0:error=H}}' ] );

		$this->assertSame( 300, $params['size'] );
		$this->assertSame( 0, $params['margin'] );
		$this->assertSame( 'H', $params['error_level'] );
	}

	public function test_parse_margin_only(): void {
		$params = $this->invokePrivate( 'parse_placeholder_params', [ '{{qr_code:margin=5}}' ] );

		$this->assertSame( 200, $params['size'] );  // default
		$this->assertSame( 5, $params['margin'] );
	}

	public function test_parse_error_level_only(): void {
		$params = $this->invokePrivate( 'parse_placeholder_params', [ '{{qr_code:error=L}}' ] );

		$this->assertSame( 'L', $params['error_level'] );
	}

	public function test_parse_lowercase_error_converts_to_uppercase(): void {
		$params = $this->invokePrivate( 'parse_placeholder_params', [ '{{qr_code:error=h}}' ] );

		$this->assertSame( 'H', $params['error_level'] );
	}

	// ==================================================================
	// Validation ranges
	// ==================================================================

	public function test_size_below_minimum_clamped_to_50(): void {
		$params = $this->invokePrivate( 'parse_placeholder_params', [ '{{qr_code:size=10}}' ] );

		$this->assertSame( 50, $params['size'] );
	}

	public function test_size_above_maximum_clamped_to_1000(): void {
		$params = $this->invokePrivate( 'parse_placeholder_params', [ '{{qr_code:size=5000}}' ] );

		$this->assertSame( 1000, $params['size'] );
	}

	public function test_margin_negative_becomes_absolute_value(): void {
		// absint(-5) = 5, then max(0, min(10, 5)) = 5
		$params = $this->invokePrivate( 'parse_placeholder_params', [ '{{qr_code:margin=-5}}' ] );

		$this->assertSame( 5, $params['margin'] );
	}

	public function test_margin_above_maximum_clamped_to_10(): void {
		$params = $this->invokePrivate( 'parse_placeholder_params', [ '{{qr_code:margin=99}}' ] );

		$this->assertSame( 10, $params['margin'] );
	}

	public function test_invalid_error_level_defaults_to_M(): void {
		$params = $this->invokePrivate( 'parse_placeholder_params', [ '{{qr_code:error=X}}' ] );

		$this->assertSame( 'M', $params['error_level'] );
	}

	public function test_part_without_equals_is_ignored(): void {
		$params = $this->invokePrivate( 'parse_placeholder_params', [ '{{qr_code:invalid:size=150}}' ] );

		$this->assertSame( 150, $params['size'] );
	}

	// ==================================================================
	// get_error_correction_constant() — Error level mapping
	// ==================================================================

	public function test_error_level_L(): void {
		$constant = $this->invokePrivate( 'get_error_correction_constant', [ 'L' ] );
		$this->assertSame( QR_ECLEVEL_L, $constant );
	}

	public function test_error_level_M(): void {
		$constant = $this->invokePrivate( 'get_error_correction_constant', [ 'M' ] );
		$this->assertSame( QR_ECLEVEL_M, $constant );
	}

	public function test_error_level_Q(): void {
		$constant = $this->invokePrivate( 'get_error_correction_constant', [ 'Q' ] );
		$this->assertSame( QR_ECLEVEL_Q, $constant );
	}

	public function test_error_level_H(): void {
		$constant = $this->invokePrivate( 'get_error_correction_constant', [ 'H' ] );
		$this->assertSame( QR_ECLEVEL_H, $constant );
	}

	public function test_error_level_lowercase_resolves(): void {
		$constant = $this->invokePrivate( 'get_error_correction_constant', [ 'h' ] );
		$this->assertSame( QR_ECLEVEL_H, $constant );
	}

	public function test_error_level_unknown_defaults_to_M(): void {
		$constant = $this->invokePrivate( 'get_error_correction_constant', [ 'Z' ] );
		$this->assertSame( QR_ECLEVEL_M, $constant );
	}

	// ==================================================================
	// format_as_img_tag() — HTML output
	// ==================================================================

	public function test_format_img_tag_generates_correct_html(): void {
		$base64 = base64_encode( 'fake-png-data' );
		$html = $this->invokePrivate( 'format_as_img_tag', [ $base64, 200 ] );

		$this->assertStringContainsString( '<img src="data:image/png;base64,', $html );
		$this->assertStringContainsString( $base64, $html );
		$this->assertStringContainsString( 'width:200px', $html );
		$this->assertStringContainsString( 'height:200px', $html );
		$this->assertStringContainsString( 'alt="QR Code"', $html );
	}

	public function test_format_img_tag_different_size(): void {
		$html = $this->invokePrivate( 'format_as_img_tag', [ 'abc123', 300 ] );

		$this->assertStringContainsString( 'width:300px', $html );
		$this->assertStringContainsString( 'height:300px', $html );
	}

	public function test_format_img_tag_empty_base64_returns_empty(): void {
		$html = $this->invokePrivate( 'format_as_img_tag', [ '', 200 ] );

		$this->assertSame( '', $html );
	}

	// ==================================================================
	// is_cache_enabled() — Settings check
	// ==================================================================

	public function test_cache_disabled_by_default(): void {
		// get_option returns empty array, no qr_cache_enabled key
		$enabled = $this->invokePrivate( 'is_cache_enabled', [] );
		$this->assertFalse( $enabled );
	}

	public function test_cache_enabled_when_setting_is_1(): void {
		Functions\when( 'get_option' )->justReturn(
			array( 'qr_cache_enabled' => 1 )
		);

		// Need to recreate generator to pick up new setting
		$gen = new QRCodeGenerator();
		$ref = new \ReflectionClass( $gen );
		$m = $ref->getMethod( 'is_cache_enabled' );
		$m->setAccessible( true );

		$this->assertTrue( $m->invoke( $gen ) );
	}

	public function test_cache_enabled_when_the_toggle_stored_a_boolean(): void {
		// The two writers of this key disagree on its type: the tab's form
		// save stores int 1, while the autosave endpoint — which is what
		// flipping the switch actually calls — stores a PHP boolean through
		// RequestInput::is_truthy(). The old check was `1 === $value`, and
		// `1 === true` is false, so turning the cache on from the UI left it
		// off (#1060).
		Functions\when( 'get_option' )->justReturn(
			array( 'qr_cache_enabled' => true )
		);

		$gen = new QRCodeGenerator();
		$ref = new \ReflectionClass( $gen );
		$m   = $ref->getMethod( 'is_cache_enabled' );
		$m->setAccessible( true );

		$this->assertTrue( $m->invoke( $gen ) );
	}

	// ==================================================================
	// generate() — QR Code generation
	// ==================================================================

	public function test_generate_empty_url_returns_empty(): void {
		$result = $this->generator->generate( '' );

		$this->assertSame( '', $result );
	}

	public function test_generate_produces_base64_output(): void {
		$result = $this->generator->generate( 'https://example.com/verify?t=abc123' );

		$this->assertNotEmpty( $result );
		// Verify it's valid base64
		$decoded = base64_decode( $result, true );
		$this->assertNotFalse( $decoded );
		// Should be a PNG (starts with PNG signature)
		$this->assertStringContainsString( 'PNG', $decoded );
	}

	public function test_generate_with_custom_params(): void {
		$params = array( 'size' => 300, 'margin' => 0, 'error_level' => 'H' );
		$result = $this->generator->generate( 'https://example.com', $params );

		$this->assertNotEmpty( $result );
	}

	// ==================================================================
	// parse_and_generate() — Full workflow
	// ==================================================================

	public function test_parse_and_generate_returns_img_tag(): void {
		$html = $this->generator->parse_and_generate(
			'{{qr_code:size=100}}',
			'https://example.com/verify?t=test123'
		);

		$this->assertStringContainsString( '<img src="data:image/png;base64,', $html );
		$this->assertStringContainsString( 'width:100px', $html );
	}

	public function test_parse_and_generate_default_params(): void {
		$html = $this->generator->parse_and_generate(
			'{{qr_code}}',
			'https://example.com'
		);

		$this->assertStringContainsString( 'width:200px', $html );
	}

	public function test_generate_draws_at_a_lower_level_when_the_asked_one_holds_too_little(): void {
		// #2660: 1,500 bytes exceed H (1273) and fit Q (1663).
		Functions\when( 'esc_html' )->returnArg();
		$base64 = $this->generator->generate( 'https://example.com/?' . str_repeat( 'x', 1500 ), array( 'error_level' => 'H' ) );

		$this->assertNotSame( '', $base64 );
		$this->assertStringStartsWith( "\x89PNG", (string) base64_decode( $base64, true ) );
	}

	public function test_generate_refuses_what_no_level_holds_without_the_library_writing_a_log(): void {
		$log = dirname( __DIR__, 2 ) . '/libs/phpqrcode/errors.txt';
		$this->assertFileDoesNotExist( $log, 'Precondition: no log left by an earlier run.' );

		$this->assertSame( '', $this->generator->generate( 'https://example.com/?' . str_repeat( 'x', 4000 ) ) );

		// The library itself, on overflow: it also leaves an output buffer
		// open, which the capacity check in generate() keeps it from reaching.
		$level = ob_get_level();
		\QRcode::png( str_repeat( 'x', 4000 ), false, QR_ECLEVEL_L );
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}

		$this->assertFileDoesNotExist( $log, 'The library must never write into the plugin folder (#2660).' );
	}

	public function test_a_document_prints_its_link_where_no_code_can_be_drawn(): void {
		Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_html__' )->returnArg();
		$url = 'https://example.com/valid?' . str_repeat( 'x', 4000 );

		$html = $this->generator->parse_and_generate( '{{qr_code:size=120}}', $url );

		$this->assertStringContainsString( 'class="ffc-qr-fallback"', $html );
		$this->assertStringContainsString( 'width:120px', $html );
		$this->assertStringContainsString( 'Verify this document at:', $html );
		$this->assertStringContainsString( $url, $html );
		$this->assertStringNotContainsString( '<img', $html );
	}

	public function test_the_fallback_prints_a_signed_link_without_its_payload(): void {
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		$payload = str_repeat( 'q', 4000 );

		$html = $this->generator->parse_and_generate( '{{qr_code:size=90}}', 'https://example.com/valid#t=abc&s=' . $payload );

		$this->assertStringContainsString( 'https://example.com/valid#t=abc<', $html );
		$this->assertStringNotContainsString( $payload, $html, 'A reader cannot type the signed payload.' );
		$this->assertSame( '', $this->invokePrivate( 'format_fallback', array( '', 90 ) ) );
	}

	public function test_a_logo_goes_when_only_it_keeps_the_certificate_code_from_fitting(): void {
		// #2660: 1,400 bytes exceed H (1273), which a logo forces, and fit Q.
		$memo = new \ReflectionProperty( \FreeFormCertificate\Generators\QrLogo::class, 'memo' );
		$memo->setAccessible( true );
		$memo->setValue( null, array( 7 => 'data:image/png;base64,iVBORw0KGgo=' ) );
		Functions\when( 'get_option' )->justReturn( array( 'qr_design_on_certificate' => '1', 'qr_design_logo_id' => 7 ) );
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();

		try {
			$html = ( new QRCodeGenerator() )->parse_and_generate( '{{qr_code:size=200}}', 'https://example.com/valid?' . str_repeat( 'x', 1400 ) );
		} finally {
			$memo->setValue( null, array() );
		}

		$this->assertStringContainsString( 'data:image/svg+xml;base64,', $html, 'A code is drawn, not the text fallback.' );
		preg_match( '/base64,([^"]+)"/', $html, $m );
		$this->assertStringNotContainsString( 'iVBORw0KGgo', (string) base64_decode( $m[1] ?? '', true ), 'Drawn without the logo.' );
	}

	public function test_the_plan_keeps_a_logo_only_while_h_holds_the_text(): void {
		// #2664: the decision the editor's note and generation share.
		$this->assertSame( array( 'level' => 'H', 'logo' => true ), QRCodeGenerator::plan( 'https://example.com/valid', 'M', true ) );
		$this->assertSame( array( 'level' => 'M', 'logo' => false ), QRCodeGenerator::plan( str_repeat( 'x', 1400 ), 'M', true ), 'Too long for H: the logo goes and the M asked for stays.' );
		$this->assertSame( array( 'level' => 'Q', 'logo' => false ), QRCodeGenerator::plan( str_repeat( 'x', 1400 ), 'H', false ), 'Too long for H, no logo: lowered.' );
		$this->assertSame( array( 'level' => null, 'logo' => false ), QRCodeGenerator::plan( str_repeat( 'x', 4000 ), 'L', true ) );
	}

	public function test_parse_and_generate_empty_url_returns_empty(): void {
		$html = $this->generator->parse_and_generate( '{{qr_code}}', '' );

		$this->assertSame( '', $html );
	}

	// ==================================================================
	// Defaults from settings
	// ==================================================================

	public function test_defaults_loaded_from_settings(): void {
		Functions\when( 'get_option' )->justReturn( array(
			'qr_default_size'        => '300',
			'qr_default_margin'      => '0',
			'qr_default_error_level' => 'H',
		) );

		$gen = new QRCodeGenerator();
		$ref = new \ReflectionClass( $gen );
		$prop = $ref->getProperty( 'defaults' );
		$prop->setAccessible( true );
		$defaults = $prop->getValue( $gen );

		$this->assertSame( 300, $defaults['size'] );
		$this->assertSame( 0, $defaults['margin'] );
		$this->assertSame( 'H', $defaults['error_level'] );
	}

	public function test_defaults_unchanged_when_no_settings(): void {
		$prop = $this->ref->getProperty( 'defaults' );
		$prop->setAccessible( true );
		$defaults = $prop->getValue( $this->generator );

		$this->assertSame( 200, $defaults['size'] );
		$this->assertSame( 2, $defaults['margin'] );
		$this->assertSame( 'M', $defaults['error_level'] );
	}

	// ──────────────────────────────────────────────────────────────────.
	// clear_cache() — the wp_ffc_submissions.qr_code_cache column write
	// path. Two branches: per-submission (UPDATE WHERE id) and full wipe
	// (UPDATE … WHERE qr_code_cache IS NOT NULL). Both bail when the
	// cache column doesn't exist on the table.
	// ──────────────────────────────────────────────────────────────────.

	public function test_clear_cache_returns_false_when_cache_column_missing(): void {
		// DatabaseHelperTrait::column_exists() runs a SHOW COLUMNS query.
		// Default get_results stub returns [], so the column is treated
		// as missing and clear_cache() short-circuits to false without
		// attempting any UPDATE.
		global $wpdb;
		$wpdb->shouldNotReceive( 'update' );
		$wpdb->shouldNotReceive( 'query' );

		$this->assertFalse( $this->generator->clear_cache( 42 ) );
		$this->assertFalse( $this->generator->clear_cache( 0 ) );
	}

	public function test_clear_cache_single_submission_uses_update_by_id(): void {
		global $wpdb;
		// Override the default get_results so the column-existence check
		// returns a row (column present).
		$wpdb->shouldReceive( 'get_results' )
			->andReturn( array( (object) array( 'Field' => 'qr_code_cache' ) ) );

		$captured = array();
		$wpdb->shouldReceive( 'update' )
			->once()
			->andReturnUsing(
				function ( $table, $data, $where ) use ( &$captured ) {
					$captured = compact( 'table', 'data', 'where' );
					return 1;
				}
			);

		$this->assertTrue( $this->generator->clear_cache( 42 ) );
		$this->assertSame( 'wp_ffc_submissions', $captured['table'] );
		$this->assertNull( $captured['data']['qr_code_cache'], 'qr_code_cache must be NULLed' );
		$this->assertSame( 42, $captured['where']['id'] );
	}

	public function test_clear_cache_all_submissions_runs_bulk_update_query(): void {
		// The bulk clear goes through SubmissionWriter::clearQrCodeCache() (#3049),
		// which also clears the repository's object cache.
		Functions\when( 'wp_cache_supports' )->justReturn( false );
		Functions\when( 'wp_cache_flush' )->justReturn( true );
		global $wpdb;
		$wpdb->shouldReceive( 'get_results' )
			->andReturn( array( (object) array( 'Field' => 'qr_code_cache' ) ) );

		// The bulk wipe path composes its UPDATE via wpdb->prepare;
		// capture the template at that boundary to verify the shape.
		$sql_captured = null;
		$wpdb->shouldReceive( 'prepare' )
			->andReturnUsing(
				function ( $sql ) use ( &$sql_captured ) {
					$sql_captured = $sql;
					return $sql;
				}
			);
		$wpdb->shouldReceive( 'query' )->once()->andReturn( 7 );

		$this->assertTrue( $this->generator->clear_cache( 0 ) );
		$this->assertStringContainsString( 'SET qr_code_cache = NULL', (string) $sql_captured );
		$this->assertStringContainsString( 'IS NOT NULL', (string) $sql_captured );
	}

	public function test_clear_cache_returns_false_when_no_rows_affected(): void {
		// The bulk clear goes through SubmissionWriter::clearQrCodeCache() (#3049),
		// which also clears the repository's object cache.
		Functions\when( 'wp_cache_supports' )->justReturn( false );
		Functions\when( 'wp_cache_flush' )->justReturn( true );
		// Even with the column present, if nothing was cached the bulk
		// query reports 0 affected rows — surface that as false so the
		// admin maintenance tool can say "nothing to clear".
		global $wpdb;
		$wpdb->shouldReceive( 'get_results' )
			->andReturn( array( (object) array( 'Field' => 'qr_code_cache' ) ) );
		$wpdb->shouldReceive( 'query' )->once()->andReturn( 0 );

		$this->assertFalse( $this->generator->clear_cache( 0 ) );
	}

	// ──────────────────────────────────────────────────────────────────.
	// get_cache_stats() — read-only summary used by Settings → Cache.
	// ──────────────────────────────────────────────────────────────────.

	public function test_get_cache_stats_returns_disabled_shape_when_column_missing(): void {
		// Default get_results → empty → column missing.
		$stats = $this->generator->get_cache_stats();

		$this->assertFalse( $stats['enabled'] );
		$this->assertSame( 0, $stats['total_submissions'] );
		$this->assertSame( 0, $stats['cached_qr_codes'] );
		$this->assertSame( '0 KB', $stats['cache_size'] );
		$this->assertSame( 'N/A', $stats['cache_dir'] );
	}

	public function test_get_cache_stats_counts_total_and_cached_when_column_present(): void {
		// Mirror test_cache_enabled_when_setting_is_1: the class-internal
		// get_option() resolves through the namespaced stub, not the
		// global one.
		Functions\when( 'get_option' )->justReturn(
			array( 'qr_cache_enabled' => 1 )
		);

		global $wpdb;
		$wpdb->shouldReceive( 'get_results' )
			->andReturn( array( (object) array( 'Field' => 'qr_code_cache' ) ) );

		// Two consecutive get_var() calls: total then cached.
		$count = 0;
		$wpdb->shouldReceive( 'get_var' )
			->andReturnUsing(
				function () use ( &$count ) {
					return ( ++$count === 1 ) ? '120' : '50';
				}
			);

		$stats = $this->generator->get_cache_stats();

		$this->assertTrue( $stats['enabled'] );
		$this->assertSame( 120, $stats['total_submissions'] );
		$this->assertSame( 50, $stats['cached_qr_codes'] );
		$this->assertIsString( $stats['cache_size'] );
		$this->assertStringContainsString( 'qr_code_cache', $stats['cache_dir'] );
	}

	// ──────────────────────────────────────────────────────────────────.
	// generate_magic_link_qr() — the helper PdfGenerator delegates to
	// when the certificate template carries the magic-link QR variant.
	// Only the two early-return branches are unit-testable here; the
	// happy path drives \QRcode::png and is exercised by integration
	// tests.
	// ──────────────────────────────────────────────────────────────────.

	public function test_generate_magic_link_qr_returns_empty_when_submission_not_found(): void {
		// wpdb->get_var default is null → "no such submission".
		$this->assertSame( '', $this->generator->generate_magic_link_qr( 999 ) );
	}

	public function test_generate_magic_link_qr_returns_empty_when_magic_token_blank(): void {
		global $wpdb;
		// Submission exists but its magic_token column is empty — same
		// contract: no token, no link, no QR.
		// The token is read through SubmissionRepository::findMagicTokenById() (#3049).
		$wpdb->shouldReceive( 'get_var' )->andReturn( '' );

		$this->assertSame( '', $this->generator->generate_magic_link_qr( 7 ) );
	}

	// ──────────────────────────────────────────────────────────────────.
	// get_from_cache() / save_to_cache() — the per-submission cache
	// read/write the parse_and_generate() path uses when a submission_id
	// is supplied and caching is on. Private; driven via reflection.
	// ──────────────────────────────────────────────────────────────────.

	public function test_get_from_cache_returns_false_when_column_missing(): void {
		// Default get_results → [] → column treated as absent.
		$this->assertFalse( $this->invokePrivate( 'get_from_cache', array( 5 ) ) );
	}

	public function test_get_from_cache_returns_cached_value_when_present(): void {
		global $wpdb;
		$wpdb->shouldReceive( 'get_results' )
			->andReturn( array( (object) array( 'Field' => 'qr_code_cache' ) ) );
		$wpdb->shouldReceive( 'get_var' )->andReturn( 'CACHEDB64' );

		$this->assertSame( 'CACHEDB64', $this->invokePrivate( 'get_from_cache', array( 5 ) ) );
	}

	public function test_get_from_cache_returns_false_when_value_empty(): void {
		global $wpdb;
		$wpdb->shouldReceive( 'get_results' )
			->andReturn( array( (object) array( 'Field' => 'qr_code_cache' ) ) );
		$wpdb->shouldReceive( 'get_var' )->andReturn( '' );

		$this->assertFalse( $this->invokePrivate( 'get_from_cache', array( 5 ) ) );
	}

	public function test_save_to_cache_updates_when_column_present(): void {
		global $wpdb;
		$wpdb->shouldReceive( 'get_results' )
			->andReturn( array( (object) array( 'Field' => 'qr_code_cache' ) ) );

		$captured = array();
		$wpdb->shouldReceive( 'update' )
			->once()
			->andReturnUsing(
				function ( $table, $data, $where ) use ( &$captured ) {
					$captured = compact( 'table', 'data', 'where' );
					return 1;
				}
			);

		$this->assertTrue( $this->invokePrivate( 'save_to_cache', array( 42, 'NEWB64' ) ) );
		$this->assertSame( 'wp_ffc_submissions', $captured['table'] );
		$this->assertSame( 'NEWB64', $captured['data']['qr_code_cache'] );
		$this->assertSame( 42, $captured['where']['id'] );
	}

	public function test_save_to_cache_returns_false_on_update_failure(): void {
		global $wpdb;
		$wpdb->shouldReceive( 'get_results' )
			->andReturn( array( (object) array( 'Field' => 'qr_code_cache' ) ) );
		$wpdb->shouldReceive( 'update' )->andReturn( false );

		$this->assertFalse( $this->invokePrivate( 'save_to_cache', array( 42, 'B64' ) ) );
	}

	// ──────────────────────────────────────────────────────────────────.
	// parse_and_generate() — the cache-hit short-circuit and the
	// cache-write-after-generate paths (submission_id + caching on).
	// ──────────────────────────────────────────────────────────────────.

	public function test_parse_and_generate_serves_from_cache_when_available(): void {
		Functions\when( 'get_option' )->justReturn(
			array( 'qr_cache_enabled' => 1 )
		);
		global $wpdb;
		// Column present + cached value → cache-hit branch (no \QRcode render).
		$wpdb->shouldReceive( 'get_results' )
			->andReturn( array( (object) array( 'Field' => 'qr_code_cache' ) ) );
		$wpdb->shouldReceive( 'get_var' )->andReturn( 'CACHEDB64' );

		$html = $this->generator->parse_and_generate( '{{qr_code}}', 'https://example.com', 5 );

		$this->assertStringContainsString( 'CACHEDB64', $html );
		$this->assertStringContainsString( '<img', $html );
	}

	public function test_parse_and_generate_caches_after_generation_on_miss(): void {
		Functions\when( 'get_option' )->justReturn(
			array( 'qr_cache_enabled' => 1 )
		);
		global $wpdb;
		// Column present, but nothing cached yet → generate then save_to_cache.
		$wpdb->shouldReceive( 'get_results' )
			->andReturn( array( (object) array( 'Field' => 'qr_code_cache' ) ) );
		$wpdb->shouldReceive( 'get_var' )->andReturn( null );
		$wpdb->shouldReceive( 'update' )->once()->andReturn( 1 );

		$html = $this->generator->parse_and_generate( '{{qr_code}}', 'https://example.com', 7 );

		$this->assertStringContainsString( '<img', $html );
	}

	// ──────────────────────────────────────────────────────────────────.
	// parse_and_generate() with the global QR design applied (#1563).
	// ──────────────────────────────────────────────────────────────────.

	public function test_applied_design_draws_an_svg_and_bypasses_the_png_cache(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'qr_cache_enabled'         => 1,
				'qr_design_on_certificate' => 1,
				'qr_design_dots'           => 'dots',
				'qr_design_color'          => '#123456',
			)
		);
		global $wpdb;
		// A stored PNG would be served by the cache path; the design path must
		// not reach it, or a design change would be masked by old PNGs.
		$wpdb->shouldNotReceive( 'get_var' );
		$wpdb->shouldNotReceive( 'update' );

		$gen  = new QRCodeGenerator();
		$html = $gen->parse_and_generate( '{{qr_code:size=150:margin=1}}', 'https://example.com', 9 );

		$this->assertStringContainsString( 'src="data:image/svg+xml;base64,', $html );
		$this->assertStringContainsString( 'width:150px', $html );

		preg_match( '/base64,([^"]+)"/', $html, $m );
		$svg = base64_decode( $m[1] );
		$this->assertStringContainsString( '<circle', $svg );
		$this->assertStringContainsString( 'fill="#123456"', $svg );
		$this->assertStringContainsString( 'width="150" height="150"', $svg );
	}

	public function test_design_switched_off_keeps_the_png(): void {
		Functions\when( 'get_option' )->justReturn( array( 'qr_design_dots' => 'dots' ) );

		$html = ( new QRCodeGenerator() )->parse_and_generate( '{{qr_code}}', 'https://example.com' );

		$this->assertStringContainsString( 'src="data:image/png;base64,', $html );
	}

	public function test_applied_design_with_an_empty_url_returns_nothing(): void {
		Functions\when( 'get_option' )->justReturn( array( 'qr_design_on_certificate' => 1 ) );

		$this->assertSame( '', ( new QRCodeGenerator() )->parse_and_generate( '{{qr_code}}', '' ) );
	}

	public function test_a_framed_design_gets_its_own_height(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'qr_design_on_certificate' => 1,
				'qr_design_frame'          => 'banner',
			)
		);

		$html = ( new QRCodeGenerator() )->parse_and_generate( '{{qr_code:size=200}}', 'https://example.com' );

		$this->assertStringContainsString( 'width:200px', $html );
		$this->assertMatchesRegularExpression( '/height:(\d+)px/', $html );
		preg_match( '/height:(\d+)px/', $html, $m );
		$this->assertGreaterThan( 200, (int) $m[1] );
	}

	public function test_generate_magic_link_qr_encodes_the_verification_link(): void {
		global $wpdb;
		// The token is read through SubmissionRepository::findMagicTokenById() (#3049).
		$wpdb->shouldReceive( 'get_var' )->andReturn( 'abc123abc123abc123abc123abc123ab' );
		Functions\when( 'home_url' )->alias( static fn( $path = '' ) => 'https://example.org' . $path );

		$base64 = $this->generator->generate_magic_link_qr( 7, 120 );

		$this->assertNotSame( '', $base64 );
		$png = (string) base64_decode( $base64, true );
		$this->assertStringStartsWith( "\x89PNG", $png );
		// Same link, same parameters → the same image the plain generator draws.
		$this->assertSame(
			$this->generator->generate(
				'https://example.org/valid/#token=abc123abc123abc123abc123abc123ab',
				array( 'size' => 120 )
			),
			$base64
		);
	}

	public function test_save_to_cache_adds_the_missing_column_before_writing(): void {
		global $wpdb;
		$queries = array();
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql, ...$args ) => $sql . ' ' . implode( ',', $args ) );
		$wpdb->shouldReceive( 'query' )->andReturnUsing(
			static function ( $sql ) use ( &$queries ) {
				$queries[] = $sql;
				return 1;
			}
		);
		$wpdb->shouldReceive( 'update' )->once()->andReturn( 1 );

		$this->assertTrue( $this->invokePrivate( 'save_to_cache', array( 42, 'NEWB64' ) ) );
		$this->assertCount( 1, $queries );
		$this->assertStringContainsString( 'ALTER TABLE %i ADD COLUMN %i LONGTEXT NULL', $queries[0] );
		$this->assertStringContainsString( 'qr_code_cache', $queries[0] );
	}
}
