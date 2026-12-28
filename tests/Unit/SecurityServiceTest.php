<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\Captcha\CaptchaProvider;
use FreeFormCertificate\Core\Honeypot;
use FreeFormCertificate\Core\SecurityService;
use FreeFormCertificate\Tests\Support\ActivityLogBuffer;
use FreeFormCertificate\Tests\Support\CaptchaProof;
use FreeFormCertificate\Tests\Support\CaptchaScheme;
use FreeFormCertificate\Tests\Support\FakeCredentials;
use FreeFormCertificate\Tests\Support\HoneypotStamp;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * Tests for SecurityService: the gate that composes the honeypot with the
 * captcha strategy, the security-fields markup, and the fresh challenge an
 * error answer carries.
 *
 * The strategy's own verification (signature, expiry, single use, context
 * binding) is ALTCHA's and is covered in `AltchaCaptchaTest`; what is pinned
 * here is the composition: the order of the checks, what a failure announces,
 * and that a site without HTTPS refuses every form (#3304).
 *
 * @covers \FreeFormCertificate\Core\SecurityService
 */
class SecurityServiceTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * In-memory stand-in for the transient store, the challenge ledger.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = array();

	/** @var list<string> Hooks fired through do_action(). */
	private array $fired = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		CaptchaScheme::secure();
		CaptchaScheme::widget();

		// The work factor at its floor, so each test solves quickly.
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'ffc_settings' === $key ? array( 'captcha_altcha_complexity' => 10000 ) : $default
		);
		Functions\when( 'wp_salt' )->justReturn( FakeCredentials::WP_SALT );

		$this->transients = array();
		Functions\when( 'get_transient' )->alias( fn( string $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $key, $value ): bool {
				$this->transients[ $key ] = $value;
				return true;
			}
		);

		$this->fired = array();
		Functions\when( 'do_action' )->alias(
			function ( $hook ) {
				$this->fired[] = $hook;
			}
		);

		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_html_e' )->echoArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A request body with the honeypot stamp and the given proof fields.
	 *
	 * @param array<string, string> $proof Proof fields.
	 * @return array<string, string>
	 */
	private function body( array $proof ): array {
		return array( 'ffc_hp_ts' => HoneypotStamp::value() ) + $proof;
	}

	// ==================================================================
	// The gate
	// ==================================================================

	public function test_a_solved_challenge_passes_once(): void {
		$data = $this->body( CaptchaProof::solved( 'verify' ) );

		$this->assertTrue( SecurityService::validate_security_fields( $data, 'verify' ) );
		$this->assertIsString( SecurityService::validate_security_fields( $data, 'verify' ), 'The gate spends the challenge.' );
	}

	public function test_peek_checks_without_spending(): void {
		$data = $this->body( CaptchaProof::solved( 'public_csv' ) );

		$this->assertTrue( SecurityService::peek_security_fields( $data, 'public_csv' ) );
		$this->assertTrue( SecurityService::validate_security_fields( $data, 'public_csv' ), 'A peek leaves the challenge for the action.' );
		$this->assertIsString( SecurityService::peek_security_fields( $data, 'public_csv' ), 'A spent challenge is refused by a peek too.' );
	}

	public function test_the_gate_checks_the_context_it_is_given(): void {
		$data = $this->body( CaptchaProof::solved( 'verify' ) );

		$this->assertIsString( SecurityService::peek_security_fields( $data, 'public_csv' ) );
		$this->assertTrue( SecurityService::validate_security_fields( $data, 'verify' ) );
	}

	public function test_a_filled_honeypot_is_refused_before_the_challenge_is_read(): void {
		$data = array( Honeypot::TRAP_FIELD => 'bot' ) + $this->body( CaptchaProof::solved( 'verify' ) );

		$this->assertSame( Honeypot::refusal(), SecurityService::validate_security_fields( $data, 'verify' ) );
		$this->assertSame( array(), $this->fired, 'A honeypot refusal is not a captcha failure.' );
		unset( $data[ Honeypot::TRAP_FIELD ] );
		$this->assertTrue( SecurityService::validate_security_fields( $data, 'verify' ), 'The challenge was left unspent.' );
	}

	public function test_a_missing_proof_is_refused(): void {
		$this->assertSame(
			'Error: Please complete the verification.',
			SecurityService::validate_security_fields( $this->body( array() ), 'verify' )
		);
	}

	public function test_a_wrong_proof_is_refused_and_announced(): void {
		$result = SecurityService::validate_security_fields( $this->body( CaptchaProof::wrong( 'verify' ) ), 'verify' );

		$this->assertSame( 'Error: Verification failed. Please try again.', $result );
		$this->assertContains( 'ffc_captcha_failed', $this->fired );
	}

	/**
	 * A failed captcha is a secondary activity-log entry naming the surface,
	 * never the answer (#2340).
	 */
	public function test_a_failed_gate_writes_a_captcha_failed_entry(): void {
		ActivityLogBuffer::reset();
		ActivityLogBuffer::stub_functions();
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'ffc_settings' === $key
				? ActivityLogBuffer::ENABLED_SETTINGS + array( 'captcha_altcha_complexity' => 10000 )
				: $default
		);

		SecurityService::validate_security_fields( $this->body( CaptchaProof::wrong( 'verify' ) ), 'verify' );

		$entries = ActivityLogBuffer::contexts();
		ActivityLogBuffer::reset();
		$this->assertSame(
			array(
				array(
					'action'  => 'captcha_failed',
					'level'   => 'warning',
					'context' => array( 'context' => 'verify' ),
				),
			),
			$entries
		);
	}

	// ==================================================================
	// A site without HTTPS (#3304)
	// ==================================================================

	public function test_a_site_without_https_refuses_every_submission(): void {
		$data = $this->body( CaptchaProof::solved( 'verify' ) );
		CaptchaScheme::insecure();

		$this->assertSame( CaptchaProvider::insecure_site_message(), SecurityService::validate_security_fields( $data, 'verify' ) );
		$this->assertSame( CaptchaProvider::insecure_site_message(), SecurityService::peek_security_fields( $data, 'verify' ) );
		$this->assertSame( array(), $this->fired, 'Refusing for want of HTTPS is not a captcha failure.' );
	}

	public function test_the_honeypot_still_answers_first_on_a_site_without_https(): void {
		CaptchaScheme::insecure();
		$data = array( Honeypot::TRAP_FIELD => 'bot' ) + $this->body( array() );

		$this->assertSame( Honeypot::refusal(), SecurityService::validate_security_fields( $data, 'verify' ) );
	}

	public function test_a_site_without_https_draws_the_message_instead_of_the_widget(): void {
		CaptchaScheme::insecure();

		$html = SecurityService::render_security_fields( 'verify' );

		$this->assertStringContainsString( 'class="ffc-captcha-unavailable"', $html );
		$this->assertStringContainsString( CaptchaProvider::insecure_site_message(), $html );
		$this->assertStringNotContainsString( '<altcha-widget', $html );
		$this->assertStringContainsString( 'data-ffc-captcha-context="verify"', $html, 'The honeypot block is still drawn.' );
	}

	public function test_a_secure_site_draws_the_widget(): void {
		$html = SecurityService::render_security_fields( 'booking' );

		$this->assertStringContainsString( '<altcha-widget', $html );
		$this->assertStringContainsString( 'context=booking', $html );
		$this->assertStringNotContainsString( 'ffc-captcha-unavailable', $html );
	}

	// ==================================================================
	// with_fresh_challenge
	// ==================================================================

	public function test_with_fresh_challenge_names_the_strategy(): void {
		$payload = SecurityService::with_fresh_challenge( array( 'message' => 'rate limited' ), 'booking' );

		$this->assertSame( 'rate limited', $payload['message'] );
		$this->assertTrue( $payload['refresh_captcha'] );
		$this->assertSame( 'altcha', $payload['provider'] );
	}

	public function test_with_fresh_challenge_leaves_an_existing_one_alone(): void {
		$given = array(
			'message'         => 'bad captcha',
			'refresh_captcha' => true,
			'provider'        => 'already-there',
		);

		$this->assertSame( $given, SecurityService::with_fresh_challenge( $given, '' ) );
	}
}
