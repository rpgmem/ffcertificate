<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Generators\PdfGenerator;
use FreeFormCertificate\Generators\PdfHtmlRenderer;

/**
 * Tests for PdfGenerator: URL param parsing, filename generation,
 * default HTML, and submission data enrichment.
 *
 * Uses Reflection to access private methods for testing pure business logic.
 *
 * @covers \FreeFormCertificate\Generators\PdfGenerator
 * @covers \FreeFormCertificate\Generators\PdfHtmlRenderer
 */
class PdfGeneratorTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var PdfGenerator */
	private $generator;

	/** @var PdfHtmlRenderer */
	private $renderer;

	/**
	 * HTML-rendering / placeholder methods that moved to PdfHtmlRenderer
	 * in the #589 phase-2 split — invoke() reflects these on $this->renderer.
	 *
	 * @var array<int, string>
	 */
	private $renderer_methods = array(
		'generate_html',
		'generate_default_html',
		'process_qrcode_placeholders',
		'get_qr_code_target_url',
		'get_appointment_receipt_template',
	);

	/**
	 * The global $wpdb before the test, restored in tearDown().
	 *
	 * @var array{0: bool, 1: mixed}
	 */
	private $wpdb_backup = array( false, null );

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// A realistic esc_url_raw(): what it refuses comes back empty (#2344).
		Functions\when( 'esc_url_raw' )->alias(
			static fn ( $url ) => preg_match( '#^https?://[^"\'<>\s]+$#i', (string) $url ) ? (string) $url : ''
		);
		$this->wpdb_backup = array( array_key_exists( 'wpdb', $GLOBALS ), $GLOBALS['wpdb'] ?? null );
		// Several methods this class reaches are deprecated (#2089) and emit
		// the notice; stub it so each test chooses the branch rather than
		// inheriting it from an earlier class.
		\Brain\Monkey\Functions\when( '_deprecated_function' )->justReturn( null );
		// FormBackground::color() normalises the form's colour; null falls back to white.
		Functions\when( 'sanitize_hex_color' )->justReturn( null );

		// pcov does not record lines for files first autoloaded mid-test-method,
		// so the renderer's coverage would attribute to nothing. Preload the
		// extracted class here so pcov attributes its lines to this test.
		class_exists( '\\FreeFormCertificate\\Generators\\PdfHtmlRenderer' );

		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();

		// Namespaced stubs: prevent "is not defined" errors when Sprint 27 tests run first.
		// PdfGenerator is in Generators namespace.
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'home_url' )->alias( function ( $path = '' ) {
			return 'https://example.com' . $path;
		} );
		Functions\when( 'wp_parse_url' )->alias( function ( $url, $component = -1 ) {
			return parse_url( $url, $component );
		} );
		Functions\when( 'trailingslashit' )->alias( function ( $url ) {
			return rtrim( $url, '/' ) . '/';
		} );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'wp_date' )->alias( function ( $format, $ts = null, $tz = null ) {
			return gmdate( $format, $ts ?? time() );
		} );
		Functions\when( 'wp_timezone' )->alias( function () {
			return new \DateTimeZone( 'UTC' );
		} );

		$this->generator = new PdfGenerator();
		$this->renderer  = new PdfHtmlRenderer();
	}

	protected function tearDown(): void {
		if ( $this->wpdb_backup[0] ) {
			$GLOBALS['wpdb'] = $this->wpdb_backup[1];
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Invoke a private method on PdfGenerator.
	 */
	private function invoke( string $method, array $args = [] ) {
		// Methods moved to PdfHtmlRenderer (#589 phase-2) reflect on the
		// renderer instance; data-assembly methods stay on PdfGenerator.
		$is_renderer = in_array( $method, $this->renderer_methods, true );
		$target      = $is_renderer ? $this->renderer : $this->generator;
		$class       = $is_renderer ? PdfHtmlRenderer::class : PdfGenerator::class;
		$ref         = new \ReflectionMethod( $class, $method );
		$ref->setAccessible( true );
		return $ref->invokeArgs( $target, $args );
	}

	// parse_validation_url_params() / process_validation_url_placeholders()
	// moved to \FreeFormCertificate\Generators\ValidationUrlPlaceholders in
	// #649 (shared by PDF + email). Covered by ValidationUrlPlaceholdersTest.

	// 6.6.11 — removed `generate_filename()` private method tests. The
	// helper logic moved to `\FreeFormCertificate\Core\FilenameHelper::build_pdf_filename()`
	// (covered by `UtilsTest::test_build_pdf_filename_*`). The pattern of
	// calling reflection on a removed private method is no longer valid.

	// ==================================================================
	// generate_default_html()
	// ==================================================================

	public function test_default_html_contains_title(): void {
		$result = $this->invoke( 'generate_default_html', array( array(), 'My Event' ) );

		$this->assertStringContainsString( '<h1>My Event</h1>', $result );
	}

	public function test_default_html_contains_name_when_present(): void {
		$data = array( 'name' => 'John Doe' );

		$result = $this->invoke( 'generate_default_html', array( $data, 'Event' ) );

		$this->assertStringContainsString( '<h2>John Doe</h2>', $result );
	}

	public function test_default_html_no_name_when_absent(): void {
		$result = $this->invoke( 'generate_default_html', array( array(), 'Event' ) );

		$this->assertStringNotContainsString( '<h2>', $result );
	}

	public function test_default_html_contains_auth_code_when_present(): void {
		$data = array( 'auth_code' => 'ABCD1234' );

		$result = $this->invoke( 'generate_default_html', array( $data, 'Event' ) );

		// Utils::format_auth_code is real (pure function), should format the code
		$this->assertStringContainsString( 'Authenticity:', $result );
		$this->assertStringContainsString( 'ABCD', $result );
	}

	public function test_default_html_no_auth_code_when_absent(): void {
		$result = $this->invoke( 'generate_default_html', array( array(), 'Event' ) );

		$this->assertStringNotContainsString( 'Authenticity:', $result );
	}

	public function test_default_html_wraps_in_div(): void {
		$result = $this->invoke( 'generate_default_html', array( array(), 'Title' ) );

		$this->assertStringStartsWith( '<div', $result );
		$this->assertStringEndsWith( '</div>', $result );
	}

	// ==================================================================
	// enrich_submission_data()
	// ==================================================================

	public function test_enrich_adds_email_if_missing(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'date_i18n' )->justReturn( 'January 1, 2026' );

		$data = array();
		$submission = array(
			'id' => '42',
			'email' => 'john@example.com',
			'submission_date' => '2026-01-01 10:00:00',
			'magic_token' => '',
		);

		$result = $this->invoke( 'enrich_submission_data', array( $data, $submission ) );

		$this->assertSame( 'john@example.com', $result['email'] );
	}

	public function test_enrich_does_not_overwrite_existing_email(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'date_i18n' )->justReturn( 'January 1, 2026' );

		$data = array( 'email' => 'original@example.com' );
		$submission = array(
			'id' => '42',
			'email' => 'other@example.com',
			'submission_date' => '2026-01-01 10:00:00',
			'magic_token' => '',
		);

		$result = $this->invoke( 'enrich_submission_data', array( $data, $submission ) );

		$this->assertSame( 'original@example.com', $result['email'] );
	}

	public function test_enrich_adds_fill_date(): void {
		Functions\when( 'get_option' )->justReturn( array( 'date_format' => 'd/m/Y' ) );
		Functions\when( 'wp_date' )->justReturn( '01/01/2026' );

		$data = array();
		$submission = array(
			'id' => '1',
			'email' => '',
			'submission_date' => '2026-01-01 10:00:00',
			'magic_token' => '',
		);

		$result = $this->invoke( 'enrich_submission_data', array( $data, $submission ) );

		$this->assertSame( '01/01/2026', $result['fill_date'] );
		$this->assertSame( '01/01/2026', $result['date'] ); // alias
	}

	public function test_enrich_custom_date_format(): void {
		Functions\when( 'get_option' )->justReturn( array(
			'date_format' => 'custom',
			'date_format_custom' => 'Y-m-d',
		) );
		Functions\when( 'wp_date' )->justReturn( '2026-01-01' );

		$data = array();
		$submission = array(
			'id' => '1',
			'email' => '',
			'submission_date' => '2026-01-01 10:00:00',
			'magic_token' => '',
		);

		$result = $this->invoke( 'enrich_submission_data', array( $data, $submission ) );

		$this->assertSame( '2026-01-01', $result['fill_date'] );
	}

	public function test_enrich_does_not_overwrite_fill_date(): void {
		$data = array( 'fill_date' => 'Custom Date' );
		$submission = array(
			'id' => '1',
			'email' => '',
			'submission_date' => '2026-01-01 10:00:00',
			'magic_token' => '',
		);

		$result = $this->invoke( 'enrich_submission_data', array( $data, $submission ) );

		$this->assertSame( 'Custom Date', $result['fill_date'] );
	}

	public function test_enrich_converts_id_to_int(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'date_i18n' )->justReturn( 'date' );

		$data = array();
		$submission = array(
			'id' => '123',  // String from wpdb
			'email' => '',
			'submission_date' => '2026-01-01',
			'magic_token' => '',
		);

		$result = $this->invoke( 'enrich_submission_data', array( $data, $submission ) );

		$this->assertSame( 123, $result['submission_id'] );
	}

	public function test_enrich_adds_magic_token(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'date_i18n' )->justReturn( 'date' );

		$data = array();
		$submission = array(
			'id' => '1',
			'email' => '',
			'submission_date' => '2026-01-01',
			'magic_token' => 'abc123xyz',
		);

		$result = $this->invoke( 'enrich_submission_data', array( $data, $submission ) );

		$this->assertSame( 'abc123xyz', $result['magic_token'] );
	}

	public function test_enrich_does_not_add_empty_magic_token(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'date_i18n' )->justReturn( 'date' );

		$data = array();
		$submission = array(
			'id' => '1',
			'email' => '',
			'submission_date' => '2026-01-01',
			'magic_token' => '',
		);

		$result = $this->invoke( 'enrich_submission_data', array( $data, $submission ) );

		$this->assertArrayNotHasKey( 'magic_token', $result );
	}

	// ==================================================================
	// resolve_effective_schedule() — #366 Sprint 7
	// ==================================================================

	/**
	 * Drive `resolve_effective_schedule()` with a stubbed geofence
	 * config + submission row; return its `[start, end]` tuple.
	 *
	 * @param array<string, mixed> $geofence  `_ffc_geofence_config` to return.
	 * @param array<string, mixed> $sub_array Submission row fragments.
	 * @return array{0: string, 1: string}
	 */
	private function resolve_with( array $geofence, array $sub_array ): array {
		Functions\when( 'get_post_meta' )->alias( static function ( $id, $key ) use ( $geofence ) {
			if ( '_ffc_geofence_config' === $key ) {
				return $geofence;
			}
			return '';
		} );

		return $this->invoke( 'resolve_effective_schedule', array( 42, $sub_array ) );
	}

	public function test_resolve_uses_override_when_present(): void {
		// Override beats both class_time and geofence.
		list( $s, $e ) = $this->resolve_with(
			array(
				'class_time_start' => '08:30',
				'class_time_end'   => '17:30',
				'time_start'       => '08:00',
				'time_end'         => '18:00',
			),
			array(
				'schedule_start_override' => '09:00',
				'schedule_end_override'   => '17:00',
			)
		);

		$this->assertSame( '09:00', $s );
		$this->assertSame( '17:00', $e );
	}

	public function test_resolve_falls_back_to_class_time_when_no_override(): void {
		list( $s, $e ) = $this->resolve_with(
			array(
				'class_time_start' => '08:30',
				'class_time_end'   => '17:30',
				'time_start'       => '08:00',
				'time_end'         => '18:00',
			),
			array()
		);

		$this->assertSame( '08:30', $s );
		$this->assertSame( '17:30', $e );
	}

	public function test_resolve_falls_back_to_geofence_when_no_class_time(): void {
		list( $s, $e ) = $this->resolve_with(
			array(
				'time_start' => '08:00',
				'time_end'   => '18:00',
			),
			array()
		);

		$this->assertSame( '08:00', $s );
		$this->assertSame( '18:00', $e );
	}

	public function test_resolve_returns_empty_when_nothing_configured(): void {
		list( $s, $e ) = $this->resolve_with( array(), array() );

		$this->assertSame( '', $s );
		$this->assertSame( '', $e );
	}

	public function test_resolve_picks_each_side_independently(): void {
		// Half the override, half the class_time — common when
		// operator only fixed the end via the "Now" mode.
		list( $s, $e ) = $this->resolve_with(
			array(
				'class_time_start' => '08:30',
				'class_time_end'   => '17:30',
				'time_start'       => '08:00',
				'time_end'         => '18:00',
			),
			array(
				'schedule_start_override' => null,
				'schedule_end_override'   => '17:00',
			)
		);

		$this->assertSame( '08:30', $s, 'start falls through to class_time when override is null' );
		$this->assertSame( '17:00', $e, 'end takes the override' );
	}

	// ==================================================================
	// generate_html()
	// ==================================================================

	/** Stub the WP funcs that generate_html() / its placeholder helpers need. */
	private function stub_html_funcs(): void {
		Functions\when( 'wp_kses' )->alias( fn ( $v ) => (string) $v );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Site' );
		Functions\when( 'get_home_url' )->justReturn( 'https://example.com' );
		Functions\when( 'untrailingslashit' )->alias( fn ( $u ) => rtrim( (string) $u, '/' ) );
		Functions\when( 'site_url' )->alias( fn ( $p = '' ) => 'https://example.com/' . ltrim( (string) $p, '/' ) );
		Functions\when( 'apply_filters' )->alias( fn ( $tag, $value = '' ) => $value );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_normalize_path' )->alias( fn ( $p ) => str_replace( '\\', '/', (string) $p ) );
		Functions\when( 'get_template_directory' )->justReturn( '/tmp/theme' );
		Functions\when( 'get_stylesheet_directory' )->justReturn( '/tmp/theme' );
		// Generators-namespaced fallbacks (the PdfGenerator class calls these unqualified).
		Functions\when( 'wp_normalize_path' )->alias( fn ( $p ) => str_replace( '\\', '/', (string) $p ) );
		Functions\when( 'get_template_directory' )->justReturn( '/tmp/theme' );
		Functions\when( 'get_stylesheet_directory' )->justReturn( '/tmp/theme' );
		Functions\when( 'apply_filters' )->alias( fn ( $tag, $value = '' ) => $value );
		Functions\when( 'site_url' )->alias( fn ( $p = '' ) => 'https://example.com/' . ltrim( (string) $p, '/' ) );
		Functions\when( 'untrailingslashit' )->alias( fn ( $u ) => rtrim( (string) $u, '/' ) );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Site' );
		Functions\when( 'get_home_url' )->justReturn( 'https://example.com' );
		Functions\when( 'wp_kses' )->alias( fn ( $v ) => (string) $v );
		Functions\when( 'esc_url' )->returnArg();
		// build_pdf_filename() (Utils, Core namespace) uses _x().
		Functions\when( '_x' )->returnArg();
	}

	public function test_generate_html_falls_back_to_default_when_no_layout(): void {
		$this->stub_html_funcs();
		$html = $this->invoke( 'generate_html', array( array( 'name' => 'Alice' ), 'My Event', array() ) );
		$this->assertStringContainsString( 'My Event', $html );
		$this->assertStringContainsString( 'Alice', $html );
	}

	public function test_generate_html_replaces_field_placeholders(): void {
		$this->stub_html_funcs();
		$config = array( 'pdf_layout' => '<p>Hello {{name}} - {{form_title}}</p>' );
		$html   = $this->invoke( 'generate_html', array( array( 'name' => 'Bob' ), 'Cert', $config ) );
		$this->assertStringContainsString( 'Bob', $html );
		$this->assertStringContainsString( 'Cert', $html );
		$this->assertStringNotContainsString( '{{name}}', $html );
	}

	public function test_generate_html_renders_a_submitted_value_as_text(): void {
		$this->stub_html_funcs();
		Functions\when( 'esc_html' )->alias( fn ( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES ) );
		$config = array( 'pdf_layout' => '<p>{{name}}</p>' );
		$data   = array( 'name' => "<img src=https://evil.example/x.png><b>Ana</b>\nSilva" );
		$html   = $this->invoke( 'generate_html', array( $data, 'T', $config ) );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringContainsString( '&lt;b&gt;Ana&lt;/b&gt;<br>' . "\nSilva", $html );
	}

	public function test_generate_html_maps_email_and_quiz_aliases(): void {
		$this->stub_html_funcs();
		$config = array( 'pdf_layout' => '<p>{{email}} {{score}} {{score_percent}}</p>' );
		$data   = array(
			'user_email'    => 'x@y.com',
			'_quiz_score'   => 8,
			'_quiz_percent' => 80,
		);
		$html = $this->invoke( 'generate_html', array( $data, 'T', $config ) );
		$this->assertStringContainsString( 'x@y.com', $html );
		$this->assertStringContainsString( '8', $html );
		$this->assertStringContainsString( '80', $html );
	}

	public function test_generate_html_processes_validation_url_placeholder(): void {
		$this->stub_html_funcs();
		Functions\when( 'esc_url' )->returnArg();
		$config = array( 'pdf_layout' => '<p>{{validation_url link:v>v}}</p>' );
		$html   = $this->invoke( 'generate_html', array( array(), 'T', $config ) );
		$this->assertStringContainsString( '<a href=', $html );
		$this->assertStringContainsString( 'ffc-validation-link', $html );
	}

	// process_validation_url_placeholders() integration is covered above via
	// generate_html(); the unit-level DSL tests live in
	// ValidationUrlPlaceholdersTest (#649).

	// ==================================================================
	// get_qr_code_target_url()
	// ==================================================================

	public function test_qr_target_url_falls_back_to_valid_without_token(): void {
		$this->stub_html_funcs();
		$url = $this->invoke( 'get_qr_code_target_url', array( array() ) );
		$this->assertSame( 'https://example.com/valid', $url );
	}

	// ==================================================================
	// generate_appointment_pdf_data()
	// ==================================================================

	public function test_generate_appointment_pdf_data_assembles_array(): void {
		$this->stub_html_funcs();
		Functions\when( 'esc_url' )->returnArg();

		$appointment = array(
			'name'             => 'Carlos',
			'appointment_date' => '2030-05-20',
			'start_time'       => '09:00:00',
			'end_time'         => '10:00:00',
			'created_at'       => '2030-05-01 12:00:00',
			'status'           => 'confirmed',
			'validation_code'  => 'ABC123',
			'id'               => 5,
		);
		$calendar = array( 'id' => 7, 'title' => 'Consulta' );

		$result = $this->invoke( 'generate_appointment_pdf_data', array( $appointment, $calendar ) );

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'html', $result );
		$this->assertArrayHasKey( 'filename', $result );
		$this->assertSame( 'appointment_receipt', $result['type'] );
		$this->assertSame( 'Consulta', $result['form_title'] );
		$this->assertNotEmpty( $result['html'] );
	}

	public function test_the_receipt_background_from_the_filter_is_cleaned(): void {
		$this->stub_html_funcs();
		Functions\when( 'esc_url' )->returnArg();
		// Any value a filter returns is cleaned before it reaches the page (#2344).
		\Brain\Monkey\Filters\expectApplied( 'ffc_appointment_receipt_bg_image' )->andReturn( 'https://x.test/a.png" onerror="y' );

		$result = $this->invoke( 'generate_appointment_pdf_data', array( array(), array() ) );

		$this->assertSame( '', $result['bg_image'] );
	}

	public function test_generate_appointment_pdf_data_handles_missing_optional_fields(): void {
		$this->stub_html_funcs();
		Functions\when( 'esc_url' )->returnArg();

		// No date/time/status/code → falls back to N/A labels, empty codes.
		$result = $this->invoke( 'generate_appointment_pdf_data', array( array(), array() ) );

		$this->assertIsArray( $result );
		$this->assertSame( 'appointment_receipt', $result['type'] );
		$this->assertArrayHasKey( 'html', $result );
	}

	/**
	 * Appointment with a confirmation_token → the magic_token branch (line
	 * 392-393) is exercised, so the QR/validation URL uses the token.
	 */
	public function test_generate_appointment_pdf_data_includes_confirmation_token(): void {
		$this->stub_html_funcs();
		Functions\when( 'esc_url' )->returnArg();

		$appointment = array(
			'name'               => 'Ana',
			'appointment_date'   => '2030-05-20',
			'status'             => 'pending',
			'validation_code'    => 'V-9',
			'confirmation_token' => 'tok-xyz-123',
			'id'                 => 3,
		);
		$calendar = array( 'id' => 4, 'title' => 'Cal' );

		$result = $this->invoke( 'generate_appointment_pdf_data', array( $appointment, $calendar ) );

		$this->assertIsArray( $result );
		// The magic_token flows into the HTML through the QR/validation helpers.
		$this->assertNotEmpty( $result['html'] );
		$this->assertSame( 'appointment_receipt', $result['type'] );
	}

	// ==================================================================
	// generate_pdf_data() — full submission → PDF data assembly
	// ==================================================================

	/**
	 * Build a fake submission handler whose get_submission() returns $row
	 * (or false when $row is null).
	 *
	 * @param object|false $row Submission row object (or false).
	 */
	private function make_submission_handler( $row ): object {
		return new class( $row ) {
			/** @var object|false */
			private $row;
			/** @param object|false $row */
			public function __construct( $row ) {
				$this->row = $row;
			}
			/** @return object|false */
			public function get_submission( int $id ) {
				return $this->row;
			}
		};
	}

	/** Stub the WP funcs generate_pdf_data() itself calls beyond stub_html_funcs(). */
	private function stub_generate_pdf_data_funcs(): void {
		$this->stub_html_funcs();
		Functions\when( 'wp_unslash' )->alias(
			static function ( $v ) {
				return is_string( $v ) ? stripslashes( $v ) : $v;
			}
		);
		Functions\when( '_n' )->alias(
			static function ( $single, $plural, $number ) {
				return 1 === (int) $number ? $single : $plural;
			}
		);
		Functions\when( 'number_format_i18n' )->alias(
			static function ( $n ) {
				return (string) $n;
			}
		);
		Functions\when( 'get_the_title' )->justReturn( 'My Certificate Form' );
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) {
				if ( '_ffc_form_config' === $key ) {
					return array( 'pdf_layout' => '<p>{{name}} {{email}} {{schedule}}</p>' );
				}
				if ( '_ffc_form_bg' === $key ) {
					return 'https://example.com/bg.png';
				}
				if ( '_ffc_geofence_config' === $key ) {
					return array( 'class_time_start' => '08:00', 'class_time_end' => '12:00' );
				}
				return '';
			}
		);
	}

	public function test_generate_pdf_data_returns_wp_error_when_submission_missing(): void {
		$handler = $this->make_submission_handler( false );

		$result = $this->generator->generate_pdf_data( 99, $handler );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'submission_not_found', $result->get_error_code() );
	}

	public function test_generate_pdf_data_assembles_full_pdf_array(): void {
		$this->stub_generate_pdf_data_funcs();

		$row = (object) array(
			'id'                    => '55',
			'email'                 => 'user@example.com',
			'auth_code'             => 'AUTH-77',
			'cpf_rf'                => '51817842080',
			'data'                  => json_encode( array( 'name' => 'Marina', 'extra' => 'v1' ) ),
			'form_id'               => '10',
			'submission_date'       => (string) 1_700_000_000,
			'magic_token'           => 'mtok',
			'schedule_start_override' => '',
			'schedule_end_override'   => '',
		);
		$handler = $this->make_submission_handler( $row );

		$hooked = null;
		Actions\expectDone( 'ffc_after_pdf_generation' )->once()->whenHappen(
			static function ( $pdf_data ) use ( &$hooked ) {
				$hooked = $pdf_data;
			}
		);

		$result = $this->generator->generate_pdf_data( 55, $handler );

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'html', $result );
		$this->assertSame( 'My Certificate Form', $result['form_title'] );
		$this->assertSame( 'AUTH-77', $result['auth_code'] );
		$this->assertSame( 55, $result['submission_id'] );
		$this->assertSame( 'https://example.com/bg.png', $result['bg_image'] );
		// JSON `name` merged into template data and rendered.
		$this->assertStringContainsString( 'Marina', $result['html'] );
		$this->assertStringContainsString( 'user@example.com', $result['html'] );
		// The payload reaches the browser, so it carries no raw answers (#2241);
		// listeners of the hook still receive them.
		$this->assertArrayNotHasKey( 'submission', $result );
		// enrich adds the schedule placeholders resolved from the geofence.
		$this->assertArrayHasKey( 'schedule', $hooked['submission'] );
		$this->assertSame( 'user@example.com', $hooked['submission']['email'] );
	}

	public function test_the_signers_printed_are_the_ones_the_signer_filter_returns(): void {
		$this->stub_generate_pdf_data_funcs();
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) {
				if ( '_ffc_form_config' === $key ) {
					return array( 'pdf_layout' => '<p>[{{signer:name}}][{{signer2:name}}]</p>' );
				}
				return '_ffc_signer_id' === $key ? '4' : '';
			}
		);
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'ffc_certificate_signers' === $key
				? array(
					array( 'id' => 4, 'kept_name' => 'Form Signer', 'active' => true ),
					array( 'id' => 5, 'kept_name' => 'Event Signer', 'active' => true ),
				)
				: $default
		);
		$given = null;
		Functions\when( 'apply_filters' )->alias(
			static function ( $tag, $value = null, ...$args ) use ( &$given ) {
				if ( 'ffc_certificate_signer_ids' !== $tag ) {
					return $value;
				}
				$given = array( $value, $args[0] );
				return array(
					2 => '5',
					3 => 'x',
				);
			}
		);

		$row    = (object) array(
			'id'        => '55',
			'email'     => 'user@example.com',
			'auth_code'               => 'AUTH-77',
			'submission_date'         => (string) 1_700_000_000,
			'magic_token'             => '',
			'schedule_start_override' => '',
			'schedule_end_override'   => '',
			'data'      => json_encode( array( 'name' => 'Marina' ) ),
			'form_id'   => '10',
		);
		$result = $this->generator->generate_pdf_data( 55, $this->make_submission_handler( $row ) );

		$this->assertIsArray( $result );
		$this->assertSame( array( array( 1 => 4, 2 => 0, 3 => 0 ), 10 ), $given, 'the filter receives the form\'s signer ids and the form' );
		$this->assertStringContainsString( '[][Event Signer]', $result['html'], 'the filter replaces the form\'s signers, position by position (#3357)' );
	}

	public function test_the_layout_printed_is_the_template_the_template_filter_returns(): void {
		$this->stub_generate_pdf_data_funcs();
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) {
				if ( '_ffc_form_config' === $key ) {
					return array( 'pdf_layout' => '<p>[own copy]</p>' );
				}
				if ( 60 === (int) $id && '_ffc_template_html' === $key ) {
					return '<p>[event template]</p>';
				}
				return '';
			}
		);
		Functions\when( 'get_post' )->alias(
			static function ( $id ) {
				if ( 60 !== (int) $id ) {
					return null;
				}
				$post              = new \WP_Post( (object) array( 'ID' => 60 ) );
				$post->post_type   = 'ffc_cert_template';
				$post->post_status = 'publish';
				return $post;
			}
		);
		$given = null;
		Functions\when( 'apply_filters' )->alias(
			static function ( $tag, $value = null, ...$args ) use ( &$given ) {
				if ( 'ffc_certificate_template_id' !== $tag ) {
					return $value;
				}
				$given = array( $value, $args[0], $args[1]['form_id'] ?? null );
				return '60';
			}
		);

		$row    = (object) array(
			'id'                      => '55',
			'email'                   => 'user@example.com',
			'auth_code'               => 'AUTH-77',
			'submission_date'         => (string) 1_700_000_000,
			'magic_token'             => '',
			'schedule_start_override' => '',
			'schedule_end_override'   => '',
			'data'                    => json_encode( array( 'name' => 'Marina' ) ),
			'form_id'                 => '10',
		);
		$result = $this->generator->generate_pdf_data( 55, $this->make_submission_handler( $row ) );

		$this->assertIsArray( $result );
		$this->assertSame( array( 0, 10, '10' ), $given, 'the filter receives the form\'s template, the form and the submission' );
		$this->assertStringContainsString( '[event template]', $result['html'], 'a certificate prints the template the filter names (#3357)' );
		$this->assertStringNotContainsString( '[own copy]', $result['html'] );
	}

	public function test_a_field_named_like_a_signer_token_cannot_replace_the_signer(): void {
		$this->stub_generate_pdf_data_funcs();
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) {
				if ( '_ffc_form_config' === $key ) {
					return array( 'pdf_layout' => '<p>[{{signer:name}}]</p>' );
				}
				return '_ffc_signer_id' === $key ? '4' : '';
			}
		);
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'ffc_certificate_signers' === $key
				? array( array( 'id' => 4, 'kept_name' => 'Form Signer', 'active' => true ) )
				: $default
		);

		$row    = (object) array(
			'id'        => '55',
			'email'     => 'user@example.com',
			'auth_code'               => 'AUTH-77',
			'submission_date'         => (string) 1_700_000_000,
			'magic_token'             => '',
			'schedule_start_override' => '',
			'schedule_end_override'   => '',
			'data'      => json_encode( array( 'signer:name' => 'Forged' ) ),
			'form_id'   => '10',
		);
		$result = $this->generator->generate_pdf_data( 55, $this->make_submission_handler( $row ) );

		$this->assertStringContainsString( '[Form Signer]', $result['html'] );
	}

	public function test_a_field_the_submission_lacks_prints_blank_and_an_unknown_tag_stays(): void {
		$this->stub_generate_pdf_data_funcs();
		Functions\when( 'esc_html' )->alias( static fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES ) );
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) {
				if ( '_ffc_form_config' === $key ) {
					return array( 'pdf_layout' => '<p>[{{name}}][{{course}}][{{typo_tag}}]</p>' );
				}
				if ( '_ffc_form_fields' === $key ) {
					return array(
						array( 'name' => 'name', 'type' => 'text' ),
						array( 'name' => 'course', 'type' => 'text' ),
						array( 'type' => 'info', 'content' => 'No name.' ),
					);
				}
				return '';
			}
		);
		$row = (object) array(
			'id'              => '55',
			'email'           => 'user@example.com',
			'auth_code'       => 'AUTH-77',
			'data'            => json_encode( array( 'name' => 'Marina' ) ),
			'form_id'         => '10',
			'submission_date' => (string) 1_700_000_000,
			'magic_token'     => 'mtok',
		);

		$result = $this->generator->generate_pdf_data( 55, $this->make_submission_handler( $row ) );

		// A field added after this certificate was issued prints blank (#2241).
		$this->assertStringContainsString( '[Marina][]', $result['html'] );
		// A tag that is no field of the form is a typo, so it stays visible.
		$this->assertStringContainsString( '[{{typo_tag}}]', $result['html'] );
	}

	public function test_generate_pdf_data_handles_slashed_json_and_missing_optionals(): void {
		$this->stub_generate_pdf_data_funcs();

		// First json_decode fails (slashed quotes), fallback via wp_unslash.
		$slashed = '{\"name\":\"Bruno\"}';
		$row     = (object) array(
			'id'              => '1',
			'email'           => 'b@example.com',
			'data'            => $slashed,
			'form_id'         => '10',
			'submission_date' => (string) 1_700_000_000,
		);
		$handler = $this->make_submission_handler( $row );

		$result = $this->generator->generate_pdf_data( 1, $handler );

		$this->assertIsArray( $result );
		// No auth_code/cpf_rf on the row → auth_code falls back to ''.
		$this->assertSame( '', $result['auth_code'] );
		$this->assertStringContainsString( 'Bruno', $result['html'] );
	}

	// ==================================================================
	// generate_pdf_data_from_form() — frontend path
	// ==================================================================

	// ==================================================================
	// generate_magic_link_qr() — static delegator to PdfHtmlRenderer
	// ==================================================================

	public function test_generate_magic_link_qr_returns_empty_when_no_token(): void {
		// The real SubmissionRepository reads the token through $wpdb; the
		// row has none, so get_var() answers null.
		$queries = array();
		$wpdb    = \Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $sql, ...$args ) {
				return array( $sql, $args );
			}
		);
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			static function ( $prepared ) use ( &$queries ) {
				$queries[] = $prepared;
				return null;
			}
		);
		$GLOBALS['wpdb'] = $wpdb;

		$result = PdfGenerator::generate_magic_link_qr( 42 );

		$this->assertSame( '', $result );
		$this->assertSame(
			array( array( 'SELECT magic_token FROM %i WHERE id = %d', array( 'wp_ffc_submissions', 42 ) ) ),
			$queries,
			'the token was looked up for submission 42 only'
		);
	}
}
