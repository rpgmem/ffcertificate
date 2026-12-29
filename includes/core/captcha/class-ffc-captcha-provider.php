<?php
/**
 * CaptchaProvider
 *
 * Resolves the captcha strategy for the request. Every render, verify and
 * retry site goes through here, so adding a strategy touches this class and
 * nothing else.
 *
 * The strategy is not a setting since #3300, and ALTCHA is the only one since
 * the math challenge was removed (#3304). The widget refuses to run outside a
 * secure context, so a site that is not one has no challenge to offer: its
 * public forms refuse every submission with {@see insecure_site_message()}.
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
	 * The strategy for this request: ALTCHA, the only one (#3304).
	 *
	 * @return CaptchaProviderInterface
	 */
	public static function resolve(): CaptchaProviderInterface {
		if ( ! isset( self::$instances[ AltchaCaptcha::ID ] ) ) {
			self::$instances[ AltchaCaptcha::ID ] = new AltchaCaptcha();
		}

		return self::$instances[ AltchaCaptcha::ID ];
	}

	/**
	 * Whether the site is a secure context, where the ALTCHA widget runs.
	 *
	 * The request's own scheme or the home URL's: behind a proxy that ends TLS
	 * `is_ssl()` can read false while every visitor is on HTTPS, and the home
	 * URL is what the site tells visitors to use. A home URL on a loopback
	 * address counts too, because browsers treat `http://localhost` and
	 * `http://127.0.0.1` as secure contexts, so the widget runs there and a
	 * development site keeps working forms (#3304). Either answer is the same
	 * on every request of a site, so a form rendered on one request is
	 * judged the same way on the next.
	 *
	 * @return bool
	 */
	public static function secure_site(): bool {
		if ( \is_ssl() ) {
			return true;
		}

		$home = \wp_parse_url( \home_url() );
		if ( ! is_array( $home ) ) {
			return false;
		}

		if ( 'https' === ( $home['scheme'] ?? '' ) ) {
			return true;
		}

		return in_array( strtolower( (string) ( $home['host'] ?? '' ) ), array( 'localhost', '127.0.0.1', '[::1]' ), true );
	}

	/**
	 * What a visitor is told when a public form refuses for want of HTTPS.
	 *
	 * @return string Plain text, not escaped.
	 */
	public static function insecure_site_message(): string {
		return \__( 'This form is unavailable because the site is not served over HTTPS. Please contact the site administrator.', 'ffcertificate' );
	}

	/**
	 * Reset the memoised instances.
	 *
	 * Test seam: the resolver is static, so a test would otherwise keep the
	 * instance, and any state on it, an earlier one resolved.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$instances = array();
	}
}
