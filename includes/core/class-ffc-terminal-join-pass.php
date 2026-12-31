<?php
/**
 * Terminal Join Pass
 *
 * What a valid on-site sign-up code turns into on the page that takes the
 * sign-up (#2968).
 *
 * @package FreeFormCertificate\Core
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A short-lived, site-signed note that a phone read a terminal's code for a
 * target, and which certificate form it signs up on.
 *
 * The terminal's code lives a rotation, which is too short to fill in a
 * form; the site checks it once and hands the phone this pass instead, valid
 * for {@see self::TTL} seconds and only for the terminal, the target and the
 * form it names. The target is the form itself, or an audience booking whose
 * linked form takes the sign-up (#2968). It carries no personal data and
 * grants nothing on its own: the form's own rules still decide the
 * submission.
 *
 * A pass with terminal 0 was issued from an audience booking's projected
 * code (#3358), which no terminal draws; the reader of the pass holds it to
 * the booking's projected path.
 *
 * Format: `<terminal>.<target type>.<target id>.<form id>.<expires>.<signature>`,
 * the signature a hex HMAC-SHA256 over the first five fields, keyed from
 * `wp_salt( 'nonce' )` and {@see self::CONTEXT}, so nothing is stored.
 */
final class TerminalJoinPass {

	/**
	 * The query argument and the form field the pass travels in.
	 */
	public const QUERY_VAR = 'ffc_join_pass';

	/**
	 * Seconds a pass stays valid: time to fill in a form on a phone.
	 */
	public const TTL = 900;

	/**
	 * What the key is derived for, so no other signer's output is a pass.
	 */
	private const CONTEXT = 'ffc-terminal-join-pass-v2';

	/**
	 * A pass for a terminal, a target and the form the sign-up is made on.
	 *
	 * @param int    $terminal_id Terminal id; 0 for an audience booking's projected code.
	 * @param string $target_type Target type, such as `certificate_form`.
	 * @param int    $target_id   Target id.
	 * @param int    $form_id     The certificate form that takes the sign-up.
	 * @param int    $now         Unix time.
	 * @return string
	 */
	public static function issue( int $terminal_id, string $target_type, int $target_id, int $form_id, int $now ): string {
		$body = $terminal_id . '.' . $target_type . '.' . $target_id . '.' . $form_id . '.' . ( $now + self::TTL );
		return $body . '.' . self::sign( $body );
	}

	/**
	 * What a pass names, when it is authentic, unexpired and for the form
	 * asked about; null otherwise.
	 *
	 * @param string $pass    The pass.
	 * @param int    $form_id The form the page or the submission is for.
	 * @param int    $now     Unix time.
	 * @return array{terminal_id: int, target_type: string, target_id: int}|null
	 */
	public static function read( string $pass, int $form_id, int $now ): ?array {
		$parts = self::parts( $pass, $now );
		if ( null === $parts || (int) $parts[4] !== $form_id ) {
			return null;
		}
		return array(
			'terminal_id' => (int) $parts[1],
			'target_type' => $parts[2],
			'target_id'   => (int) $parts[3],
		);
	}

	/**
	 * The form an authentic, unexpired pass is for, or 0 (#3005): what the
	 * Event Sign-up page reads to know which form to draw.
	 *
	 * @param string $pass The pass.
	 * @param int    $now  Unix time.
	 * @return int
	 */
	public static function form_of( string $pass, int $now ): int {
		$parts = self::parts( $pass, $now );
		return null === $parts ? 0 : (int) $parts[4];
	}

	/**
	 * The fields of an authentic, unexpired pass, or null.
	 *
	 * @param string $pass The pass.
	 * @param int    $now  Unix time.
	 * @return array<int, string>|null
	 */
	private static function parts( string $pass, int $now ): ?array {
		if ( 1 !== preg_match( '/^(0|[1-9]\d{0,9})\.([a-z_]{1,40})\.([1-9]\d{0,9})\.([1-9]\d{0,9})\.(\d{1,12})\.([0-9a-f]{64})$/', $pass, $parts ) ) {
			return null;
		}
		$body = $parts[1] . '.' . $parts[2] . '.' . $parts[3] . '.' . $parts[4] . '.' . $parts[5];
		if ( ! hash_equals( self::sign( $body ), $parts[6] ) || (int) $parts[5] <= $now ) {
			return null;
		}
		return $parts;
	}

	/**
	 * The signature of a body.
	 *
	 * @param string $body The five fields.
	 * @return string Lowercase hex.
	 */
	private static function sign( string $body ): string {
		return hash_hmac( 'sha256', $body, hash_hmac( 'sha256', self::CONTEXT, \wp_salt( 'nonce' ) ) );
	}
}
