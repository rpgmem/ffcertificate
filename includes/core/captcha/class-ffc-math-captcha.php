<?php
/**
 * MathCaptcha
 *
 * The arithmetic challenge the plugin has always shipped, behind the provider
 * contract. Generation and verification still live in
 * {@see \FreeFormCertificate\Core\SecurityService} — this is the strategy
 * wrapper, not a reimplementation.
 *
 * Deprecated (#3300): it answers only on a site not served over HTTPS, where
 * the ALTCHA widget refuses to run, and it is removed in the release below.
 * After that, a site without HTTPS has no challenge its public forms accept.
 *
 * @removal 7.9.0 -- the math challenge goes; public forms then need HTTPS.
 *
 * @package FreeFormCertificate\Core\Captcha
 * @since 6.23.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core\Captcha;

use FreeFormCertificate\Core\SecurityService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Arithmetic captcha strategy.
 */
class MathCaptcha implements CaptchaProviderInterface {

	/**
	 * Provider id.
	 *
	 * @var string
	 */
	public const ID = 'math';

	/**
	 * The release that removes this strategy, for the notices that name it.
	 *
	 * The `@removal` marker on the class is what fails the build; this is
	 * only the text the administrator reads, and moves with it.
	 *
	 * @var string
	 */
	public const REMOVAL_VERSION = '7.9.0';

	/**
	 * What an administrator of a site without HTTPS is told (#3300).
	 *
	 * @return string Plain text, not escaped.
	 */
	public static function removal_notice(): string {
		return sprintf(
			/* translators: %s: plugin version that removes the math challenge */
			__( 'This site is not served over HTTPS, so its public forms are guarded by the math question, which a script that does arithmetic gets through. The math question is removed in version %s; from then on the public forms need HTTPS and refuse every submission without it. Serve the site over HTTPS to switch to ALTCHA now.', 'ffcertificate' ),
			self::REMOVAL_VERSION
		);
	}

	/**
	 * Renders served so far in this request.
	 *
	 * Ids have to be unique per page and the renderer has no form context, so
	 * the instance number comes from here. It is only ever used to build the
	 * `<label for>` pair — no script looks these ids up, they all match by
	 * `name` — so its value carries no meaning beyond being distinct.
	 *
	 * @var int
	 */
	private static int $instances = 0;

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $context What the challenge is issued for.
	 * @return string Escaped HTML.
	 */
	public function render_fields( string $context = '' ): string {
		$challenge = SecurityService::generate_simple_captcha( $context );

		++self::$instances;

		$ffc_captcha_label   = (string) $challenge['label'];
		$ffc_captcha_token   = (string) $challenge['hash'];
		$ffc_captcha_ans_id  = 'ffc_captcha_ans_' . self::$instances;
		$ffc_captcha_hash_id = 'ffc_captcha_hash_' . self::$instances;

		ob_start();
		include FFC_PLUGIN_DIR . 'templates/captcha/math-fields.php';
		$html = ob_get_clean();

		return false === $html ? '' : $html;
	}

	/**
	 * Reset the per-request instance counter.
	 *
	 * Test seam: the counter is static, so ids would keep climbing across
	 * test methods and assertions on a specific id would depend on run order.
	 *
	 * @return void
	 */
	public static function reset_instances(): void {
		self::$instances = 0;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $request Request data.
	 * @param string               $context Context the caller expects.
	 * @return true|string
	 */
	public function verify( array $request, string $context = '' ) {
		return $this->check( $request, $context, true );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $request Request data.
	 * @param string               $context Context the caller expects.
	 * @return true|string
	 */
	public function peek( array $request, string $context = '' ) {
		return $this->check( $request, $context, false );
	}

	/**
	 * Shared body of {@see verify()} and {@see peek()}.
	 *
	 * @param array<string, mixed> $request Request data.
	 * @param string               $context Context the caller expects.
	 * @param bool                 $consume Whether to spend the challenge.
	 * @return true|string
	 */
	private function check( array $request, string $context, bool $consume ) {
		if ( ! isset( $request['ffc_captcha_ans'] ) || ! isset( $request['ffc_captcha_hash'] ) ) {
			return \__( 'Error: Please answer the security question.', 'ffcertificate' );
		}

		$answer = (string) $request['ffc_captcha_ans'];
		$token  = (string) $request['ffc_captcha_hash'];

		$ok = $consume
			? SecurityService::verify_simple_captcha( $answer, $token, $context )
			: SecurityService::peek_simple_captcha( $answer, $token, $context );

		if ( ! $ok ) {
			if ( SecurityService::simple_captcha_expired( $token ) ) {
				return \__( 'The security question expired. Please answer the new one.', 'ffcertificate' );
			}
			return \__( 'Error: The math answer is incorrect.', 'ffcertificate' );
		}

		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * The `new_label` / `new_hash` keys are the shape the frontend has read
	 * since long before this contract existed; `provider` is additive, so a
	 * client that only knows the old keys keeps working.
	 *
	 * @param string $context What the challenge is issued for.
	 * @return array<string, mixed>
	 */
	public function challenge_payload( string $context = '' ): array {
		$challenge = SecurityService::generate_simple_captcha( $context );

		return array(
			'provider'  => self::ID,
			'new_label' => $challenge['label'],
			'new_hash'  => $challenge['hash'],
		);
	}
}
