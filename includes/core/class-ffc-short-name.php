<?php
/**
 * Short Name
 *
 * How a person's name is shown where many people can read it (#2981): the
 * terminal's result, the operator's lists and the app's presence code.
 *
 * @package FreeFormCertificate\Core
 * @since 6.52.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A person's first name and the initial of their last one ("Maria S.").
 */
final class ShortName {

	/**
	 * The longest short name, in bytes.
	 */
	public const BYTES = 48;

	/**
	 * The short name of an account, cut to {@see self::BYTES} bytes on a
	 * character boundary.
	 *
	 * @param \WP_User $user The account.
	 * @return string
	 */
	public static function of( \WP_User $user ): string {
		$words   = preg_split( '/\s+/u', trim( (string) $user->display_name ) );
		$words   = is_array( $words ) ? array_values( array_filter( $words, static fn( string $word ): bool => '' !== $word ) ) : array();
		$first   = (string) ( $words[0] ?? '' );
		$last    = count( $words ) > 1 ? (string) end( $words ) : '';
		$initial = '' === $last ? '' : ' ' . mb_strtoupper( mb_substr( $last, 0, 1 ) ) . '.';
		return mb_strcut( trim( $first . $initial ), 0, self::BYTES, 'UTF-8' );
	}
}
