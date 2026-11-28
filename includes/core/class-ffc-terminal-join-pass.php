<?php
/**
 * Terminal Join Pass
 *
 * What a valid on-site sign-up code turns into on the page that takes the
 * sign-up (#2968).
 *
 * @package FreeFormCertificate\Core
 * @since 6.50.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A short-lived, site-signed note that a phone read a terminal's code for a
 * target.
 *
 * The terminal's code lives a rotation, which is too short to fill in a
 * form; the site checks it once and hands the phone this pass instead, valid
 * for {@see self::TTL} seconds and only for the terminal and the target it
 * names. It carries no personal data and grants nothing on its own: the
 * target's own rules still decide the submission.
 *
 * Format: `<terminal>.<target type>.<target id>.<expires>.<signature>`, the
 * signature a hex HMAC-SHA256 over the first four fields, keyed from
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
	private const CONTEXT = 'ffc-terminal-join-pass-v1';

	/**
	 * A pass for a terminal and a target.
	 *
	 * @param int    $terminal_id Terminal id.
	 * @param string $target_type Target type, such as `certificate_form`.
	 * @param int    $target_id   Target id.
	 * @param int    $now         Unix time.
	 * @return string
	 */
	public static function issue( int $terminal_id, string $target_type, int $target_id, int $now ): string {
		$body = $terminal_id . '.' . $target_type . '.' . $target_id . '.' . ( $now + self::TTL );
		return $body . '.' . self::sign( $body );
	}

	/**
	 * The terminal a pass names, when it is authentic, unexpired and for the
	 * target asked about; 0 otherwise.
	 *
	 * @param string $pass        The pass.
	 * @param string $target_type Target type.
	 * @param int    $target_id   Target id.
	 * @param int    $now         Unix time.
	 * @return int Terminal id, or 0.
	 */
	public static function terminal( string $pass, string $target_type, int $target_id, int $now ): int {
		if ( 1 !== preg_match( '/^([1-9]\d{0,9})\.([a-z_]{1,40})\.([1-9]\d{0,9})\.(\d{1,12})\.([0-9a-f]{64})$/', $pass, $parts ) ) {
			return 0;
		}
		$body = $parts[1] . '.' . $parts[2] . '.' . $parts[3] . '.' . $parts[4];
		if ( ! hash_equals( self::sign( $body ), $parts[5] ) ) {
			return 0;
		}
		if ( $parts[2] !== $target_type || (int) $parts[3] !== $target_id || (int) $parts[4] <= $now ) {
			return 0;
		}
		return (int) $parts[1];
	}

	/**
	 * The signature of a body.
	 *
	 * @param string $body The four fields.
	 * @return string Lowercase hex.
	 */
	private static function sign( string $body ): string {
		return hash_hmac( 'sha256', $body, hash_hmac( 'sha256', self::CONTEXT, \wp_salt( 'nonce' ) ) );
	}
}
