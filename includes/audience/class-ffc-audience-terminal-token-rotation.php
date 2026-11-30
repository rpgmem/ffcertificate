<?php
/**
 * AudienceTerminalTokenRotation
 *
 * A terminal's token is replaced every few hours, and a replaced token that
 * calls again ends the terminal (#3000).
 *
 * @package FreeFormCertificate\Audience
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\ActivityLog;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The hand-over runs in two steps, so a lost answer never locks the tablet out:
 *
 * 1. Once the token is older than {@see self::INTERVAL}, every answer offers
 *    the next one in {@see self::HEADER}. The token it calls with keeps
 *    working until the next one is used.
 * 2. The first request with the next token makes it the terminal's own, and
 *    the one before becomes the previous token.
 *
 * The next token is derived from the current one with a key only the site
 * holds, so every answer offers the same token, however many requests
 * overlap.
 *
 * A request signed by the terminal's key that calls with the previous token,
 * once {@see self::GRACE} has passed, can only come from a second copy of the
 * tablet: the terminal is ended, the activity log records it, and the
 * Terminals screen says so. An unsigned request never reaches this point,
 * because the proof is checked first, so whoever holds only an old token
 * cannot end someone else's terminal.
 *
 * @phpstan-import-type TerminalRow from AudienceTerminalReader
 */
final class AudienceTerminalTokenRotation {

	/** How old a token is before the site offers the next one, in seconds. */
	public const INTERVAL = 6 * HOUR_IN_SECONDS;

	/**
	 * How long the previous token still works after the next one was first
	 * used, in seconds: what the terminal sent with it before it switched.
	 */
	public const GRACE = 120;

	/** Header the next token is offered in. */
	public const HEADER = 'X-FFC-Terminal-Token-Next';

	/** The ended reason a reused token writes. */
	public const REASON_REUSE = 'token_reuse';

	/**
	 * The token to offer each request in this process, by request.
	 *
	 * @var array<int, string>
	 */
	private static array $offers = array();

	/**
	 * Act on the slot a request's token was found in, once the request's
	 * proof has passed.
	 *
	 * @param array            $terminal The terminal.
	 * @param string           $slot     `current`, `next` or `previous`.
	 * @param \WP_REST_Request $request  The request.
	 * @param int              $now      Unix time.
	 * @phpstan-param TerminalRow $terminal
	 * @return TerminalRow|\WP_Error
	 */
	public static function settle( array $terminal, string $slot, \WP_REST_Request $request, int $now ) {
		if ( null !== $terminal['revoked_at'] ) {
			// An ended terminal only sends its queue (#2802): nothing to rotate.
			return $terminal;
		}
		if ( 'next' === $slot ) {
			$next_hash = (string) $terminal['next_token_hash'];
			if ( AudienceTerminalWriter::promote_token( $terminal['id'], $next_hash, $now ) ) {
				$terminal['previous_token_hash'] = $terminal['token_hash'];
				$terminal['token_hash']          = $next_hash;
				$terminal['next_token_hash']     = null;
				$terminal['token_rotated_at']    = $now;
			}
			return $terminal;
		}
		if ( 'previous' === $slot ) {
			if ( $now - (int) $terminal['token_rotated_at'] <= self::GRACE ) {
				return $terminal;
			}
			return self::reused( $terminal, $now );
		}
		if ( $now - ( $terminal['token_rotated_at'] ?? $terminal['paired_at'] ) >= self::INTERVAL ) {
			$next      = self::next_token( $terminal );
			$next_hash = AudienceTerminalPairing::token_hash( $next );
			if ( $terminal['next_token_hash'] === $next_hash || AudienceTerminalWriter::offer_token( $terminal['id'], $terminal['token_hash'], $next_hash ) ) {
				$terminal['next_token_hash']               = $next_hash;
				self::$offers[ spl_object_id( $request ) ] = $next;
			}
		}
		return $terminal;
	}

	/**
	 * The next token offered to a terminal: the same for as long as it calls
	 * with the current one.
	 *
	 * @param array $terminal The terminal.
	 * @phpstan-param TerminalRow $terminal
	 * @return string 64 hex characters.
	 */
	public static function next_token( array $terminal ): string {
		return hash_hmac( 'sha256', 'ffc-terminal-next|' . $terminal['id'] . '|' . $terminal['token_hash'], wp_salt( 'auth' ) );
	}

	/**
	 * Put the offered token on the answer to the request it was made for.
	 * Hooked on `rest_post_dispatch`, which runs once the route answered.
	 *
	 * @param mixed $response The answer.
	 * @param mixed $server   The REST server.
	 * @param mixed $request  The request.
	 * @return mixed The same answer.
	 */
	public static function add_header( $response, $server, $request ) {
		unset( $server );
		if ( ! is_object( $request ) ) {
			return $response;
		}
		$key = spl_object_id( $request );
		if ( isset( self::$offers[ $key ] ) && is_object( $response ) && method_exists( $response, 'header' ) ) {
			$response->header( self::HEADER, self::$offers[ $key ] );
			unset( self::$offers[ $key ] );
		}
		return $response;
	}

	/**
	 * End a terminal whose replaced token called again.
	 *
	 * @param array $terminal The terminal.
	 * @param int   $now      Unix time.
	 * @phpstan-param TerminalRow $terminal
	 * @return \WP_Error
	 */
	private static function reused( array $terminal, int $now ): \WP_Error {
		if ( AudienceTerminalWriter::end_for( $terminal['id'], self::REASON_REUSE, $now ) ) {
			ActivityLog::log(
				'terminal_token_reused',
				ActivityLog::LEVEL_WARNING,
				array(
					'terminal_id' => $terminal['id'],
					'paired_by'   => $terminal['paired_by'],
				)
			);
		}
		return new \WP_Error( 'ffc_terminal_reused', __( 'This terminal was ended because its token was used from two places. Pair it again.', 'ffcertificate' ), array( 'status' => 401 ) );
	}
}
