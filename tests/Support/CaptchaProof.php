<?php
/**
 * A solved, or deliberately wrong, ALTCHA proof for tests that drive a
 * public form through its security gate (#3304).
 *
 * Since the math challenge was removed the only proof a form accepts is the
 * widget's, so a handler test that used to answer an arithmetic question
 * solves a real challenge instead, issued for the context the handler
 * verifies against. Solving goes through `AltchaSolver`, the widget's own
 * derivation, so the tests stay honest about the wire format.
 *
 * The site must be secure for the gate to read a proof at all: call
 * `CaptchaScheme::secure()` in `setUp()`.
 *
 * @package FreeFormCertificate\Tests\Support
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Support;

use FreeFormCertificate\Core\Captcha\AltchaCaptcha;
use FreeFormCertificate\Core\Captcha\CaptchaSettings;

/**
 * Builds the `altcha` field a solved or a wrong widget would post.
 */
final class CaptchaProof {

	/**
	 * The fields a widget that solved a challenge for `$context` posts.
	 *
	 * @param string $context What the challenge is issued for.
	 * @return array<string, string>
	 */
	public static function solved( string $context ): array {
		$challenge = AltchaCaptcha::create_challenge( $context );
		$counter   = AltchaSolver::counter_of( $challenge, CaptchaSettings::complexity() );
		if ( null === $counter ) {
			throw new \RuntimeException( 'No counter up to the work factor solves the challenge.' );
		}

		return array( AltchaCaptcha::FIELD => AltchaSolver::payload( $challenge, $counter ) );
	}

	/**
	 * The fields of a proof for `$context` whose solution is wrong: the
	 * counter after the right one, with the key it derives, which does not
	 * start with the published prefix.
	 *
	 * @param string $context What the challenge is issued for.
	 * @return array<string, string>
	 */
	public static function wrong( string $context ): array {
		$challenge = AltchaCaptcha::create_challenge( $context );
		$counter   = (int) AltchaSolver::counter_of( $challenge, CaptchaSettings::complexity() );

		return array( AltchaCaptcha::FIELD => AltchaSolver::payload( $challenge, $counter + 1 ) );
	}
}
