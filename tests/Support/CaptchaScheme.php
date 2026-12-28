<?php
/**
 * The site's scheme, for tests that reach the captcha (#3300).
 *
 * A site that is not served over HTTPS has no challenge to offer since the
 * math question was removed (#3304), so its public forms refuse every
 * submission; every test that renders, verifies or refreshes a challenge
 * chooses the scheme rather than inheriting whatever an earlier
 * test stubbed (`.claude/rules/tests.md`). Call it from `setUp()` after
 * `Monkey\setUp()`; a test that needs a different home URL stubs
 * `home_url` again afterwards, and the later stub wins.
 *
 * @package FreeFormCertificate\Tests\Support
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Support;

use Brain\Monkey\Functions;
use FreeFormCertificate\Core\Captcha\CaptchaProvider;

/**
 * Stubs the two readings `CaptchaProvider::secure_site()` takes.
 */
final class CaptchaScheme {

	/**
	 * A site without HTTPS: the forms refuse, with no challenge to offer.
	 *
	 * @return void
	 */
	public static function insecure(): void {
		self::stub( false, 'http://example.test' );
	}

	/**
	 * A site served over HTTPS: ALTCHA.
	 *
	 * @return void
	 */
	public static function secure(): void {
		self::stub( true, 'https://example.test' );
	}

	/**
	 * Stub what drawing the ALTCHA widget calls, for a test that renders the
	 * security fields on a secure site (#3304). Call it after `secure()`; a
	 * test's own later stub of any of these wins.
	 *
	 * @return void
	 */
	public static function widget(): void {
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . '?' . http_build_query( (array) $args ) );
		Functions\when( 'admin_url' )->alias( static fn( $p = '' ) => 'https://example.test/wp-admin/' . $p );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		Functions\when( 'esc_url' )->returnArg();
	}

	/**
	 * Stub the readings and forget any strategy resolved under another scheme.
	 *
	 * @param bool   $ssl  What `is_ssl()` answers.
	 * @param string $home What `home_url()` answers.
	 * @return void
	 */
	private static function stub( bool $ssl, string $home ): void {
		Functions\when( 'is_ssl' )->justReturn( $ssl );
		Functions\when( 'home_url' )->justReturn( $home );
		Functions\when( 'wp_parse_url' )->alias( static fn( $url, $part = -1 ) => parse_url( (string) $url, $part ) );
		CaptchaProvider::reset();
	}
}
