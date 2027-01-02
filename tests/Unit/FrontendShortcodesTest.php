<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Tests\Support\FakeCredentials;
use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Frontend\Shortcodes;
use FreeFormCertificate\Tests\Support\ButtonMarkup;

/**
 * @covers \FreeFormCertificate\Frontend\Shortcodes
 */
class FrontendShortcodesTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private Shortcodes $shortcodes;

	/** @var bool Whether the consumed-exception ledger holds every token (#2341). */
	private bool $ledger_consumed = false;

	/** @var mixed The `$wpdb` before the test, restored after it. */
	private $previous_wpdb;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $d = 0 ) => number_format( (float) $n, (int) $d ) );

		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( function ( $text ) { echo $text; } );
		Functions\when( 'esc_attr_e' )->alias( function ( $text ) { echo $text; } );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_textarea' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'selected' )->justReturn( '' );
		Functions\when( 'checked' )->justReturn( '' );
		Functions\when( 'wp_oembed_get' )->justReturn( false );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'get_privacy_policy_url' )->justReturn( 'https://example.com/privacy' );
		Functions\when( 'absint' )->alias( function ( $val ) { return abs( (int) $val ); } );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_rand' )->alias( function ( int $min = 0, int $max = 0 ) { return random_int( $min, $max ); } );
		Functions\when( 'wp_hash' )->alias( function ( $data ) { return hash( 'sha256', $data ); } );
		// #Item11: the schedule-exception render path checks the consumed-jti
		// ledger via get_option( 'ffc_sched_exc_used_<jti>', false ). Honor the
		// passed default for that key so an unspent token still renders its
		// banner; every other key keeps the legacy array() stand-in.
		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) {
				if ( is_string( $key ) && 0 === strpos( $key, 'ffc_sched_exc_used_' ) ) {
					return $default;
				}
				return array();
			}
		);
		// Sprint 5 #366: render_form() now reaches into
		// ScheduleExceptionSession which needs wp_salt + is_ssl +
		// setcookie stubs even on the no-exception path (the cookie
		// read is unconditional — only the embed is gated).
		Functions\when( 'wp_salt' )->justReturn( FakeCredentials::WP_SALT );
		Functions\when( 'is_ssl' )->justReturn( false );
		Functions\when( 'setcookie' )->justReturn( true );
		Functions\when( 'headers_sent' )->justReturn( false );
		// The challenge runs only over HTTPS since #3304.
		\FreeFormCertificate\Tests\Support\CaptchaScheme::secure();
		\FreeFormCertificate\Tests\Support\CaptchaScheme::widget();
		// The consumed-exception ledger is read from the options table, not
		// the options cache (#2341).
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->ledger_consumed = false;
		$wpdb                  = \Mockery::mock( 'wpdb' );
		$wpdb->options         = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql, ...$args ) => vsprintf( str_replace( '%s', "'%s'", (string) $sql ), $args ) );
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing( fn( $sql ) => $this->ledger_consumed && false !== strpos( (string) $sql, 'ffc_sched_exc_used_' ) ? '1' : null );
		$GLOBALS['wpdb'] = $wpdb;
		Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );
		// render_form() now reads RateLimiter::get_settings() unconditionally
		// (to decide the LGPD device notice in the global-ON + form-OFF gap),
		// which parses the settings option via wp_parse_args (#647).
		Functions\when( 'wp_parse_args' )->alias(
			static function ( $args, $defaults = array() ) {
				return array_merge( (array) $defaults, (array) $args );
			}
		);

		// The verification page links to its "Test my device" mode (#2040).
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/valid/' );
		Functions\when( 'remove_query_arg' )->alias( static fn( $key, $url ) => $url );
		// Both shapes: a key and a value, or an array of them (the widget's
		// challenge URL, #3304).
		Functions\when( 'add_query_arg' )->alias(
			static fn( $key, $value = null, $url = null ) => is_array( $key )
				? $value . '?' . http_build_query( $key )
				: $url . '?' . $key . '=' . $value
		);

		$this->shortcodes = new Shortcodes();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		unset( $_GET['token'], $_GET['ffc_invite'], $_GET['ffc_join_pass'] );
		$_COOKIE = array();
		$this->reset_rate_limit_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Reset RateLimitChecker's private static settings cache so a global
	 * device state set in one test does not leak into the next.
	 */
	private function reset_rate_limit_cache(): void {
		if ( ! class_exists( '\FreeFormCertificate\Security\RateLimitChecker' ) ) {
			return;
		}
		$ref = new \ReflectionProperty( '\FreeFormCertificate\Security\RateLimitChecker', 'settings_cache' );
		$ref->setAccessible( true );
		$ref->setValue( null, null );
	}

	/**
	 * Render a minimal form with the device subsystem in a chosen state.
	 *
	 * @param bool $global_on Global Device Fingerprint subsystem enabled.
	 * @param bool $form_on    Per-form device limit enabled.
	 * @param int  $form_id    Form ID to render.
	 * @return string Rendered HTML.
	 */
	private function render_form_with_device( bool $global_on, bool $form_on, int $form_id ): string {
		$this->reset_rate_limit_cache();
		Functions\when( 'shortcode_atts' )->alias( fn( $d, $a ) => array_merge( $d, $a ) );
		Functions\when( 'get_post_type' )->justReturn( 'ffc_form' );
		Functions\when( 'get_post' )->justReturn( (object) array( 'post_title' => 'My Certificate' ) );
		Functions\when( 'wp_rand' )->justReturn( 4 );
		Functions\when( 'wp_hash' )->justReturn( 'hash' );
		Functions\when( 'get_post_meta' )->alias(
			function ( $id, $key, $single = false ) use ( $form_on ) {
				if ( '_ffc_form_fields' === $key ) {
					return array(
						array( 'type' => 'text', 'name' => 'name', 'label' => 'Full Name', 'required' => true ),
					);
				}
				if ( '_ffc_device_limit_enabled' === $key ) {
					return $form_on ? '1' : '0';
				}
				if ( '_ffc_form_config' === $key ) {
					return array( 'restrictions' => array() );
				}
				return '';
			}
		);
		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) use ( $global_on ) {
				if ( is_string( $key ) && 0 === strpos( $key, 'ffc_sched_exc_used_' ) ) {
					return $default;
				}
				if ( 'ffc_rate_limit_settings' === $key ) {
					return array( 'device' => array( 'enabled' => $global_on ) );
				}
				return array();
			}
		);

		return (string) $this->shortcodes->render_form( array( 'id' => $form_id ) );
	}

	// ==================================================================
	// generate_security_fields()
	// ==================================================================

	public function test_generate_security_fields_contains_honeypot_and_captcha(): void {
		Functions\when( 'wp_rand' )->justReturn( 3 );

		$html = $this->shortcodes->generate_security_fields( 'verify' );

		$this->assertStringContainsString( 'ffc-honeypot-field', $html );
		$this->assertStringContainsString( 'ffc_hp_x7', $html );
		// The widget fetches its challenge for the block's context (#3304).
		$this->assertStringContainsString( '<altcha-widget', $html );
		$this->assertStringContainsString( 'context=verify', $html );

		// #951 a11y: the honeypot input must be wrapped by its <label> so it
		// carries an accessible name. Off-screen (not display:none), the field
		// is still in the a11y tree, so an unlabeled input is announced to
		// screen readers — a blind user could fill the "invisible" trap and be
		// rejected as a bot. The tempered-dot regex asserts the input sits
		// inside a single <label>…</label> with no closing tag in between.
		$this->assertMatchesRegularExpression(
			'#<label[^>]*>(?:(?!</label>).)*name="ffc_hp_x7"(?:(?!</label>).)*</label>#s',
			$html,
			'honeypot input must be inside its <label> for an accessible association'
		);
	}

	// ==================================================================
	// render_verification_page() — with magic token
	// ==================================================================

	public function test_render_verification_page_renders_magic_link_when_token_present(): void {
		$_GET['token'] = 'abc123magic';

		$html = $this->shortcodes->render_verification_page( array() );

		$this->assertStringContainsString( 'ffc-magic-link-container', $html );
		$this->assertStringContainsString( 'abc123magic', $html );
		$this->assertStringContainsString( 'ffc-verify-loading', $html );
	}

	// ==================================================================
	// render_verification_page() — without magic token
	// ==================================================================

	public function test_render_verification_page_includes_template_when_no_token(): void {
		unset( $_GET['token'] );

		// `tests/bootstrap.php` points FFC_PLUGIN_DIR at the repository, so
		// this renders the shipped `templates/verification-page.php`.
		Functions\when( 'wp_rand' )->justReturn( 2 );
		Functions\when( 'wp_hash' )->justReturn( 'hash' );

		$html = $this->shortcodes->render_verification_page( array() );

		$this->assertStringContainsString( 'ffc-verification-form', $html );

		// Verify is a family button (#1880), the hook kept.
		$buttons = ButtonMarkup::classes_by_hook( $html, 'ffc-submit-btn' );
		$this->assertCount( 1, $buttons );
		foreach ( array( 'ffc-btn', 'ffc-btn-primary', 'ffc-icon-checkmark', 'ffc-btn-block' ) as $class ) {
			$this->assertContains( $class, $buttons[0], "Verify lacks {$class}." );
		}
	}

	/**
	 * A code posted without JavaScript is verified on the page, and the
	 * result lands in the result region (#2695).
	 *
	 * @return void
	 */
	public function test_a_code_posted_without_script_is_verified_on_the_page(): void {
		unset( $_GET['token'] );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		$_POST = array(
			'ffc_auth_code' => 'abcd-1234',
			'ffc_hp_ts'     => \FreeFormCertificate\Tests\Support\HoneypotStamp::value(),
		) + \FreeFormCertificate\Tests\Support\CaptchaProof::solved( \FreeFormCertificate\Core\Captcha\CaptchaContext::VERIFY );
		$verifier = Mockery::mock( \FreeFormCertificate\Frontend\VerificationHandler::class );
		$verifier->shouldReceive( 'verify_certificate' )->once()->with( 'abcd-1234' )->andReturn(
			array(
				'success' => true,
				'html'    => '<div class="ffc-certificate-preview">VALID</div>',
				'message' => '',
			)
		);

		try {
			$html = ( new Shortcodes( $verifier ) )->render_verification_page( array() );
		} finally {
			$_POST = array();
		}

		$this->assertMatchesRegularExpression( '#<div class="ffc-verify-result"[^>]*><div class="ffc-certificate-preview">VALID</div></div>#', $html );
		$this->assertStringContainsString( 'ffc-verification-form', $html );
	}

	/**
	 * A post that fails the security fields says why and never reaches the
	 * lookup (#2695).
	 *
	 * @return void
	 */
	public function test_a_post_without_the_security_fields_is_refused_before_the_lookup(): void {
		unset( $_GET['token'] );
		$_POST    = array( 'ffc_auth_code' => 'ABCD-1234' );
		$verifier = Mockery::mock( \FreeFormCertificate\Frontend\VerificationHandler::class );
		$verifier->shouldNotReceive( 'verify_certificate' );

		try {
			$html = ( new Shortcodes( $verifier ) )->render_verification_page( array() );
		} finally {
			$_POST = array();
		}

		$this->assertMatchesRegularExpression( '#<div class="ffc-verify-result"[^>]*><p class="ffc-verify-message">[^<]+</p></div>#', $html );
	}

	/**
	 * A lookup that finds nothing shows its message, escaped (#2695).
	 *
	 * @return void
	 */
	public function test_a_failed_lookup_shows_its_message(): void {
		unset( $_GET['token'] );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		$_POST = array(
			'ffc_auth_code' => 'ABCD-1234',
			'ffc_hp_ts'     => \FreeFormCertificate\Tests\Support\HoneypotStamp::value(),
		) + \FreeFormCertificate\Tests\Support\CaptchaProof::solved( \FreeFormCertificate\Core\Captcha\CaptchaContext::VERIFY );
		$verifier = Mockery::mock( \FreeFormCertificate\Frontend\VerificationHandler::class );
		$verifier->shouldReceive( 'verify_certificate' )->once()->andReturn(
			array(
				'success' => false,
				'html'    => '',
				'message' => 'Code not found.',
			)
		);

		try {
			$html = ( new Shortcodes( $verifier ) )->render_verification_page( array() );
		} finally {
			$_POST = array();
		}

		$this->assertStringContainsString( '<p class="ffc-verify-message">Code not found.</p></div>', $html );
	}

	/**
	 * A page opened without a post leaves the result region empty.
	 *
	 * @return void
	 */
	public function test_a_page_without_a_post_leaves_the_result_empty(): void {
		unset( $_GET['token'] );
		$_POST    = array();
		$verifier = Mockery::mock( \FreeFormCertificate\Frontend\VerificationHandler::class );
		$verifier->shouldNotReceive( 'verify_certificate' );

		$html = ( new Shortcodes( $verifier ) )->render_verification_page( array() );

		$this->assertMatchesRegularExpression( '#<div class="ffc-verify-result"[^>]*></div>#', $html );
	}

	/**
	 * The verification form links to the "Test my device" mode of the same
	 * page (#2040).
	 *
	 * @return void
	 */
	public function test_verification_page_links_to_the_device_check(): void {
		unset( $_GET['token'], $_GET['ffc_device_check'] );
		Functions\when( 'wp_rand' )->justReturn( 2 );
		Functions\when( 'wp_hash' )->justReturn( 'hash' );

		$html = $this->shortcodes->render_verification_page( array() );

		$this->assertStringContainsString( 'ffc-verification-device-check', $html );
		$this->assertStringContainsString( 'href="https://example.com/valid/?ffc_device_check=1"', $html );
	}

	/**
	 * In that mode the page shows the device test instead of the form, with
	 * a way back.
	 *
	 * @return void
	 */
	public function test_device_check_mode_replaces_the_verification_form(): void {
		unset( $_GET['token'] );
		$_GET['ffc_device_check'] = '1';
		try {
			$html = $this->shortcodes->render_verification_page( array() );
		} finally {
			unset( $_GET['ffc_device_check'] );
		}

		$this->assertStringContainsString( 'ffc-device-check', $html );
		$this->assertStringNotContainsString( 'ffc-verification-form', $html );
		$this->assertStringContainsString( 'href="https://example.com/valid/"', $html );
	}

	/**
	 * The quiz dialog's Start again is a neutral family button with the sync
	 * icon (#1880), keeping both hooks `ffc-quiz-leave.js` and the stylesheet
	 * history read.
	 *
	 * @return void
	 */
	public function test_quiz_leave_dialog_start_again_is_a_neutral_family_button(): void {
		$method = new \ReflectionMethod( Shortcodes::class, 'render_quiz_leave_dialog' );
		$method->setAccessible( true );

		ob_start();
		$method->invoke( $this->shortcodes, 42 );
		$html = (string) ob_get_clean();

		$buttons = ButtonMarkup::classes_by_hook( $html, 'ffc-quiz-leave-restart' );
		$this->assertCount( 1, $buttons );
		foreach ( array( 'ffc-btn', 'ffc-btn-neutral', 'ffc-icon-sync', 'ffc-submit-btn' ) as $class ) {
			$this->assertContains( $class, $buttons[0], "Start again lacks {$class}." );
		}
		$this->assertNotContains( 'ffc-btn-primary', $buttons[0] );
		$this->assertStringContainsString( 'Start again', $html );
	}

	// ==================================================================
	// render_form() — invalid form ID
	// ==================================================================

	public function test_render_form_returns_error_for_invalid_form_id(): void {
		Functions\when( 'shortcode_atts' )->alias( function ( $defaults, $atts ) {
			return array_merge( $defaults, $atts );
		} );
		Functions\when( 'get_post_type' )->justReturn( 'post' ); // Not ffc_form

		$html = $this->shortcodes->render_form( array( 'id' => 99 ) );

		$this->assertStringContainsString( 'Form not found', $html );
	}

	// ==================================================================
	// render_form() — form with no fields
	// ==================================================================

	public function test_render_form_returns_error_when_no_fields(): void {
		Functions\when( 'shortcode_atts' )->alias( function ( $defaults, $atts ) {
			return array_merge( $defaults, $atts );
		} );
		Functions\when( 'get_post_type' )->justReturn( 'ffc_form' );
		Functions\when( 'get_post' )->justReturn( (object) array( 'post_title' => 'Test Form' ) );
		Functions\when( 'get_post_meta' )->justReturn( '' );

		$html = $this->shortcodes->render_form( array( 'id' => 10 ) );

		$this->assertStringContainsString( 'Form has no fields', $html );
	}

	// ==================================================================
	// render_form() — form with zero ID
	// ==================================================================

	public function test_render_form_returns_error_when_id_is_zero(): void {
		Functions\when( 'shortcode_atts' )->alias( function ( $defaults, $atts ) {
			return array_merge( $defaults, $atts );
		} );

		$html = $this->shortcodes->render_form( array( 'id' => 0 ) );

		$this->assertStringContainsString( 'Form not found', $html );
	}

	// ==================================================================
	// render_form() — full form render with fields
	// ==================================================================

	public function test_render_form_renders_form_with_fields(): void {
		Functions\when( 'shortcode_atts' )->alias( function ( $defaults, $atts ) {
			return array_merge( $defaults, $atts );
		} );
		Functions\when( 'get_post_type' )->justReturn( 'ffc_form' );
		Functions\when( 'get_post' )->justReturn( (object) array( 'post_title' => 'My Certificate' ) );
		Functions\when( 'wp_rand' )->justReturn( 4 );
		Functions\when( 'wp_hash' )->justReturn( 'hash' );

		$call_count = 0;
		Functions\when( 'get_post_meta' )->alias( function ( $id, $key, $single ) use ( &$call_count ) {
			$call_count++;
			if ( $key === '_ffc_form_fields' ) {
				return array(
					array( 'type' => 'text', 'name' => 'name', 'label' => 'Full Name', 'required' => true ),
					array( 'type' => 'textarea', 'name' => 'notes', 'label' => 'Notes' ),
				);
			}
			if ( $key === '_ffc_geofence_config' ) {
				return '';
			}
			if ( $key === '_ffc_form_config' ) {
				return array( 'restrictions' => array() );
			}
			return '';
		} );

		$html = $this->shortcodes->render_form( array( 'id' => 42 ) );

		$this->assertStringContainsString( 'My Certificate', $html );
		$this->assertStringContainsString( 'ffc-submission-form', $html );
		$this->assertStringContainsString( 'Full Name', $html );
		$this->assertStringContainsString( 'textarea', $html );
		$this->assertStringContainsString( 'ffc-lgpd-consent', $html );
		// The consent links the site's privacy page (#2537).
		$this->assertStringContainsString( '<a href="https://example.com/privacy" target="_blank" rel="noopener">Privacy Policy</a>', $html );
		$this->assertStringContainsString( 'ffc-submit-btn', $html );
		$this->assertStringContainsString( 'ffc_hp_x7', $html );

		// The Submit is a family button (#1880): primary with the check icon,
		// full width, and `ffc-submit-btn` kept as the hook scripts read.
		$buttons = ButtonMarkup::classes_by_hook( $html, 'ffc-submit-btn' );
		$this->assertCount( 1, $buttons );
		foreach ( array( 'ffc-btn', 'ffc-btn-primary', 'ffc-icon-checkmark', 'ffc-btn-block' ) as $class ) {
			$this->assertContains( $class, $buttons[0], "The form's Submit lacks {$class}." );
		}
		$this->assertStringContainsString( 'type="submit"', $html );
	}

	// ==================================================================
	// LGPD consent — device notice branches (#647)
	// ==================================================================

	public function test_render_form_shows_generic_fraud_notice_when_global_on_form_off(): void {
		$html = $this->render_form_with_device( true, false, 51 );

		// Generic, truthful monitoring line — no device-duplicate claim.
		$this->assertStringContainsString( 'ffc-fraud-monitoring-notice', $html );
		$this->assertStringContainsString( 'logged and may be audited', $html );
		// The device-specific disclosure must NOT appear (no signal collected).
		$this->assertStringNotContainsString( 'ffc-device-disclosure', $html );
	}

	public function test_render_form_shows_device_disclosure_when_global_on_form_on(): void {
		$html = $this->render_form_with_device( true, true, 52 );

		// Form ON: the honest device disclosure appears...
		$this->assertStringContainsString( 'ffc-device-disclosure', $html );
		$this->assertStringContainsString( 'anonymously identify your device', $html );
		// ...and the generic gap-notice does not.
		$this->assertStringNotContainsString( 'ffc-fraud-monitoring-notice', $html );
	}

	public function test_render_form_shows_no_device_notice_when_global_off(): void {
		$html = $this->render_form_with_device( false, false, 53 );

		$this->assertStringNotContainsString( 'ffc-fraud-monitoring-notice', $html );
		$this->assertStringNotContainsString( 'ffc-device-disclosure', $html );
	}

	// ==================================================================
	// render_form() — with password restriction
	// ==================================================================

	public function test_render_form_shows_password_field_when_restriction_active(): void {
		Functions\when( 'shortcode_atts' )->alias( function ( $defaults, $atts ) {
			return array_merge( $defaults, $atts );
		} );
		Functions\when( 'get_post_type' )->justReturn( 'ffc_form' );
		Functions\when( 'get_post' )->justReturn( (object) array( 'post_title' => 'Protected Form' ) );
		Functions\when( 'wp_rand' )->justReturn( 1 );
		Functions\when( 'wp_hash' )->justReturn( 'h' );

		Functions\when( 'get_post_meta' )->alias( function ( $id, $key, $single ) {
			if ( $key === '_ffc_form_fields' ) {
				return array( array( 'type' => 'text', 'name' => 'name', 'label' => 'Name', 'required' => true ) );
			}
			if ( $key === '_ffc_form_config' ) {
				return array( 'restrictions' => array( 'password' => '1' ) );
			}
			return '';
		} );

		$html = $this->shortcodes->render_form( array( 'id' => 5 ) );

		$this->assertStringContainsString( 'ffc_password', $html );
		$this->assertStringContainsString( 'type="password"', $html );
	}

	/**
	 * #1731 — a quiz that resets when the window is left says so, lists its
	 * scored questions for the script, and carries the counter and dialog.
	 */
	private function render_quiz_form( array $config ): string {
		Functions\when( 'shortcode_atts' )->alias( static fn( $defaults, $atts ) => array_merge( $defaults, $atts ) );
		Functions\when( 'get_post_type' )->justReturn( 'ffc_form' );
		Functions\when( 'get_post' )->justReturn( (object) array( 'post_title' => 'Quiz' ) );
		Functions\when( 'wp_rand' )->justReturn( 1 );
		Functions\when( 'wp_hash' )->justReturn( 'h' );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) use ( $config ) {
				if ( '_ffc_form_fields' === $key ) {
					return array(
						array( 'type' => 'text', 'name' => 'name', 'label' => 'Name', 'required' => true ),
						array( 'type' => 'radio', 'name' => 'q1', 'label' => 'Q1', 'choices' => array( 'A', 'B' ), 'quiz_scored' => '1', 'quiz_mode' => 'correct', 'correct' => array( 'A' ) ),
						array( 'type' => 'text', 'name' => 'q2', 'label' => 'Q2', 'quiz_scored' => '0' ),
					);
				}
				return '_ffc_form_config' === $key ? $config : '';
			}
		);
		return $this->shortcodes->render_form( array( 'id' => 5 ) );
	}

	public function test_a_reset_quiz_warns_lists_its_questions_and_carries_the_dialog(): void {
		$html = $this->render_quiz_form( array( 'quiz_enabled' => '1', 'quiz_reset_on_leave' => '1' ) );

		// `esc_attr` is an identity stub here, so the JSON arrives unencoded.
		$this->assertStringContainsString( 'data-ffc-quiz-leave="["q1"]"', $html, 'Only the scored question is cleared.' );
		$this->assertStringContainsString( 'data-ffc-notice="quiz-leave"', $html );
		$this->assertStringContainsString( 'ffc-icon-eye', $html );
		$this->assertStringContainsString( '<strong class="ffc-notice-title">Stay on this page while you answer.</strong>', $html );
		// A system notice sits above the title; the counter and the dialog
		// stay inside the form, which posts the one and opens the other (#1842).
		$this->assertLessThan( strpos( $html, 'ffc-form-title' ), strpos( $html, 'data-ffc-notice="quiz-leave"' ), 'The notice precedes the title.' );
		$this->assertGreaterThan( strpos( $html, '<form' ), strpos( $html, 'name="ffc_quiz_focus_losses"' ), 'The counter is posted with the form.' );
		$this->assertStringNotContainsString( 'ffc-form-info-block', $html, 'Not the operator\'s Info block.' );
		$this->assertStringContainsString( 'name="ffc_quiz_focus_losses"', $html );
		$this->assertMatchesRegularExpression( '/class="ffc-modal ffc-quiz-leave-overlay" role="alertdialog" aria-modal="true"[^>]*hidden>/', $html );
	}

	/**
	 * #1745 — the level reaches the script, and only Strict carries the
	 * grace a lost focus must outlast, read from the global setting.
	 */
	public function test_the_level_and_the_strict_grace_reach_the_script(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => 'ffc_settings' === $key ? array( 'quiz_focus_grace_ms' => 1500 ) : $default );

		$moderate = $this->render_quiz_form( array( 'quiz_enabled' => '1', 'quiz_reset_on_leave' => '1' ) );
		$strict   = $this->render_quiz_form( array( 'quiz_enabled' => '1', 'quiz_reset_on_leave' => '2' ) );

		$this->assertStringContainsString( 'data-ffc-quiz-leave-level="1"', $moderate );
		$this->assertStringNotContainsString( 'data-ffc-quiz-leave-grace', $moderate );
		$this->assertStringNotContainsString( 'clicking another window', $moderate );

		$this->assertStringContainsString( 'data-ffc-quiz-leave-level="2" data-ffc-quiz-leave-grace="1500"', $strict );
		$this->assertStringContainsString( 'clicking another window clears your answers', $strict, 'The participant is told what Strict watches.' );
	}

	public function test_a_quiz_without_the_reset_and_a_plain_form_carry_none_of_it(): void {
		foreach ( array( array( 'quiz_enabled' => '1', 'quiz_reset_on_leave' => '0' ), array( 'quiz_enabled' => '0', 'quiz_reset_on_leave' => '1' ) ) as $config ) {
			$html = $this->render_quiz_form( $config );
			$this->assertStringNotContainsString( 'data-ffc-quiz-leave', $html );
			$this->assertStringNotContainsString( 'ffc_quiz_focus_losses', $html );
		}
	}

	// ==================================================================
	// render_form() — with ticket restriction
	// ==================================================================

	public function test_render_form_shows_ticket_field_when_restriction_active(): void {
		Functions\when( 'shortcode_atts' )->alias( function ( $defaults, $atts ) {
			return array_merge( $defaults, $atts );
		} );
		Functions\when( 'get_post_type' )->justReturn( 'ffc_form' );
		Functions\when( 'get_post' )->justReturn( (object) array( 'post_title' => 'Ticket Form' ) );
		Functions\when( 'wp_rand' )->justReturn( 1 );
		Functions\when( 'wp_hash' )->justReturn( 'h' );

		Functions\when( 'get_post_meta' )->alias( function ( $id, $key, $single ) {
			if ( $key === '_ffc_form_fields' ) {
				return array( array( 'type' => 'text', 'name' => 'name', 'label' => 'Name' ) );
			}
			if ( $key === '_ffc_form_config' ) {
				return array( 'restrictions' => array( 'ticket' => '1' ) );
			}
			return '';
		} );

		$html = $this->shortcodes->render_form( array( 'id' => 7 ) );

		$this->assertStringContainsString( 'ffc_ticket', $html );
		$this->assertStringContainsString( 'Ticket Code', $html );
	}

	/**
	 * A form with a name and an e-mail field, invite-only when asked (#1948).
	 */
	private function render_invite_form( bool $invite_only ): string {
		Functions\when( 'shortcode_atts' )->alias( static fn( $defaults, $atts ) => array_merge( $defaults, $atts ) );
		Functions\when( 'get_post_type' )->justReturn( 'ffc_form' );
		Functions\when( 'get_post' )->justReturn( (object) array( 'post_title' => 'Evaluation' ) );
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) use ( $invite_only ) {
				if ( '_ffc_form_fields' === $key ) {
					return array(
						array(
							'type'  => 'text',
							'name'  => 'name',
							'label' => 'Name',
						),
						array(
							'type'  => 'email',
							'name'  => 'email',
							'label' => 'E-mail',
						),
					);
				}
				if ( '_ffc_form_config' === $key ) {
					return $invite_only ? array( 'restrictions' => array( 'invite' => '1' ) ) : array();
				}
				return '';
			}
		);

		return $this->shortcodes->render_form( array( 'id' => 7 ) );
	}

	public function test_an_invitation_fills_and_locks_name_and_email_and_carries_the_code(): void {
		$_GET['ffc_invite'] = '5.7.abc';
		Filters\expectApplied( 'ffc_form_invite' )->once()->with( null, 7, '5.7.abc', null )->andReturn(
			array(
				'booking_id' => 5,
				'user_id'    => 7,
				'name'       => 'Ana Souza',
				'email'      => 'ana@example.org',
				'event'      => 'Workshop',
			)
		);

		$html = $this->render_invite_form( true );

		$this->assertStringContainsString( 'name="ffc_invite" value="5.7.abc"', $html );
		$this->assertSame( 2, substr_count( $html, 'readonly aria-readonly="true"' ) );
		$this->assertStringContainsString( 'value="Ana Souza"', $html );
		$this->assertStringContainsString( 'Filling in as Ana Souza, for Workshop.', $html );
	}

	public function test_a_refused_invitation_on_an_invite_only_form_says_why_and_whom_to_ask(): void {
		$_GET['ffc_invite'] = 'bad';
		Filters\expectApplied( 'ffc_form_invite' )->andReturn( new \WP_Error( 'closed', 'The period to fill in this form has ended.' ) );

		$html = $this->render_invite_form( true );

		$this->assertStringContainsString( 'The period to fill in this form has ended.', $html );
		$this->assertStringContainsString( 'contact whoever sent you the invitation', $html );
		$this->assertStringNotContainsString( '<form', $html );
	}

	public function test_a_dead_invitation_on_an_open_form_shows_the_form_unfilled(): void {
		// #2341: a form open to everyone does not need the link, so an old
		// one shows the form as anyone else sees it, with a notice.
		$_GET['ffc_invite'] = 'bad';
		Filters\expectApplied( 'ffc_form_invite' )->andReturn( new \WP_Error( 'invalid', 'This invitation link is not valid.' ) );

		$html = $this->render_invite_form( false );

		$this->assertStringContainsString( '<form', $html );
		$this->assertStringContainsString( 'The invitation link is not needed', $html );
		$this->assertStringNotContainsString( 'name="ffc_invite"', $html, 'The dead code is not posted.' );
		$this->assertStringNotContainsString( 'readonly', $html, 'Nothing is filled in or locked.' );
		$this->assertStringNotContainsString( 'not valid', $html );
	}

	/**
	 * A certificate form that takes on-site sign-up (#2968).
	 *
	 * @param array<string, string> $terminal The form's terminal settings.
	 */
	private function render_join_form( array $terminal, bool $logged_in = false ): string {
		Functions\when( 'shortcode_atts' )->alias( static fn( $defaults, $atts ) => array_merge( $defaults, $atts ) );
		Functions\when( 'get_post_type' )->justReturn( 'ffc_form' );
		Functions\when( 'get_post' )->justReturn( (object) array( 'post_title' => 'Workshop' ) );
		Functions\when( 'wp_rand' )->justReturn( 1 );
		Functions\when( 'wp_hash' )->justReturn( 'h' );
		Functions\when( 'is_user_logged_in' )->justReturn( $logged_in );
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) use ( $terminal ) {
				if ( '_ffc_form_fields' === $key ) {
					return array(
						array( 'type' => 'text', 'name' => 'name', 'label' => 'Name', 'required' => true ),
						array( 'type' => 'email', 'name' => 'email', 'label' => 'E-mail', 'required' => true ),
						array( 'type' => 'text', 'name' => 'cpf_rf', 'label' => 'CPF/RF', 'required' => true ),
					);
				}
				return '_ffc_form_config' === $key ? array( 'terminal' => $terminal ) : '';
			}
		);
		return $this->shortcodes->render_form( array( 'id' => 5 ) );
	}

	public function test_a_terminal_pass_adds_the_password_and_carries_the_pass(): void {
		$_GET['ffc_join_pass'] = \FreeFormCertificate\Core\TerminalJoinPass::issue( 3, 'certificate_form', 5, 5, time() );
		$html                  = $this->render_join_form( array( 'enabled' => '1', 'join' => '1' ) );

		$this->assertStringContainsString( 'name="ffc_join_pass" value="' . $_GET['ffc_join_pass'] . '"', $html );
		$this->assertStringContainsString( 'name="ffc_join_password"', $html );
		$this->assertStringContainsString( 'name="ffc_join_password_confirm"', $html );
		$this->assertStringContainsString( 'autocomplete="new-password"', $html );
		$this->assertStringContainsString( 'Sign-up at the event:', $html );

		$signed_in = $this->render_join_form( array( 'enabled' => '1', 'join' => '1' ), true );
		$this->assertStringContainsString( 'name="ffc_join_pass"', $signed_in );
		$this->assertStringNotContainsString( 'name="ffc_join_password"', $signed_in, 'a signed-in person has an account' );

		$_GET['ffc_join_pass'] = 'fake-forged-pass';
		$forged                = $this->render_join_form( array( 'enabled' => '1', 'join' => '1' ) );
		$this->assertStringNotContainsString( 'ffc_join_password', $forged );
		$this->assertStringContainsString( '<form', $forged, 'an open form still shows' );
	}

	public function test_a_projected_code_s_pass_opens_the_sign_up_too(): void {
		// A booking's projected code (#3358) issues a pass with no terminal.
		$_GET['ffc_join_pass'] = \FreeFormCertificate\Core\TerminalJoinPass::issue( 0, 'audience_booking', 30, 5, time() );
		$html                  = $this->render_join_form( array( 'enabled' => '1', 'join' => '1', 'only' => '1' ) );

		$this->assertStringContainsString( '<form', $html, 'it opens a form that opens only from the event' );
		$this->assertStringContainsString( 'name="ffc_join_pass" value="' . $_GET['ffc_join_pass'] . '"', $html );
		$this->assertStringContainsString( 'name="ffc_join_password"', $html );
	}

	public function test_a_sign_up_pass_opens_a_post_event_form_that_admits_invitations_only(): void {
		// The event's sign-up form is its post-event form, bound to invitations (#3382).
		\Brain\Monkey\Filters\expectApplied( \FreeFormCertificate\Frontend\FormInvite::REQUIRED_FILTER )->andReturn( true );

		$closed = $this->render_join_form( array() );
		$this->assertStringContainsString( 'open by invitation only', $closed, 'without a pass it still takes invited people only' );

		$_GET['ffc_join_pass'] = 'fake-expired-pass';
		$this->assertStringContainsString( 'open by invitation only', $this->render_join_form( array() ), 'an expired pass admits no one' );

		$_GET['ffc_join_pass'] = \FreeFormCertificate\Core\TerminalJoinPass::issue( 0, 'audience_booking', 30, 5, time() );
		$html                  = $this->render_join_form( array() );
		$this->assertStringContainsString( '<form', $html );
		$this->assertStringNotContainsString( 'open by invitation only', $html );
		$this->assertStringContainsString( 'name="ffc_join_password"', $html );
	}

	public function test_a_signed_in_form_starts_from_the_account(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 77 );
		Functions\when( 'wp_salt' )->justReturn( \FreeFormCertificate\Tests\Support\FakeCredentials::WP_SALT );
		Functions\when( 'get_userdata' )->alias(
			static function ( $id ) {
				$user               = new \WP_User( (int) $id );
				$user->display_name = 'Maria da Silva';
				$user->user_email   = 'maria@example.test';
				return $user;
			}
		);
		$cpf = (string) \FreeFormCertificate\Core\Encryption::encrypt( \FreeFormCertificate\Tests\Support\Identifiers::CPF_A );
		Functions\when( 'get_user_meta' )->alias( static fn( $id, $key = '' ) => 'ffc_user_cpf' === $key ? $cpf : '' );

		$html = $this->render_join_form( array(), true );

		$this->assertStringContainsString( 'value="Maria da Silva"', $html );
		$this->assertStringContainsString( 'value="maria@example.test"', $html );
		$this->assertStringNotContainsString( \FreeFormCertificate\Tests\Support\Identifiers::CPF_A, $html, 'the CPF/RF is drawn masked' );
		$this->assertStringContainsString( 'data-ffc-notice="signed-in"', $html );

		$visitor = $this->render_join_form( array() );
		$this->assertStringNotContainsString( 'Maria da Silva', $visitor );
		$this->assertStringNotContainsString( 'data-ffc-notice="signed-in"', $visitor );
	}

	public function test_a_form_that_opens_only_from_the_terminal_needs_its_pass(): void {
		$closed = $this->render_join_form( array( 'enabled' => '1', 'join' => '1', 'only' => '1' ) );
		$this->assertStringNotContainsString( '<form', $closed );
		$this->assertStringContainsString( 'filled in at the event', $closed );

		$_GET['ffc_join_pass'] = 'fake-expired-pass';
		$this->assertStringContainsString( 'sign-up link expired', $this->render_join_form( array( 'enabled' => '1', 'join' => '1', 'only' => '1' ) ) );

		$_GET['ffc_join_pass'] = \FreeFormCertificate\Core\TerminalJoinPass::issue( 3, 'certificate_form', 5, 5, time() );
		$this->assertStringContainsString( '<form', $this->render_join_form( array( 'enabled' => '1', 'join' => '1', 'only' => '1' ) ) );
	}

	public function test_an_invite_only_form_shows_nothing_without_an_invitation(): void {
		$closed = $this->render_invite_form( true );
		$open   = $this->render_invite_form( false );

		$this->assertStringContainsString( 'open by invitation only', $closed );
		$this->assertStringNotContainsString( '<form', $closed );
		$this->assertStringContainsString( '<form', $open );
		$this->assertStringNotContainsString( 'readonly', $open );
	}

	// ==================================================================
	// render_form() — geofence wrapper class
	// ==================================================================

	public function test_render_form_adds_geofence_class_when_enabled(): void {
		Functions\when( 'shortcode_atts' )->alias( function ( $defaults, $atts ) {
			return array_merge( $defaults, $atts );
		} );
		Functions\when( 'get_post_type' )->justReturn( 'ffc_form' );
		Functions\when( 'get_post' )->justReturn( (object) array( 'post_title' => 'Geo Form' ) );
		Functions\when( 'wp_rand' )->justReturn( 2 );
		Functions\when( 'wp_hash' )->justReturn( 'h' );

		Functions\when( 'get_post_meta' )->alias( function ( $id, $key, $single ) {
			if ( $key === '_ffc_form_fields' ) {
				return array( array( 'type' => 'text', 'name' => 'name', 'label' => 'Name' ) );
			}
			if ( $key === '_ffc_geofence_config' ) {
				return array( 'datetime_enabled' => '1', 'geo_enabled' => '0' );
			}
			if ( $key === '_ffc_form_config' ) {
				return array( 'restrictions' => array() );
			}
			return '';
		} );

		$html = $this->shortcodes->render_form( array( 'id' => 3 ) );

		$this->assertStringContainsString( 'ffc-has-geofence', $html );
	}

	// ==================================================================
	// render_form() — field types: select, radio, hidden, info, embed
	// ==================================================================

	public function test_render_form_renders_select_field(): void {
		Functions\when( 'shortcode_atts' )->alias( function ( $defaults, $atts ) {
			return array_merge( $defaults, $atts );
		} );
		Functions\when( 'get_post_type' )->justReturn( 'ffc_form' );
		Functions\when( 'get_post' )->justReturn( (object) array( 'post_title' => 'Select Form' ) );
		Functions\when( 'wp_rand' )->justReturn( 1 );
		Functions\when( 'wp_hash' )->justReturn( 'h' );

		Functions\when( 'get_post_meta' )->alias( function ( $id, $key, $single ) {
			if ( $key === '_ffc_form_fields' ) {
				return array(
					array( 'type' => 'select', 'name' => 'program', 'label' => 'Program', 'options' => 'Option A,Option B,Option C' ),
					array( 'type' => 'radio', 'name' => 'choice', 'label' => 'Choice', 'options' => 'Yes,No' ),
					array( 'type' => 'hidden', 'name' => 'ref_id', 'label' => '', 'default_value' => '123' ),
					array( 'type' => 'info', 'name' => '', 'label' => 'Important', 'content' => 'Read carefully.' ),
				);
			}
			if ( $key === '_ffc_form_config' ) {
				return array( 'restrictions' => array() );
			}
			return '';
		} );

		$html = $this->shortcodes->render_form( array( 'id' => 20 ) );

		$this->assertStringContainsString( '<select', $html );
		$this->assertStringContainsString( 'Option A', $html );
		$this->assertStringContainsString( 'ffc-radio-group', $html );
		$this->assertStringContainsString( 'type="hidden"', $html );
		$this->assertStringContainsString( 'ref_id', $html );
		$this->assertStringContainsString( 'ffc-form-info-block', $html );
		$this->assertStringContainsString( 'Read carefully.', $html );
	}

	// ==================================================================
	// render_form() — embed field with image URL
	// ==================================================================

	public function test_render_form_renders_embed_image(): void {
		Functions\when( 'shortcode_atts' )->alias( function ( $defaults, $atts ) {
			return array_merge( $defaults, $atts );
		} );
		Functions\when( 'get_post_type' )->justReturn( 'ffc_form' );
		Functions\when( 'get_post' )->justReturn( (object) array( 'post_title' => 'Embed Form' ) );
		Functions\when( 'wp_rand' )->justReturn( 1 );
		Functions\when( 'wp_hash' )->justReturn( 'h' );

		Functions\when( 'get_post_meta' )->alias( function ( $id, $key, $single ) {
			if ( $key === '_ffc_form_fields' ) {
				return array(
					array( 'type' => 'embed', 'name' => '', 'label' => 'Photo', 'embed_url' => 'https://example.com/photo.jpg' ),
				);
			}
			if ( $key === '_ffc_form_config' ) {
				return array( 'restrictions' => array() );
			}
			return '';
		} );

		$html = $this->shortcodes->render_form( array( 'id' => 30 ) );

		$this->assertStringContainsString( 'ffc-form-embed-block', $html );
		$this->assertStringContainsString( '<img', $html );
		$this->assertStringContainsString( 'photo.jpg', $html );
	}

	// ==================================================================
	// render_form() — cpf_rf field gets tel type
	// ==================================================================

	public function test_render_form_renders_cpf_rf_as_tel(): void {
		Functions\when( 'shortcode_atts' )->alias( function ( $defaults, $atts ) {
			return array_merge( $defaults, $atts );
		} );
		Functions\when( 'get_post_type' )->justReturn( 'ffc_form' );
		Functions\when( 'get_post' )->justReturn( (object) array( 'post_title' => 'CPF Form' ) );
		Functions\when( 'wp_rand' )->justReturn( 1 );
		Functions\when( 'wp_hash' )->justReturn( 'h' );

		Functions\when( 'get_post_meta' )->alias( function ( $id, $key, $single ) {
			if ( $key === '_ffc_form_fields' ) {
				return array(
					array( 'type' => 'text', 'name' => 'cpf_rf', 'label' => 'CPF/RF', 'required' => true ),
				);
			}
			if ( $key === '_ffc_form_config' ) {
				return array( 'restrictions' => array() );
			}
			return '';
		} );

		$html = $this->shortcodes->render_form( array( 'id' => 1 ) );

		$this->assertStringContainsString( 'type="tel"', $html );
	}

	// ==================================================================
	// Schedule exception consumption (#366 Sprint 5)
	// ==================================================================

	/**
	 * Stub a minimal `render_form()` happy path with a per-test override
	 * of geofence config + form fields. Returns the rendered HTML.
	 *
	 * @param array<string, mixed> $geofence_overrides Geofence config to merge.
	 */
	private function render_form_with( array $geofence_overrides = array() ): string {
		Functions\when( 'shortcode_atts' )->alias( fn( $d, $a ) => array_merge( $d, $a ) );
		Functions\when( 'get_post_type' )->justReturn( 'ffc_form' );
		Functions\when( 'get_post' )->justReturn( (object) array( 'post_title' => 'Test Form' ) );
		Functions\when( 'wp_rand' )->justReturn( 5 );
		Functions\when( 'wp_hash' )->justReturn( 'hash' );

		Functions\when( 'get_post_meta' )->alias( static function ( $id, $key ) use ( $geofence_overrides ) {
			if ( '_ffc_form_fields' === $key ) {
				return array(
					array( 'type' => 'text', 'name' => 'name', 'label' => 'Name' ),
				);
			}
			if ( '_ffc_geofence_config' === $key ) {
				return $geofence_overrides ?: '';
			}
			if ( '_ffc_form_config' === $key ) {
				return array( 'restrictions' => array() );
			}
			return '';
		} );

		return $this->shortcodes->render_form( array( 'id' => 42 ) );
	}

	public function test_render_form_omits_schedule_exception_banner_when_no_cookie(): void {
		$html = $this->render_form_with();

		$this->assertStringNotContainsString( 'data-ffc-notice="schedule-exception"', $html );
		$this->assertStringNotContainsString( 'ffc_schedule_exception_token', $html );
	}

	public function test_render_form_omits_banner_when_cookie_is_tampered(): void {
		$_COOKIE['ffc_exception_42'] = 'not-a-valid.token';

		$html = $this->render_form_with();

		$this->assertStringNotContainsString( 'data-ffc-notice="schedule-exception"', $html );
		$this->assertStringNotContainsString( 'ffc_schedule_exception_token', $html );
	}

	public function test_render_form_embeds_banner_and_hidden_input_when_cookie_is_valid(): void {
		$token = \FreeFormCertificate\Frontend\ScheduleExceptionSession::create(
			42,
			'08:00',
			'17:30',
			str_repeat( 'a', 64 )
		);
		$_COOKIE['ffc_exception_42'] = $token;

		$html = $this->render_form_with();

		// Banner present + carries both override values.
		$this->assertStringContainsString( 'data-ffc-notice="schedule-exception"', $html );
		$this->assertStringContainsString( '<div class="ffc-notice ffc-notice-info" role="status" aria-live="polite" data-ffc-notice="schedule-exception"><span class="ffc-notice-icon ffc-icon-clock" aria-hidden="true"></span>', $html );
		$this->assertLessThan( strpos( $html, 'ffc-form-title' ), strpos( $html, 'data-ffc-notice="schedule-exception"' ), 'The banner sits above the title (#1842).' );
		$this->assertStringContainsString( '08:00', $html );
		$this->assertStringContainsString( '17:30', $html );
		// Hidden input carries the exact cookie value (no re-sign).
		$this->assertStringContainsString( 'name="ffc_schedule_exception_token"', $html );
		$this->assertStringContainsString( 'value="' . $token . '"', $html );
	}

	public function test_render_form_uses_baseline_label_when_only_one_end_is_overridden(): void {
		// Token has start=null (operator left start at baseline) but
		// overrides end. The banner text falls back to "baseline" for
		// the missing side instead of an empty gap.
		$token = \FreeFormCertificate\Frontend\ScheduleExceptionSession::create(
			42,
			null,
			'17:30',
			str_repeat( 'a', 64 )
		);
		$_COOKIE['ffc_exception_42'] = $token;

		$html = $this->render_form_with();

		$this->assertStringContainsString( 'data-ffc-notice="schedule-exception"', $html );
		$this->assertStringContainsString( 'baseline', $html );
		$this->assertStringContainsString( '17:30', $html );
	}

	public function test_render_form_rejects_cookie_scoped_to_other_form(): void {
		// Cookie was issued for form 99 but the rendered form is 42 —
		// ScheduleExceptionSession::read_from_cookie rejects on the
		// form_id mismatch, so no banner and no embed.
		$token = \FreeFormCertificate\Frontend\ScheduleExceptionSession::create(
			99,
			'08:00',
			'17:30',
			str_repeat( 'a', 64 )
		);
		$_COOKIE['ffc_exception_42'] = $token;

		$html = $this->render_form_with();

		$this->assertStringNotContainsString( 'data-ffc-notice="schedule-exception"', $html );
		$this->assertStringNotContainsString( 'ffc_schedule_exception_token', $html );
	}

	public function test_render_form_suppresses_banner_when_jti_already_consumed(): void {
		// #Item11 — a token whose jti is in the consumed ledger is a spent
		// exception: even though the cookie is still valid, the render path
		// must not re-show the banner or re-embed the token (this is what
		// makes the message disappear after the submission, on refresh).
		$token                       = \FreeFormCertificate\Frontend\ScheduleExceptionSession::create(
			42,
			'08:00',
			'17:30',
			str_repeat( 'a', 64 )
		);
		$_COOKIE['ffc_exception_42'] = $token;

		// Force the ledger to report ANY consumed-marker lookup as present.
		$this->ledger_consumed = true;

		$html = $this->render_form_with();

		$this->assertStringNotContainsString( 'data-ffc-notice="schedule-exception"', $html );
		$this->assertStringNotContainsString( 'ffc_schedule_exception_token', $html );
	}

	public function test_render_form_clears_the_cookie_after_successful_read(): void {
		// ScheduleExceptionSession::clear() unsets `$_COOKIE[$name]` so
		// a follow-up render-in-the-same-request reflects the
		// consumed state. (The browser-side delete happens via the
		// mocked setcookie expiry, which the cookie-attr assertions
		// live with in ScheduleExceptionSessionTest, not here.)
		$token                       = \FreeFormCertificate\Frontend\ScheduleExceptionSession::create(
			42,
			'08:00',
			'17:30',
			str_repeat( 'a', 64 )
		);
		$_COOKIE['ffc_exception_42'] = $token;

		$this->render_form_with();

		$this->assertArrayNotHasKey( 'ffc_exception_42', $_COOKIE );
	}

	// ==================================================================
	// Visitor pre-flight baseline (#2030)
	// ==================================================================

	/**
	 * The parts of the form's markup the pre-flight work changes, per
	 * variant, compared with tests/fixtures/preflight-markup-baseline.json.
	 *
	 * The baseline is what the coming changes are proven against: each one
	 * may alter only what the issue lists as intended. Regenerate only on
	 * the code being frozen, with FFC_UPDATE_PREFLIGHT_BASELINE=1.
	 */
	public function test_the_form_markup_matches_the_preflight_baseline(): void {
		$variants = array(
			'plain'                   => fn() => $this->render_baseline_form( array(), array() ),
			'date window'             => fn() => $this->render_baseline_form( array( 'datetime_enabled' => '1', 'date_start' => '2027-03-01', 'date_end' => '2027-03-31' ), array() ),
			'GPS'                     => fn() => $this->render_baseline_form( array( 'geo_enabled' => '1', 'geo_gps_enabled' => '1', 'geo_areas' => "-23.55, -46.63, 200" ), array() ),
			'IP only'                 => fn() => $this->render_baseline_form( array( 'geo_enabled' => '1', 'geo_ip_enabled' => '1', 'geo_areas' => "-23.55, -46.63, 200" ), array() ),
			'quiz reset on leave'     => fn() => $this->render_quiz_form( array( 'quiz_enabled' => '1', 'quiz_reset_on_leave' => '1' ) ),
		);

		$records = array();
		foreach ( $variants as $name => $render ) {
			$records[ $name ] = self::preflight_markup( (string) $render() );
		}

		$_GET['ffc_invite'] = '5.7.abc';
		Filters\expectApplied( 'ffc_form_invite' )->andReturn(
			array(
				'booking_id' => 5,
				'user_id'    => 7,
				'name'       => 'Ana Souza',
				'email'      => 'ana@example.org',
				'event'      => 'Workshop',
			)
		);
		$records['invitation'] = self::preflight_markup( $this->render_invite_form( true ) );

		$file = dirname( __DIR__ ) . '/fixtures/preflight-markup-baseline.json';
		if ( '1' === getenv( 'FFC_UPDATE_PREFLIGHT_BASELINE' ) ) {
			file_put_contents( $file, json_encode( $records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writes a test fixture.
		}
		$this->assertFileExists( $file, 'Missing baseline: run with FFC_UPDATE_PREFLIGHT_BASELINE=1 on the code being frozen.' );
		$expected = json_decode( (string) file_get_contents( $file ), true );

		$this->assertCount( count( $variants ) + 1, $records, 'Every variant rendered.' );
		$this->assertSame( self::allowed_differences( $expected ), $records );
	}

	/**
	 * The recorded baseline with the differences #2030 meant applied, and no
	 * other: the comparison fails when one of these is missing and when
	 * anything else changed.
	 *
	 * The fixture stays what PR 0 recorded, so each PR adds its own lines
	 * here and the list reads as the closed list of allowed differences.
	 *
	 * PR 1 (the fix):
	 * - the form posts with `method="post"`;
	 * - every form carries the "JavaScript is off" `<noscript>` notice, before
	 *   any `<noscript>` the captcha prints;
	 * - every form carries the boot watchdog's notice, inert in a `<template>`.
	 *
	 * @param array<string, array<string, mixed>> $baseline Records of the PR 0 baseline.
	 * @return array<string, array<string, mixed>>
	 */
	private static function allowed_differences( array $baseline ): array {
		$noscript = '<div class="ffc-notice ffc-notice-warning" role="status" data-ffc-notice="noscript"><span class="ffc-notice-icon ffc-icon-warning" aria-hidden="true"></span><div class="ffc-notice-body"><strong class="ffc-notice-title">JavaScript is off</strong><p class="ffc-notice-text">This form needs JavaScript, which is turned off in this browser. Turn it on, or open this page in another browser, to get your document.</p></div></div>';

		// #3300 removed the composite mode, so its variant left the list.
		unset( $baseline['ALTCHA with math'] );
		// #3304 removed the math challenge: every form draws the ALTCHA
		// widget and its `<noscript>`, so the ALTCHA-only variant is the
		// plain form and left the list too.
		$altcha_noscript = (string) end( $baseline['ALTCHA only']['noscript'] );
		unset( $baseline['ALTCHA only'] );

		foreach ( $baseline as $name => $record ) {
			$record['form'] = str_replace( '" autocomplete="off"', '" method="post" autocomplete="off"', (string) $record['form'] );
			array_unshift( $record['noscript'], $noscript );

			// `data-ffc-boot-notice` carries no value, and the extractor reads
			// attributes that do; the notice inside it brings `data-ffc-notice`.
			$hooks = array_values( array_unique( array_merge( $record['hooks'], array( 'data-ffc-notice' ) ) ) );
			sort( $hooks );
			$record['hooks'] = $hooks;

			// Both notices come after the system notices above the title.
			$record['notices'] = array_merge( $record['notices'], array( 'noscript', 'boot-failed' ) );

			// #3304: the widget, never the math question.
			$record['noscript'][] = $altcha_noscript;
			$record['captcha']    = array(
				'math'   => false,
				'altcha' => true,
			);

			$baseline[ $name ] = $record;
		}

		// #3304: the plain variant no longer names a captcha mode.
		$renamed = array();
		foreach ( $baseline as $name => $record ) {
			$renamed[ 'plain, math captcha' === $name ? 'plain' : $name ] = $record;
		}
		return $renamed;
	}

	/**
	 * Render a one-field form with a geofence config and plugin settings.
	 *
	 * @param array<string, string> $geofence `_ffc_geofence_config`.
	 * @param array<string, mixed>  $settings `ffc_settings`.
	 * @return string
	 */
	private function render_baseline_form( array $geofence, array $settings ): string {
		$this->reset_rate_limit_cache();
		Functions\when( 'shortcode_atts' )->alias( static fn( $defaults, $atts ) => array_merge( $defaults, $atts ) );
		Functions\when( 'get_post_type' )->justReturn( 'ffc_form' );
		Functions\when( 'get_post' )->justReturn( (object) array( 'post_title' => 'Course certificate' ) );
		Functions\when( 'wp_rand' )->justReturn( 4 );
		Functions\when( 'wp_hash' )->justReturn( 'hash' );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . '?' . http_build_query( $args ) );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.org/wp-admin/' . $path );
		Functions\when( 'get_locale' )->justReturn( 'pt_BR' );
		Functions\when( 'determine_locale' )->justReturn( 'pt_BR' );
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) use ( $settings ) {
				if ( 'ffc_settings' === $key ) {
					return $settings;
				}
				if ( is_string( $key ) && 0 === strpos( $key, 'ffc_sched_exc_used_' ) ) {
					return $default;
				}
				return array();
			}
		);
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) use ( $geofence ) {
				if ( '_ffc_form_fields' === $key ) {
					return array( array( 'type' => 'text', 'name' => 'name', 'label' => 'Full Name', 'required' => true ) );
				}
				if ( '_ffc_geofence_config' === $key ) {
					return $geofence ? $geofence : '';
				}
				if ( '_ffc_form_config' === $key ) {
					return array( 'restrictions' => array() );
				}
				return '';
			}
		);

		return (string) $this->shortcodes->render_form( array( 'id' => 9 ) );
	}

	/**
	 * The part of a rendered form the pre-flight work touches.
	 *
	 * @param string $html Rendered form.
	 * @return array<string, mixed>
	 */
	private static function preflight_markup( string $html ): array {
		// Per-render ids come from a counter that runs across the whole
		// process, so they depend on test order; challenge values change on
		// every call.
		$stable = (string) preg_replace(
			array( '/((?:id|for)="[a-z_-]+[_-])\d+"/', '/value="\d+\.[0-9a-f]{16}\.[0-9a-f]{64}"/', '/challenge="[^"]*"/' ),
			array( '$1N"', 'value="TOKEN"', 'challenge="CHALLENGE"' ),
			$html
		);

		preg_match( '/<div[^>]*class="[^"]*ffc-form-wrapper[^"]*"[^>]*>/', $stable, $wrapper );
		preg_match( '/<form\b[^>]*>/', $stable, $form );
		preg_match_all( '/<noscript>(.*?)<\/noscript>/s', $stable, $noscript );
		preg_match_all( '/\b(data-ffc-[a-z-]+)=/', $stable, $hooks );
		preg_match_all( '/data-ffc-notice="([^"]+)"/', $stable, $notices );
		$hook_names = array_values( array_unique( $hooks[1] ) );
		sort( $hook_names );

		return array(
			'wrapper'  => $wrapper[0] ?? null,
			'form'     => $form[0] ?? null,
			'noscript' => array_map( static fn( $s ) => trim( (string) preg_replace( '/\s+/', ' ', $s ) ), $noscript[1] ),
			'hooks'    => $hook_names,
			'notices'  => $notices[1],
			'captcha'  => array(
				'math'   => str_contains( $stable, 'ffc_captcha_ans' ),
				'altcha' => str_contains( $stable, '<altcha-widget' ),
			),
		);
	}
}
