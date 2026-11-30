<?php
/**
 * AudienceTerminalRequestProof
 *
 * Proof that a terminal request comes from the paired tablet (#3000).
 *
 * @package FreeFormCertificate\Audience
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\EcdsaP256;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every terminal request carries a P-256 signature, made with the key the
 * terminal registered at pairing, over the method, the route, a hash of the
 * body, a time and a single-use nonce.
 *
 * The token alone named the terminal, so whoever read it from the tablet's
 * storage could call from anywhere. The secret half of the key cannot be
 * exported from the browser that made it, so a copied token no longer
 * suffices. The time bounds how long a captured request could be replayed
 * and the nonce refuses a replay inside that window.
 *
 * @phpstan-import-type TerminalRow from AudienceTerminalReader
 */
final class AudienceTerminalRequestProof {

	/** What the signed message starts with, so no other signature of the key matches. */
	public const DOMAIN = "ffc-terminal-request-v1\n";

	/** Header carrying the time the request was signed, in Unix seconds by the site's clock. */
	public const TIME_HEADER = 'X-FFC-Terminal-Time';

	/** Header carrying the single-use nonce, base64url. */
	public const NONCE_HEADER = 'X-FFC-Terminal-Nonce';

	/** Header carrying the raw 64-byte signature, base64url. */
	public const SIGNATURE_HEADER = 'X-FFC-Terminal-Signature';

	/**
	 * How far the signed time may be from the site's clock, in seconds. The
	 * terminal signs by the site's clock, which it learns from every answer
	 * (#2797), so the window only absorbs the network and a first request
	 * made before that.
	 */
	public const TOLERANCE = 300;

	/** Transient prefix of a nonce already seen. */
	private const NONCE_PREFIX = 'ffc_terminal_nonce_';

	/**
	 * The request each nonce was spent by in this process, by transient key.
	 *
	 * @var array<string, int>
	 */
	private static array $spent = array();

	/**
	 * The bytes a terminal signs.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  REST route, such as `/ffc/v1/terminal/self`.
	 * @param string $body   The raw request body, '' for none.
	 * @param int    $time   Unix time it was signed.
	 * @param string $nonce  The nonce, base64url.
	 * @return string
	 */
	public static function message( string $method, string $route, string $body, int $time, string $nonce ): string {
		return self::DOMAIN . strtoupper( $method ) . "\n" . $route . "\n" . hash( 'sha256', $body ) . "\n" . $time . "\n" . $nonce;
	}

	/**
	 * Whether a request carries a valid proof for a terminal.
	 *
	 * @param array            $terminal The terminal its token named.
	 * @param \WP_REST_Request $request  The request.
	 * @param int              $now      Unix time.
	 * @phpstan-param TerminalRow $terminal
	 * @return true|\WP_Error
	 */
	public static function check( array $terminal, \WP_REST_Request $request, int $now ) {
		$key = AudienceTerminalJoinCode::decode( $terminal['join_public_key'] );
		if ( null === $key || '' === $key ) {
			return new \WP_Error( 'ffc_terminal_pair_again', __( 'This terminal was paired before it could prove it is itself. Pair it again.', 'ffcertificate' ), array( 'status' => 401 ) );
		}

		$time      = (string) $request->get_header( self::TIME_HEADER );
		$nonce     = (string) $request->get_header( self::NONCE_HEADER );
		$signature = AudienceTerminalJoinCode::decode( (string) $request->get_header( self::SIGNATURE_HEADER ) );
		if ( 1 !== preg_match( '/^\d{1,12}$/', $time ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $nonce ) || null === $signature || '' === $signature ) {
			return self::refused( 'ffc_terminal_proof' );
		}
		if ( abs( $now - (int) $time ) > self::TOLERANCE ) {
			return self::refused( 'ffc_terminal_clock' );
		}
		$message = self::message( $request->get_method(), $request->get_route(), (string) $request->get_body(), (int) $time, $nonce );
		if ( ! EcdsaP256::verify( $message, $signature, $key ) ) {
			return self::refused( 'ffc_terminal_proof' );
		}

		// Recorded only once the signature verified, so a forged request
		// cannot burn a nonce the terminal will use. The permission check
		// and the handler both ask about the same request, which is one use.
		$seen = self::NONCE_PREFIX . substr( hash( 'sha256', $terminal['id'] . '|' . $nonce ), 0, 32 );
		$here = spl_object_id( $request );
		if ( false !== get_transient( $seen ) && ( self::$spent[ $seen ] ?? null ) !== $here ) {
			return self::refused( 'ffc_terminal_replay' );
		}
		set_transient( $seen, 1, 2 * self::TOLERANCE );
		self::$spent[ $seen ] = $here;
		return true;
	}

	/**
	 * A refusal: the terminal is not told which check failed beyond its code.
	 *
	 * @param string $code Error code.
	 * @return \WP_Error
	 */
	private static function refused( string $code ): \WP_Error {
		return new \WP_Error( $code, __( 'This request did not come from the paired terminal.', 'ffcertificate' ), array( 'status' => 401 ) );
	}
}
