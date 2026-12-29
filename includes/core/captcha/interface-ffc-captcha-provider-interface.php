<?php
/**
 * CaptchaProviderInterface
 *
 * The contract every captcha strategy implements. ALTCHA is the only one
 * since the math challenge was removed (#3304); the contract stays because
 * every render, verify, retry and cached-page refresh site is written
 * against it, and the verify/peek split is the contract's, not ALTCHA's.
 *
 * Scope is the captcha only. The honeypot is provider-independent and stays
 * in {@see \FreeFormCertificate\Core\SecurityService}, which composes the two.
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
 * A captcha strategy.
 */
interface CaptchaProviderInterface {

	/**
	 * Stable identifier of the strategy.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Render this provider's form fields.
	 *
	 * The honeypot and its container are rendered by the caller, so this
	 * returns only the challenge itself.
	 *
	 * @param string $context What the challenge is issued for ({@see CaptchaContext}).
	 * @return string Escaped HTML.
	 */
	public function render_fields( string $context = '' ): string;

	/**
	 * Verify the challenge in a request payload.
	 *
	 * A proof issued for another context is refused (#2339).
	 *
	 * @param array<string, mixed> $request Request data (typically `$_POST`).
	 * @param string               $context Context the caller expects, never read from the request.
	 * @return true|string True when valid, else a translated error message.
	 */
	public function verify( array $request, string $context = '' );

	/**
	 * Check the challenge in a request payload without spending it.
	 *
	 * Every strategy worth having is single-use — a proof-of-work solution is
	 * replayable until the server records it —
	 * so a flow that validates on one request and acts on a later one needs
	 * this everywhere, not just for one provider. The public CSV download is
	 * that flow: its info screen checks, its download consumes.
	 *
	 * Implementations must reject an already-spent challenge here too;
	 * otherwise the rejection merely moves to the next request.
	 *
	 * @since 6.23.0
	 * @param array<string, mixed> $request Request data (typically `$_POST`).
	 * @param string               $context Context the caller expects, never read from the request.
	 * @return true|string True when valid, else a translated error message.
	 */
	public function peek( array $request, string $context = '' );

	/**
	 * A freshly issued challenge, shaped for a JSON response.
	 *
	 * Consumed by the retry path (a redeemed challenge is spent, so any
	 * rejection has to hand the client a new one) and by the cached-page
	 * fragment refresh.
	 *
	 * @param string $context What the challenge is issued for.
	 * @return array<string, mixed>
	 */
	public function challenge_payload( string $context = '' ): array;
}
