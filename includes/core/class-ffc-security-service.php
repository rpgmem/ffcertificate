<?php
/**
 * SecurityService
 *
 * The security gate of the public forms: the honeypot, then the captcha
 * strategy's verification, and the markup that carries both.
 *
 * Extracted from Utils.php (Sprint 31) for single-responsibility compliance.
 *
 * @package FreeFormCertificate\Core
 * @since 5.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Service class for security operations.
 */
class SecurityService {

	/**
	 * Validate security fields (honeypot + captcha)
	 *
	 * @since 2.10.0
	 * @param array<string, mixed> $data    Form data containing security fields.
	 * @param string               $context What the request acts on ({@see Captcha\CaptchaContext}), never read from `$data`.
	 * @return bool|string True if valid, error message string if invalid
	 */
	public static function validate_security_fields( array $data, string $context ) {
		return self::run_security_gate( $data, $context, true );
	}

	/**
	 * Run the security gate without spending the challenge.
	 *
	 * For the first leg of a multi-request flow: it answers "would this pass?"
	 * so the visitor is told about a wrong answer immediately, while leaving
	 * the challenge for the request that actually performs the action. Use
	 * {@see validate_security_fields()} everywhere else — a single-request
	 * surface that only peeks never spends the challenge at all, which is the
	 * replay hole this gate exists to close.
	 *
	 * @since 6.23.0
	 * @param array<string, mixed> $data    Form data containing security fields.
	 * @param string               $context What the request acts on, never read from `$data`.
	 * @return bool|string True if valid, error message string if invalid.
	 */
	public static function peek_security_fields( array $data, string $context ) {
		return self::run_security_gate( $data, $context, false );
	}

	/**
	 * Shared body of the two security gates.
	 *
	 * @param array<string, mixed> $data    Form data containing security fields.
	 * @param string               $context What the request acts on.
	 * @param bool                 $consume Whether to spend the challenge.
	 * @return bool|string True if valid, error message string if invalid.
	 */
	private static function run_security_gate( array $data, string $context, bool $consume ) {
		// Honeypot: the trap field and the render-time stamp (#2339). Its
		// refusal never says which of the two fired.
		$honeypot = Honeypot::check( $data );
		if ( true !== $honeypot ) {
			return $honeypot;
		}

		// Without a secure context the ALTCHA widget cannot run, and since the
		// math challenge was removed (#3304) there is nothing else to verify,
		// so the form refuses before reading a proof it could never have.
		if ( ! Captcha\CaptchaProvider::secure_site() ) {
			return Captcha\CaptchaProvider::insecure_site_message();
		}

		// The captcha half belongs to the strategy; the honeypot above is
		// provider-independent, which is why it stays here.
		$provider = Captcha\CaptchaProvider::resolve();
		$result   = $consume ? $provider->verify( $data, $context ) : $provider->peek( $data, $context );

		if ( true !== $result ) {
			/**
			 * Fires when a submitted captcha does not verify (#2339), so the
			 * failed attempt counts against the caller's address the way a
			 * submission does.
			 *
			 * @since 6.44.0
			 * @param array<string, mixed> $data Form data the challenge came with.
			 */
			do_action( 'ffc_captcha_failed', $data );

			// Off by default, under its own activity-log item (#2340). The
			// context names the surface the proof was for, never the answer.
			ActivityLog::log( 'captcha_failed', ActivityLog::LEVEL_WARNING, array( 'context' => $context ) );
		}

		return $result;
	}

	/**
	 * Render the security fields: honeypot plus the active challenge.
	 *
	 * The canonical source of that block. It used to exist twice — once here
	 * (via `Shortcodes`) and once inline in the self-scheduling booking form —
	 * and the copies had already drifted apart.
	 *
	 * The context travels on the container as `data-ffc-captcha-context`, so
	 * the cached-page refresh can ask for a challenge bound to the same thing.
	 *
	 * @param string $context What the challenge is issued for ({@see Captcha\CaptchaContext}).
	 * @return string Escaped HTML.
	 */
	public static function render_security_fields( string $context ): string {
		$ffc_captcha_context = $context;
		$ffc_captcha_fields  = Captcha\CaptchaProvider::secure_site()
			? Captcha\CaptchaProvider::resolve()->render_fields( $context )
			: self::render_unavailable();

		ob_start();
		include FFC_PLUGIN_DIR . 'templates/security-fields.php';
		$html = ob_get_clean();

		return false === $html ? '' : $html;
	}

	/**
	 * The block a form shows instead of a challenge on a site that is not a
	 * secure context (#3304).
	 *
	 * @return string Escaped HTML.
	 */
	private static function render_unavailable(): string {
		ob_start();
		include FFC_PLUGIN_DIR . 'templates/captcha/unavailable-fields.php';
		$html = ob_get_clean();

		return false === $html ? '' : $html;
	}

	/**
	 * Attach a freshly issued challenge to an error payload.
	 *
	 * Since 6.23.0 a redeemed challenge is spent, so any rejection raised
	 * *after* the security-fields gate leaves the client holding a token that
	 * will never verify again. Without a replacement the visitor's next
	 * attempt fails on the captcha rather than on whatever actually rejected
	 * them — a wrong and unactionable message. Every error response on a
	 * surface that gates on the captcha therefore routes through here.
	 *
	 * A payload that already carries a challenge (the security-fields gate
	 * mints its own) is returned untouched.
	 *
	 * @param array<string, mixed> $payload Error payload for wp_send_json_error().
	 * @param string               $context What the replacement is issued for: the surface that rejected.
	 * @return array<string, mixed> Payload with a usable challenge attached.
	 */
	public static function with_fresh_challenge( array $payload, string $context ): array {
		if ( ! empty( $payload['refresh_captcha'] ) ) {
			return $payload;
		}

		$payload['refresh_captcha'] = true;

		return array_merge( $payload, Captcha\CaptchaProvider::resolve()->challenge_payload( $context ) );
	}
}
