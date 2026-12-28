<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\Captcha\AltchaCaptcha;
use FreeFormCertificate\Core\Captcha\CaptchaProvider;
use FreeFormCertificate\Core\Captcha\CaptchaProviderInterface;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the captcha resolver (#1053, #3300, #3304): ALTCHA is the only
 * strategy, and whether the site is a secure context decides whether a
 * public form can offer it at all.
 *
 * The gate and the markup that read `secure_site()` are pinned in
 * `SecurityServiceTest`.
 *
 * @covers \FreeFormCertificate\Core\Captcha\CaptchaProvider
 */
class CaptchaProviderTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var array<string, mixed> Value `ffc_settings` resolves to. */
	private array $settings = array();

	/** @var bool What `is_ssl()` answers. */
	private bool $ssl = false;

	/** @var string What `home_url()` answers. */
	private string $home = '';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		// pcov does not attribute coverage to a class first autoloaded during
		// a test method.
		class_exists( '\FreeFormCertificate\Core\Captcha\CaptchaProvider' );

		CaptchaProvider::reset();

		$this->settings = array();
		$this->ssl      = false;
		$this->home     = 'http://example.test';

		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->alias(
			fn( string $key, $default = false ) => 'ffc_settings' === $key ? $this->settings : $default
		);
		Functions\when( 'is_ssl' )->alias( fn(): bool => $this->ssl );
		Functions\when( 'home_url' )->alias( fn(): string => $this->home );
		Functions\when( 'wp_parse_url' )->alias( static fn( $url, $part = -1 ) => parse_url( $url, $part ) );
	}

	protected function tearDown(): void {
		CaptchaProvider::reset();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_resolve_returns_altcha(): void {
		$provider = CaptchaProvider::resolve();

		$this->assertInstanceOf( CaptchaProviderInterface::class, $provider );
		$this->assertSame( AltchaCaptcha::ID, $provider->id() );
	}

	public function test_resolve_returns_altcha_on_a_site_without_https_too(): void {
		// The gate refuses before the strategy is asked; the strategy itself
		// does not change with the scheme any more (#3304).
		$this->assertFalse( CaptchaProvider::secure_site() );
		$this->assertSame( AltchaCaptcha::ID, CaptchaProvider::resolve()->id() );
	}

	public function test_resolve_ignores_a_stored_mode(): void {
		// The mode was a setting until #3300; a stored `math` is dead data.
		$this->settings = array( 'captcha_provider' => 'math' );

		$this->assertSame( AltchaCaptcha::ID, CaptchaProvider::resolve()->id() );
	}

	public function test_resolve_memoises_the_instance(): void {
		$this->assertSame( CaptchaProvider::resolve(), CaptchaProvider::resolve() );
	}

	public function test_reset_clears_the_memoised_instance(): void {
		$first = CaptchaProvider::resolve();
		CaptchaProvider::reset();

		$this->assertNotSame( $first, CaptchaProvider::resolve() );
	}

	public function test_a_request_over_https_is_secure(): void {
		$this->ssl = true;

		$this->assertTrue( CaptchaProvider::secure_site() );
	}

	public function test_an_https_home_url_is_secure(): void {
		// Behind a proxy that ends TLS `is_ssl()` reads false while every
		// visitor is on HTTPS; the home URL decides then (#3300).
		$this->home = 'https://example.test/site';

		$this->assertTrue( CaptchaProvider::secure_site() );
	}

	/**
	 * Browsers treat a loopback origin as a secure context, so the widget
	 * runs there and a development copy keeps working forms (#3304).
	 *
	 * @dataProvider loopback_homes
	 */
	public function test_a_loopback_home_url_is_secure( string $home ): void {
		$this->home = $home;

		$this->assertTrue( CaptchaProvider::secure_site() );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function loopback_homes(): array {
		return array(
			'localhost'          => array( 'http://localhost' ),
			'localhost, a port'  => array( 'http://localhost:8080/wp' ),
			'localhost, capital' => array( 'http://LocalHost' ),
			'IPv4 loopback'      => array( 'http://127.0.0.1:8890' ),
			'IPv6 loopback'      => array( 'http://[::1]:8080' ),
		);
	}

	/**
	 * A name that only looks local is not: a browser trusts the loopback
	 * address and `localhost`, never a host that merely contains them.
	 *
	 * @dataProvider insecure_homes
	 */
	public function test_a_plain_http_home_url_is_not_secure( string $home ): void {
		$this->home = $home;

		$this->assertFalse( CaptchaProvider::secure_site() );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function insecure_homes(): array {
		return array(
			'a public host'           => array( 'http://example.test' ),
			'a host ending localhost' => array( 'http://notlocalhost' ),
			'localhost as subdomain'  => array( 'http://localhost.example.test' ),
			'a LAN address'           => array( 'http://192.168.0.10' ),
			'no URL'                  => array( '' ),
		);
	}

	public function test_the_insecure_site_message_names_https(): void {
		$this->assertStringContainsString( 'HTTPS', CaptchaProvider::insecure_site_message() );
	}
}
