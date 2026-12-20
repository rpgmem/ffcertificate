<?php
/**
 * CaptchaProvider
 *
 * Resolves the captcha strategy for the request. Every render, verify and
 * retry site goes through here, so adding a strategy touches this class and
 * nothing else.
 *
 * The strategy is not a setting since #3300: a site served over HTTPS runs
 * ALTCHA, and one that is not keeps the math challenge until it is removed.
 * The widget refuses to run outside a secure context, so that is the one
 * condition that decides; a stored `captcha_provider` from before is ignored.
 *
 * @package FreeFormCertificate\Core\Captcha
 * @since 6.23.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core\Captcha;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Captcha strategy resolver.
 */
class CaptchaProvider {

	/**
	 * Memoised instance, keyed by provider id.
	 *
	 * @var array<string, CaptchaProviderInterface>
	 */
	private static array $instances = array();

	/**
	 * The strategy for this request: ALTCHA on a secure site, math otherwise.
	 *
	 * On a secure site a math proof is therefore refused, because only the
	 * ALTCHA strategy verifies (#3300).
	 *
	 * @return CaptchaProviderInterface
	 */
	public static function resolve(): CaptchaProviderInterface {
		return self::make( self::secure_site() ? AltchaCaptcha::ID : MathCaptcha::ID );
	}

	/**
	 * Whether the site is served over HTTPS.
	 *
	 * The request's own scheme or the home URL's: behind a proxy that ends TLS
	 * `is_ssl()` can read false while every visitor is on HTTPS, and the home
	 * URL is what the site tells visitors to use. Either answer is the same on
	 * every request of a site, so a challenge rendered on one request is
	 * verified by the same strategy on the next.
	 *
	 * @return bool
	 */
	public static function secure_site(): bool {
		return \is_ssl() || 'https' === \wp_parse_url( \home_url(), PHP_URL_SCHEME );
	}

	/**
	 * Reset the memoised instances.
	 *
	 * Test seam: the resolver is static, so a test that changes the scheme
	 * would otherwise keep the strategy resolved by an earlier one.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$instances = array();
	}

	/**
	 * Build (or return) the strategy for an id.
	 *
	 * @param string $id Known provider id.
	 * @return CaptchaProviderInterface
	 */
	private static function make( string $id ): CaptchaProviderInterface {
		if ( ! isset( self::$instances[ $id ] ) ) {
			self::$instances[ $id ] = AltchaCaptcha::ID === $id ? new AltchaCaptcha() : new MathCaptcha();
		}

		return self::$instances[ $id ];
	}
}
