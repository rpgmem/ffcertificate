<?php
/**
 * IdentityContract
 *
 * What another plugin may ask about a person's identity (#3243): which
 * existing account a CPF, an RF or an e-mail belongs to, and which version of
 * this contract the plugin speaks. WaitCast's access control is the first
 * consumer (rpgmem/waitcast#375).
 *
 * Everything runs inside the request, through filters, so the value a
 * consumer passes never leaves the server; the hash is made here, with this
 * plugin's key, and never handed back. A consumer keeps its own keyed hash
 * for its own records, because a key rotation here re-hashes this plugin's
 * tables only and would leave a copy of the hash silently stale.
 *
 * The lookup asks `ffc_resolve_identity_account`, the read-only filter
 * orphan adoption already asks, so a consumer and this plugin resolve an
 * account by the same rule: the CPF/RF hash first, then the e-mail. It never
 * creates an account.
 *
 * @package FreeFormCertificate\Core
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The identity half of the contract with other plugins.
 */
final class IdentityContract {

	/**
	 * The version this plugin speaks. Raise it only for a change that breaks
	 * a consumer of the previous one; a new filter or a new kind is additive.
	 */
	public const API = 1;

	/**
	 * The filter a consumer reads the version from.
	 */
	public const API_FILTER = 'ffc_identity_api';

	/**
	 * The filter a consumer resolves an account through.
	 */
	public const RESOLVE_FILTER = 'ffc_resolve_identity_user';

	/**
	 * The kinds of value the lookup accepts.
	 */
	public const KINDS = array( 'cpf', 'rf', 'email' );

	/**
	 * Register the filters.
	 */
	public static function init(): void {
		add_filter( self::API_FILTER, array( self::class, 'api' ) );
		add_filter( self::RESOLVE_FILTER, array( self::class, 'resolve' ), 10, 3 );
	}

	/**
	 * The version answered to `ffc_identity_api`: this one, unless something
	 * earlier already answered a higher one.
	 *
	 * @param mixed $version What the filter carried so far.
	 * @return int
	 */
	public static function api( $version ): int {
		return max( self::API, is_int( $version ) ? $version : 0 );
	}

	/**
	 * The id of the existing account a value belongs to, or 0.
	 *
	 * An invalid value, an unknown kind or no match answers 0, the same as
	 * "nobody", so a caller cannot tell a malformed CPF from an unknown one.
	 *
	 * @param mixed $found What an earlier listener resolved; kept when > 0.
	 * @param mixed $kind  `cpf`, `rf` or `email`.
	 * @param mixed $value The value as typed: digits with or without a mask, or an address.
	 * @return int
	 */
	public static function resolve( $found, $kind, $value ): int {
		if ( is_int( $found ) && $found > 0 ) {
			return $found;
		}
		if ( ! is_string( $kind ) || ! in_array( $kind, self::KINDS, true ) || ! is_string( $value ) ) {
			return 0;
		}

		$cpf   = '';
		$rf    = '';
		$email = '';
		if ( 'email' === $kind ) {
			$email = DataSanitizer::normalize_email( $value );
			if ( ! is_email( $email ) ) {
				return 0;
			}
		} else {
			$digits = (string) preg_replace( '/\D/', '', $value );
			$valid  = 'cpf' === $kind ? DocumentFormatter::validate_cpf( $digits ) : DocumentFormatter::validate_rf( $digits );
			if ( ! $valid ) {
				return 0;
			}
			$hash = SensitiveFieldRegistry::hash_identifier( $kind, $digits );
			if ( null === $hash ) {
				return 0;
			}
			if ( 'cpf' === $kind ) {
				$cpf = $hash;
			} else {
				$rf = $hash;
			}
		}

		$account = apply_filters( 'ffc_resolve_identity_account', 0, $cpf, $rf, $email );
		return is_numeric( $account ) && (int) $account > 0 ? (int) $account : 0;
	}
}
