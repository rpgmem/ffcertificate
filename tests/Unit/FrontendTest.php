<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Frontend\Frontend;

/**
 * @covers \FreeFormCertificate\Frontend\Frontend
 */
class FrontendTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * The global $wpdb as it was before the test, restored in tearDown.
	 *
	 * @var mixed
	 */
	private $wpdb_backup;

	/**
	 * Whether a global $wpdb existed before the test.
	 *
	 * @var bool
	 */
	private bool $had_wpdb = false;

	/**
	 * The global $post as it was before the test, restored in tearDown.
	 *
	 * @var mixed
	 */
	private $post_backup;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		\FreeFormCertificate\Tests\Support\CaptchaScheme::secure();
		\FreeFormCertificate\Tests\Support\CaptchaScheme::widget();
		// The certificate renderers take the site's Font Library fonts (#2569):
		// a site with none, read the same way whatever ran before.
		Functions\when( 'post_type_exists' )->justReturn( false );
		\FreeFormCertificate\Core\CertificateFonts::reset();
		$this->had_wpdb    = array_key_exists( 'wpdb', $GLOBALS );
		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;
		$this->post_backup = $GLOBALS['post'] ?? null;
		// The device-signals branch reads RateLimitChecker's static settings
		// cache; a test that ran earlier may have left it with the device
		// limit on, which enqueues a bundle whose version constant only the
		// plugin's main file defines (random-order seed 13256766).
		$this->reset_rate_limit_cache();
		// Shared scripts are enqueued through AssetRegistry, which registers
		// them first; false is WordPress's answer for a handle already
		// registered, so nothing is localized twice (#1931).
		Functions\when( 'wp_register_script' )->justReturn( false );

		Functions\when( '__' )->returnArg();
		Functions\when( '_x' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'add_shortcode' )->justReturn( true );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		// A form with no restriction gets the pre-flight's minimal config
		// (#2030), which asks whether an administrator is under bypass.
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_enqueue_style' )->justReturn( true );
		Functions\when( 'wp_enqueue_script' )->justReturn( true );
		Functions\when( 'wp_localize_script' )->justReturn( true );
		Functions\when( 'wp_create_nonce' )->justReturn( 'test_nonce' );
		Functions\when( 'admin_url' )->justReturn( 'https://example.com/wp-admin/admin-ajax.php' );
		Functions\when( 'wp_parse_args' )->alias( function ( $args, $defaults = array() ) {
			if ( is_array( $args ) ) {
				return array_merge( $defaults, $args );
			}
			return $defaults;
		} );
		// Stubs for the WP shortcode helpers used by
		// localize_geofence_config() since the 6.6.8 fix. Default
		// regex pattern matches `[ffc_form ...]` and captures the
		// attribute string in group 3 (WP's actual layout).
		Functions\when( 'get_shortcode_regex' )->justReturn(
			'\[(\[?)(ffc_form)(?![\w-])([^\]\/]*(?:\/(?!\])[^\]\/]*)*?)(?:(\/)\]|\](?:([^\[]*+(?:\[(?!\/\2\])[^\[]*+)*+)\[\/\2\])?)(\]?)'
		);
		Functions\when( 'shortcode_parse_atts' )->alias( function ( $text ) {
			$atts    = array();
			$pattern = '/(\w+)\s*=\s*"([^"]*)"|(\w+)\s*=\s*\'([^\']*)\'|(\w+)\s*=\s*([^\s\]]+)/';
			if ( preg_match_all( $pattern, (string) $text, $m, PREG_SET_ORDER ) ) {
				foreach ( $m as $row ) {
					$key            = $row[1] !== '' ? $row[1] : ( $row[3] !== '' ? $row[3] : $row[5] );
					$val            = $row[1] !== '' ? $row[2] : ( $row[3] !== '' ? $row[4] : $row[6] );
					$atts[ $key ] = $val;
				}
			}
			return $atts;
		} );

		// PublicCsvDownload::register_hooks() instantiates PublicCsvExporter,
		// whose SubmissionRepository constructor reads $wpdb->prefix. No test
		// here queries the database, so the double answers no method and any
		// query fails the test.
		$wpdb            = Mockery::mock( 'wpdb' );
		$wpdb->prefix    = 'wp_';
		$GLOBALS['wpdb'] = $wpdb;
	}

	protected function tearDown(): void {
		if ( $this->had_wpdb ) {
			$GLOBALS['wpdb'] = $this->wpdb_backup;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		$GLOBALS['post'] = $this->post_backup;
		$this->reset_rate_limit_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Empty RateLimitChecker's private static settings cache, so the next
	 * read goes through this test's get_option stub.
	 */
	private function reset_rate_limit_cache(): void {
		$ref = new \ReflectionProperty( \FreeFormCertificate\Security\RateLimitChecker::class, 'settings_cache' );
		$ref->setAccessible( true );
		$ref->setValue( null, null );
	}

	private function makeSubmissionHandlerMock(): object {
		return Mockery::mock( 'FreeFormCertificate\Submissions\SubmissionHandler' );
	}

	// ==================================================================
	// Constructor
	// ==================================================================

	public function test_constructor_registers_hooks(): void {
		$handler = $this->makeSubmissionHandlerMock();
		$frontend = new Frontend( $handler );
		$this->assertInstanceOf( Frontend::class, $frontend );
	}

	// ==================================================================
	// frontend_assets() — no global $post
	// ==================================================================

	public function test_frontend_assets_returns_early_when_no_post(): void {
		global $post;
		$post = null;

		// #1030: asserted nothing, so the guard could be deleted and it would
		// still pass. Collect what gets enqueued and say nothing did.
		$enqueued = array();
		$collect  = static function ( $handle ) use ( &$enqueued ) {
			$enqueued[] = $handle;
		};
		Functions\when( 'wp_enqueue_script' )->alias( $collect );
		Functions\when( 'wp_enqueue_style' )->alias( $collect );

		$handler  = $this->makeSubmissionHandlerMock();
		$frontend = new Frontend( $handler );

		$frontend->frontend_assets();

		$this->assertSame( array(), $enqueued );
	}

	// ==================================================================
	// frontend_assets() — post is not WP_Post
	// ==================================================================

	public function test_frontend_assets_returns_early_when_post_is_not_wp_post(): void {
		global $post;
		$post = 'not_a_post';

		// #1030: asserted nothing, so the guard could be deleted and it would
		// still pass. Collect what gets enqueued and say nothing did.
		$enqueued = array();
		$collect  = static function ( $handle ) use ( &$enqueued ) {
			$enqueued[] = $handle;
		};
		Functions\when( 'wp_enqueue_script' )->alias( $collect );
		Functions\when( 'wp_enqueue_style' )->alias( $collect );

		$handler  = $this->makeSubmissionHandlerMock();
		$frontend = new Frontend( $handler );

		$frontend->frontend_assets();

		$this->assertSame( array(), $enqueued );
	}

	// ==================================================================
	// frontend_assets() — post without shortcodes
	// ==================================================================

	public function test_frontend_assets_returns_early_when_no_shortcodes(): void {
		global $post;
		$post = Mockery::mock( 'WP_Post' );
		$post->post_content = 'Just a regular post.';

		Functions\when( 'has_shortcode' )->justReturn( false );

		// #1030: asserted nothing, so the guard could be deleted and it would
		// still pass. Collect what gets enqueued and say nothing did.
		$enqueued = array();
		$collect  = static function ( $handle ) use ( &$enqueued ) {
			$enqueued[] = $handle;
		};
		Functions\when( 'wp_enqueue_script' )->alias( $collect );
		Functions\when( 'wp_enqueue_style' )->alias( $collect );

		$handler  = $this->makeSubmissionHandlerMock();
		$frontend = new Frontend( $handler );

		$frontend->frontend_assets();

		$this->assertSame( array(), $enqueued );
	}

	// ==================================================================
	// frontend_assets() — post with ffc_form shortcode
	// ==================================================================

	public function test_frontend_assets_enqueues_when_form_shortcode_present(): void {
		global $post;
		$post = Mockery::mock( 'WP_Post' );
		$post->post_content = '[ffc_form id="42"]';

		Functions\when( 'has_shortcode' )->alias( function ( $content, $tag ) {
			return $tag === 'ffc_form' && strpos( $content, '[ffc_form' ) !== false;
		} );

		$enqueued_styles = array();
		$enqueued_scripts = array();
		Functions\when( 'wp_enqueue_style' )->alias( function () use ( &$enqueued_styles ) {
			$enqueued_styles[] = func_get_arg( 0 );
		} );
		Functions\when( 'wp_enqueue_script' )->alias( function () use ( &$enqueued_scripts ) {
			$enqueued_scripts[] = func_get_arg( 0 );
		} );

		$handler = $this->makeSubmissionHandlerMock();
		$frontend = new Frontend( $handler );

		$frontend->frontend_assets();

		$this->assertContains( 'ffc-frontend-css', $enqueued_styles );
		$this->assertContains( 'ffc-frontend-js', $enqueued_scripts );
		// The PDF bundles are fetched when the page is about to need them,
		// not with it (#2241).
		$this->assertContains( 'ffc-pdf-generator', $enqueued_scripts );
		$this->assertNotContains( 'html2canvas', $enqueued_scripts );
		$this->assertNotContains( 'jspdf', $enqueued_scripts );
	}

	/**
	 * Render the page assets for a body and the stored meta of its forms.
	 *
	 * @param string                              $content Post body.
	 * @param array<int, array<string, mixed>>     $meta    form id => meta key => value.
	 * @return array{scripts: array<int, string>, styles: array<int, string>}
	 */
	private function assets_for( string $content, array $meta = array() ): array {
		global $post;
		$post               = Mockery::mock( 'WP_Post' );
		$post->ID           = 1;
		$post->post_content = $content;

		Functions\when( 'has_shortcode' )->alias( static fn( $c, $tag ) => false !== strpos( (string) $c, '[' . $tag ) );
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => $meta[ $id ][ $key ] ?? '' );
		$scripts = array();
		$styles  = array();
		Functions\when( 'wp_enqueue_script' )->alias(
			static function ( $handle ) use ( &$scripts ) {
				$scripts[] = $handle;
			}
		);
		Functions\when( 'wp_enqueue_style' )->alias(
			static function ( $handle ) use ( &$styles ) {
				$styles[] = $handle;
			}
		);

		( new Frontend( $this->makeSubmissionHandlerMock() ) )->frontend_assets();

		return array(
			'scripts' => $scripts,
			'styles'  => $styles,
		);
	}

	public function test_a_plain_form_loads_no_quiz_geofence_module_or_progress_overlay(): void {
		// #2341: scripts load only where their feature is on.
		$assets = $this->assets_for( '[ffc_form id="42"]' );

		$this->assertContains( 'ffc-geofence-frontend', $assets['scripts'], 'The core runs the pre-flight on every form.' );
		$this->assertNotContains( 'ffc-quiz-leave', $assets['scripts'] );
		$this->assertNotContains( 'ffc-geofence-datetime', $assets['scripts'] );
		$this->assertNotContains( 'ffc-geofence-gps', $assets['scripts'] );
		$this->assertNotContains( 'ffc-progress-overlay', $assets['styles'] );
	}

	public function test_a_form_with_its_features_on_loads_their_scripts(): void {
		$assets = $this->assets_for(
			'[ffc_form id=42]',
			array(
				42 => array(
					'_ffc_form_config'     => array(
						'quiz_enabled'     => '1',
						'quiz_reset_on_leave' => '1',
					),
					'_ffc_geofence_config' => array( 'datetime_enabled' => '1' ),
				),
			)
		);

		$this->assertContains( 'ffc-quiz-leave', $assets['scripts'] );
		$this->assertContains( 'ffc-geofence-datetime', $assets['scripts'] );
		$this->assertContains( 'ffc-geofence-gps', $assets['scripts'] );
		$this->assertContains( 'ffc-geofence-permission', $assets['scripts'] );
	}

	public function test_the_csv_screen_loads_the_progress_overlay(): void {
		$this->assertContains( 'ffc-progress-overlay', $this->assets_for( '[ffc_csv_download]' )['styles'] );
	}

	public function test_a_shortcode_inside_a_synced_pattern_is_found(): void {
		// #2341: a synced pattern is its own post, so its shortcode is not
		// in the page body.
		Functions\when( 'parse_blocks' )->alias(
			static fn( $content ) => false !== strpos( (string) $content, 'wp:block' )
				? array(
					array(
						'blockName'   => 'core/group',
						'attrs'       => array(),
						'innerBlocks' => array(
							array(
								'blockName'   => 'core/block',
								'attrs'       => array( 'ref' => 77 ),
								'innerBlocks' => array(),
							),
						),
					),
				)
				: array()
		);
		$pattern               = Mockery::mock( 'WP_Post' );
		$pattern->post_type    = 'wp_block';
		$pattern->post_status  = 'publish';
		$pattern->post_content = '[ffc_form id="42"]';
		Functions\when( 'get_post' )->alias( static fn( $id ) => 77 === (int) $id ? $pattern : null );

		$assets = $this->assets_for( '<!-- wp:group --><!-- wp:block {"ref":77} /--><!-- /wp:group -->' );

		$this->assertContains( 'ffc-frontend-js', $assets['scripts'] );
		$this->assertContains( 'ffc-frontend-css', $assets['styles'] );
	}

	// ==================================================================
	// frontend_assets() — post with ffc_verification shortcode
	// ==================================================================

	public function test_frontend_assets_enqueues_when_verification_shortcode_present(): void {
		global $post;
		$post = Mockery::mock( 'WP_Post' );
		$post->post_content = '[ffc_verification]';

		Functions\when( 'has_shortcode' )->alias( function ( $content, $tag ) {
			return $tag === 'ffc_verification' && strpos( $content, '[ffc_verification' ) !== false;
		} );

		$enqueued_scripts = array();
		Functions\when( 'wp_enqueue_script' )->alias( function () use ( &$enqueued_scripts ) {
			$enqueued_scripts[] = func_get_arg( 0 );
		} );

		$handler = $this->makeSubmissionHandlerMock();
		$frontend = new Frontend( $handler );

		$frontend->frontend_assets();

		$this->assertContains( 'ffc-frontend-js', $enqueued_scripts );
		$this->assertContains( 'ffc-geofence-frontend', $enqueued_scripts );
	}

	/**
	 * The device test's script and sheet load on the verification page only in
	 * its "Test my device" mode (#2040).
	 *
	 * @return void
	 */
	public function test_device_check_assets_load_only_in_device_check_mode(): void {
		global $post;
		$post = Mockery::mock( 'WP_Post' );
		$post->post_content = '[ffc_verification]';

		Functions\when( 'has_shortcode' )->alias( function ( $content, $tag ) {
			return $tag === 'ffc_verification' && strpos( $content, '[ffc_verification' ) !== false;
		} );

		$run = function () {
			$enqueued = array();
			Functions\when( 'wp_enqueue_script' )->alias( function () use ( &$enqueued ) {
				$enqueued[] = func_get_arg( 0 );
			} );
			Functions\when( 'wp_enqueue_style' )->alias( function () use ( &$enqueued ) {
				$enqueued[] = func_get_arg( 0 );
			} );
			( new Frontend( $this->makeSubmissionHandlerMock() ) )->frontend_assets();
			return $enqueued;
		};

		unset( $_GET['ffc_device_check'] );
		$this->assertNotContains( 'ffc-device-check', $run() );

		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_localize_script' )->justReturn( true );
		Functions\when( 'wp_script_is' )->justReturn( false );
		$_GET['ffc_device_check'] = '1';
		try {
			$this->assertContains( 'ffc-device-check', $run() );
		} finally {
			unset( $_GET['ffc_device_check'] );
		}
	}

	// ==================================================================
	// enqueue_on_render() — a shortcode outside the post body (#2344)
	// ==================================================================

	public function test_a_form_rendered_outside_the_post_body_enqueues_its_assets(): void {
		global $post;
		$post = null; // An archive, a widget area, a block template part.

		$enqueued = array();
		Functions\when( 'wp_enqueue_script' )->alias( function () use ( &$enqueued ) {
			$enqueued[] = func_get_arg( 0 );
		} );
		$localized = array();
		Functions\when( 'wp_localize_script' )->alias( function ( $handle, $name, $data ) use ( &$localized ) {
			$localized[ $name ] = $data;
		} );

		$frontend = new Frontend( $this->makeSubmissionHandlerMock() );

		$this->assertFalse( $frontend->enqueue_on_render( false, 'ffc_form', array( 'id' => '7' ) ), 'The short-circuit value passes through.' );
		$this->assertContains( 'ffc-frontend-js', $enqueued );
		$this->assertArrayHasKey( 7, $localized['ffcGeofenceConfig'], 'The form the shortcode names gets its config.' );

		// A second form on the same page does not enqueue again.
		$enqueued = array();
		$frontend->enqueue_on_render( false, 'ffc_form', array( 'id' => '8' ) );
		$this->assertSame( array(), $enqueued );
	}

	public function test_render_time_fallback_skips_what_the_post_body_already_enqueued_and_other_tags(): void {
		global $post;
		$post = Mockery::mock( 'WP_Post' );
		$post->post_content = '[ffc_form id="42"]';
		Functions\when( 'has_shortcode' )->alias( static fn ( $content, $tag ) => 'ffc_form' === $tag && false !== strpos( (string) $content, '[ffc_form' ) );

		$frontend = new Frontend( $this->makeSubmissionHandlerMock() );
		$frontend->frontend_assets();

		$enqueued = array();
		Functions\when( 'wp_enqueue_script' )->alias( function () use ( &$enqueued ) {
			$enqueued[] = func_get_arg( 0 );
		} );
		$frontend->enqueue_on_render( false, 'ffc_form', array( 'id' => '42' ) );
		$frontend->enqueue_on_render( false, 'gallery', array() );
		// Another filter already replaced the output: nothing renders, nothing loads.
		$this->assertSame( 'x', $frontend->enqueue_on_render( 'x', 'ffc_verification', array() ) );
		$this->assertSame( array(), $enqueued );
	}

	// ==================================================================
	// frontend_assets() — geofence config localized
	// ==================================================================

	public function test_frontend_assets_localizes_geofence_config(): void {
		global $post;
		$post = Mockery::mock( 'WP_Post' );
		$post->post_content = '[ffc_form id="99"]';

		Functions\when( 'has_shortcode' )->justReturn( true );

		$localized = array();
		Functions\when( 'wp_localize_script' )->alias( function ( $handle, $name, $data ) use ( &$localized ) {
			$localized[ $name ] = $data;
		} );

		$handler = $this->makeSubmissionHandlerMock();
		$frontend = new Frontend( $handler );

		$frontend->frontend_assets();

		// ffcAjax localization should contain ajax_url and nonce
		$this->assertArrayHasKey( 'ffcAjax', $localized );
		$this->assertArrayHasKey( 'ajax_url', $localized['ffcAjax'] );
		$this->assertArrayHasKey( 'nonce', $localized['ffcAjax'] );
		$this->assertArrayHasKey( 'strings', $localized['ffcAjax'] );
		foreach ( array( 'cpfInvalid', 'enterValidCpfRf', 'idMustHaveDigits' ) as $key ) {
			$this->assertArrayHasKey( $key, $localized['ffcAjax']['strings'], "The form carries the shared CPF/RF message {$key}." );
		}

		// Geofence config should be localized
		$this->assertArrayHasKey( 'ffcGeofenceConfig', $localized );
		$this->assertArrayHasKey( '_global', $localized['ffcGeofenceConfig'] );

		// A form with no restriction still gets a config, so the visitor
		// pre-flight runs on it (#2030), with both checks off.
		$this->assertSame(
			array(
				'formId'      => 99,
				'adminBypass' => false,
				'bypassInfo'  => null,
				'datetime'    => array( 'enabled' => false ),
				'geo'         => array( 'enabled' => false ),
			),
			$localized['ffcGeofenceConfig'][99]
		);
		$global = $localized['ffcGeofenceConfig']['_global'];
		$this->assertTrue( $global['browserCheck'] );
		$this->assertArrayNotHasKey( 'altchaOnly', $global, 'ALTCHA is the only captcha since #3304: the switch is gone.' );
		$this->assertArrayHasKey( 'inAppTitle', $global['strings'] );
		$this->assertArrayHasKey( 'cookieBlockedTitle', $global['strings'] );
		// The in-app banner is gone: its script is never enqueued.
		$this->assertArrayNotHasKey( 'ffc_webview_warning', $localized );
	}

	/**
	 * Stub `get_shortcode_regex` + `shortcode_parse_atts` with simplified
	 * WP-shape implementations so the production regex switch (#XXX 6.6.8)
	 * can be driven through both quoted and unquoted attribute formats.
	 * Returns the captured `wp_localize_script` payload bag.
	 *
	 * @param string $post_content Raw `$post->post_content` to drive.
	 * @return array<string, mixed>
	 */
	private function capture_geofence_for_content( string $post_content ): array {
		global $post;
		$post = Mockery::mock( 'WP_Post' );
		$post->post_content = $post_content;

		Functions\when( 'has_shortcode' )->justReturn( true );

		// Form 42 carries a stored date/time restriction, so the real
		// Geofence builds its config only when the regex+atts path found the
		// id; a missed id would leave no entry, and the minimal pre-flight
		// config a form without a restriction gets has datetime disabled.
		Functions\when( 'get_post_meta' )->alias(
			static function ( $post_id, $key = '', $single = false ) {
				if ( 42 === (int) $post_id && '_ffc_geofence_config' === $key ) {
					return array(
						'datetime_enabled' => '1',
						'date_start'       => '2026-01-01',
						'date_end'         => '2026-12-31',
					);
				}
				return '';
			}
		);

		$localized = array();
		Functions\when( 'wp_localize_script' )->alias( function ( $handle, $name, $data ) use ( &$localized ) {
			$localized[ $name ] = $data;
		} );

		$handler  = $this->makeSubmissionHandlerMock();
		$frontend = new Frontend( $handler );
		$frontend->frontend_assets();

		return $localized;
	}

	public function test_localize_geofence_accepts_quoted_id(): void {
		$localized = $this->capture_geofence_for_content( '[ffc_form id="42"]' );

		$this->assertArrayHasKey( 'ffcGeofenceConfig', $localized );
		// Form id was extracted — `_global` PLUS the per-form key share the array.
		$form_keys = array_filter(
			array_keys( $localized['ffcGeofenceConfig'] ),
			static fn( $k ) => is_int( $k ) || ( is_string( $k ) && ctype_digit( $k ) )
		);
		$this->assertContains( 42, array_map( 'intval', $form_keys ) );
		$this->assertTrue( $localized['ffcGeofenceConfig'][42]['datetime']['enabled'], 'the stored restriction reached the config' );
	}

	public function test_localize_geofence_accepts_unquoted_id(): void {
		// The bug fixed in 6.6.8: pre-fix regex required quotes around
		// the id attribute, so `[ffc_form id=42]` (WP-valid unquoted
		// shorthand) silently failed to localize and the JS geofence
		// never received its config. The form rendered as if no
		// datetime restriction existed.
		$localized = $this->capture_geofence_for_content( '[ffc_form id=42]' );

		$this->assertArrayHasKey( 'ffcGeofenceConfig', $localized );
		$form_keys = array_filter(
			array_keys( $localized['ffcGeofenceConfig'] ),
			static fn( $k ) => is_int( $k ) || ( is_string( $k ) && ctype_digit( $k ) )
		);
		$this->assertContains( 42, array_map( 'intval', $form_keys ), 'unquoted id MUST localize too' );
		$this->assertTrue( $localized['ffcGeofenceConfig'][42]['datetime']['enabled'], 'the stored restriction reached the config' );
	}

	public function test_localize_geofence_accepts_extra_attributes(): void {
		// Same root cause, second failing shape: pre-fix regex required
		// `id=...` to be the LAST attribute before the closing bracket.
		$localized = $this->capture_geofence_for_content( '[ffc_form id="42" class="ffc-custom"]' );

		$this->assertArrayHasKey( 'ffcGeofenceConfig', $localized );
		$form_keys = array_filter(
			array_keys( $localized['ffcGeofenceConfig'] ),
			static fn( $k ) => is_int( $k ) || ( is_string( $k ) && ctype_digit( $k ) )
		);
		$this->assertContains( 42, array_map( 'intval', $form_keys ), 'extra attributes MUST NOT block localize' );
		$this->assertTrue( $localized['ffcGeofenceConfig'][42]['datetime']['enabled'], 'the stored restriction reached the config' );
	}

	// ==================================================================
	// verification_page_robots() — #836 (P2)
	// ==================================================================

	public function test_verification_robots_unchanged_when_no_post(): void {
		global $post;
		$post = null;

		$frontend = new Frontend( $this->makeSubmissionHandlerMock() );
		$result   = $frontend->verification_page_robots( array( 'follow' => true ) );

		$this->assertSame( array( 'follow' => true ), $result );
		$this->assertArrayNotHasKey( 'noindex', $result );
	}

	public function test_verification_robots_noindex_when_shortcode_present(): void {
		global $post;
		$post               = Mockery::mock( 'WP_Post' );
		$post->ID           = 7;
		$post->post_content = '[ffc_verification]';

		Functions\when( 'get_option' )->justReturn( 0 );
		Functions\when( 'has_shortcode' )->alias(
			static fn( $content, $tag ) => 'ffc_verification' === $tag && false !== strpos( $content, '[ffc_verification' )
		);

		$frontend = new Frontend( $this->makeSubmissionHandlerMock() );
		$result   = $frontend->verification_page_robots( array() );

		$this->assertTrue( $result['noindex'] );
	}

	public function test_verification_robots_noindex_when_configured_page_id_matches(): void {
		global $post;
		$post               = Mockery::mock( 'WP_Post' );
		$post->ID           = 55;
		$post->post_content = 'No shortcode here.';

		Functions\when( 'get_option' )->justReturn( 55 );
		Functions\when( 'has_shortcode' )->justReturn( false );

		$frontend = new Frontend( $this->makeSubmissionHandlerMock() );
		$result   = $frontend->verification_page_robots( array() );

		$this->assertTrue( $result['noindex'] );
	}

	public function test_verification_robots_unchanged_on_unrelated_page(): void {
		global $post;
		$post               = Mockery::mock( 'WP_Post' );
		$post->ID           = 10;
		$post->post_content = 'Just a regular page.';

		Functions\when( 'get_option' )->justReturn( 0 );
		Functions\when( 'has_shortcode' )->justReturn( false );

		$frontend = new Frontend( $this->makeSubmissionHandlerMock() );
		$result   = $frontend->verification_page_robots( array( 'follow' => true ) );

		$this->assertSame( array( 'follow' => true ), $result );
		$this->assertArrayNotHasKey( 'noindex', $result );
	}

	public function test_the_app_draws_no_share_actions_under_the_verification_page(): void {
		$page               = Mockery::mock( 'WP_Post' );
		$page->ID           = 55;
		$page->post_content = 'No shortcode here.';
		$other               = Mockery::mock( 'WP_Post' );
		$other->ID           = 10;
		$other->post_content = 'Just a regular page.';

		Functions\when( 'get_option' )->justReturn( 55 );
		Functions\when( 'has_shortcode' )->justReturn( false );

		$frontend = new Frontend( $this->makeSubmissionHandlerMock() );

		$this->assertFalse( $frontend->app_post_actions( true, $page ) );
		$this->assertTrue( $frontend->app_post_actions( true, $other ) );
		$this->assertFalse( $frontend->app_post_actions( false, $other ), 'Another plugin turning them off wins.' );
	}

	/**
	 * The public CSV download runs the browser check too (#2030): its
	 * script waits for the pre-flight and receives the same switch and
	 * strings as a certificate form.
	 */
	public function test_csv_download_page_gets_the_browser_check(): void {
		global $post;
		$post = Mockery::mock( 'WP_Post' );
		$post->post_content = '[ffc_csv_download]';

		Functions\when( 'has_shortcode' )->alias( function ( $content, $tag ) {
			return 'ffc_csv_download' === $tag;
		} );

		$deps = array();
		Functions\when( 'wp_enqueue_script' )->alias( function ( $handle, $src = '', $dependencies = array() ) use ( &$deps ) {
			$deps[ $handle ] = $dependencies;
		} );
		$localized = array();
		Functions\when( 'wp_localize_script' )->alias( function ( $handle, $name, $data ) use ( &$localized ) {
			$localized[ $name ] = $data;
		} );

		$frontend = new Frontend( $this->makeSubmissionHandlerMock() );
		$frontend->frontend_assets();

		$this->assertContains( 'ffc-preflight', $deps['ffc-csv-download'] );
		$this->assertTrue( $localized['ffcCsvDownload']['preflight']['browserCheck'] );
		$this->assertArrayHasKey( 'inAppTitle', $localized['ffcCsvDownload']['preflight']['strings'] );
		// #2341 — this page downloads a file; it issues nothing.
		$gate = $localized['ffcCsvDownload']['preflight']['strings'];
		$this->assertStringContainsString( 'download the file', $gate['browserFeaturesBody'] );
		$this->assertStringContainsString( 'this page', $gate['browserFeaturesTitle'] );
		// #2341 — the CPF/RF messages ffc-frontend-helpers.js reads come
		// from one list, so the CSV screen carries the same three.
		$strings = $localized['ffcCsvDownload']['strings'];
		$this->assertSame( 'Invalid CPF', $strings['cpfInvalid'] );
		$this->assertSame( 'Enter a valid CPF (11 digits) or RF (7 digits)', $strings['enterValidCpfRf'] );
		$this->assertSame( 'The ID must have exactly 7 digits (RF) or 11 digits (CPF).', $strings['idMustHaveDigits'] );
		$this->assertStringNotContainsString( 'certificate', implode( ' ', $gate ) );
		$this->assertSame( 'csv_download', $localized['ffcCsvDownload']['preflight']['telemetry']['type'] );
	}
}
