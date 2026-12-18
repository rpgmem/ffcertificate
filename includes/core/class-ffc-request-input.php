<?php
/**
 * RequestInput
 *
 * Request-input accessors sliced out of the Core\Utils god-utility
 * (#563 Sprint 3, B1 phase 1 / PR 3b): typed, sanitised readers for
 * `$_POST` / `$_GET` values. Nonce verification stays the caller's
 * responsibility (these are read helpers, not security gates).
 *
 * @package FreeFormCertificate\Core
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Typed request-input accessors.
 */
class RequestInput {

	/**
	 * Read + sanitize a FLAT `$_POST` array value.
	 *
	 * Returns `$default` when the key is absent or the underlying value
	 * is not an array. Caller is responsible for nonce verification BEFORE
	 * calling this helper. Keys (string or int) are preserved by
	 * `array_map`'s single-callback behavior.
	 *
	 * ONE LEVEL ONLY: A NESTED ELEMENT COMES BACK AS `''`.
	 *
	 * `sanitize_text_field()` returns an empty string for an array — core's
	 * `_sanitize_text_fields()` opens with that check — so a payload of
	 * GROUPS (`thing[0][id]`, `thing[1][id]`) arrives here as a list of empty
	 * strings, with nothing anywhere reporting it. The caller's own
	 * `is_array()` guard then discards every group, which reads exactly like
	 * a form nobody filled in. That is not hypothetical: the identity
	 * screen's merge lost every confirmed pair this way and told the operator
	 * they had confirmed none (#1386).
	 *
	 * Use {@see self::get_post_raw_array()} for a grouped or repeatable
	 * payload, and sanitise each field where it is read.
	 *
	 * @since 6.6.1
	 * @param string                  $key     `$_POST` key.
	 * @param array<array-key, mixed> $default Returned when the key is absent or not an array.
	 * @return array<array-key, string|mixed> Sanitized string values; preserves keys.
	 */
	public static function get_post_array( string $key, array $default = array() ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller responsibility.
		if ( ! isset( $_POST[ $key ] ) ) {
			return $default;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller responsibility. This IS the sanitiser: type-checked below, then every element through sanitize_text_field().
		$raw = wp_unslash( $_POST[ $key ] );
		if ( ! is_array( $raw ) ) {
			return $default;
		}
		return self::text_array( $raw );
	}

	/**
	 * Sanitise a flat array the way {@see self::get_post_array()} does, for a
	 * value that did not come from `$_POST` -- a REST route's JSON body
	 * (#1861). Every element goes through `sanitize_text_field()`, keys are
	 * preserved, and anything that is not an array becomes `[]`.
	 *
	 * @since 6.40.0
	 * @param mixed $raw Unslashed value.
	 * @return array<array-key, string>
	 */
	public static function text_array( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		return array_map( 'sanitize_text_field', $raw );
	}

	/**
	 * Read a `$_POST` array container WITHOUT sanitising its elements.
	 *
	 * `get_post_array()` puts every element through `sanitize_text_field()`,
	 * which is the right default and the wrong one for a payload whose
	 * fields do not share a type: it collapses the newlines a textarea
	 * needs, strips the markup a `wp_kses_post()` body needs, and returns
	 * `''` for a nested array — silently flattening a repeatable field to
	 * nothing. This accessor is for exactly that case, and it moves the
	 * unslash, the `is_array()` guard and the phpcs annotations off the
	 * caller while leaving the values untouched.
	 *
	 * **The caller MUST sanitise every value it reads out**, with the
	 * function that fits that field. What is centralised here is the
	 * container, never the sanitising.
	 *
	 * @since 6.23.0
	 * @param string $key `$_POST` key.
	 * @return array<array-key, mixed> Unslashed, UNSANITISED values; empty
	 *                                 when the key is absent or not an array.
	 */
	public static function get_post_raw_array( string $key ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller responsibility.
		if ( ! isset( $_POST[ $key ] ) ) {
			return array();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller responsibility, and deliberately unsanitised: see the docblock. Every consumer sanitises per field.
		$raw = wp_unslash( $_POST[ $key ] );

		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * Read + sanitize a `$_POST` string value.
	 *
	 * Returns `$default` when the key is absent or the underlying value
	 * is not a string (e.g. an array). Caller is responsible for nonce
	 * verification BEFORE calling this helper.
	 *
	 * @since 6.6.1
	 * @param string $key     `$_POST` key.
	 * @param string $default Returned when the key is absent/non-string.
	 * @return string Sanitized text-field value.
	 */
	public static function get_post_string( string $key, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller responsibility.
		if ( ! isset( $_POST[ $key ] ) ) {
			return $default;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller responsibility. This IS the sanitiser: type-checked below, then sanitize_text_field().
		$raw = wp_unslash( $_POST[ $key ] );
		if ( ! is_string( $raw ) ) {
			return $default;
		}
		return sanitize_text_field( $raw );
	}

	/**
	 * Read a `$_GET` array container WITHOUT sanitising its elements.
	 *
	 * The `$_GET` sibling of {@see self::get_post_raw_array()}, and for its
	 * reason: a grouped argument (`thing[a]=1&thing[b]=2`) put through a
	 * whole-container sanitiser comes back as a list of empty strings, because
	 * `sanitize_text_field()` returns `''` for an array. There was no GET-side
	 * accessor at all, so a caller reading that shape had to write the unslash
	 * and the phpcs annotations itself -- which is how it gets read wrong
	 * (#1386 did, on the POST side).
	 *
	 * **The caller MUST sanitise every value it reads out**, with the function
	 * that fits that field, and must verify a nonce first when the read
	 * decides a write. A read that only chooses what to display does not need
	 * one; that judgement stays with the caller.
	 *
	 * @since 6.28.4
	 * @param string $key `$_GET` key.
	 * @return array<array-key, mixed> Unslashed, UNSANITISED values; empty
	 *                                 when the key is absent or not an array.
	 */
	public static function get_get_raw_array( string $key ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Caller responsibility.
		if ( ! isset( $_GET[ $key ] ) ) {
			return array();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller responsibility, and deliberately unsanitised: see the docblock. Every consumer sanitises per field.
		$raw = wp_unslash( $_GET[ $key ] );

		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * Read + sanitize a `$_GET` string value. Same contract as
	 * {@see self::get_post_string()}, just for `$_GET`.
	 *
	 * @since 6.6.1
	 * @param string $key     `$_GET` key.
	 * @param string $default Returned when the key is absent/non-string.
	 * @return string Sanitized text-field value.
	 */
	public static function get_get_string( string $key, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Caller responsibility.
		if ( ! isset( $_GET[ $key ] ) ) {
			return $default;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller responsibility. This IS the sanitiser: type-checked below, then sanitize_text_field().
		$raw = wp_unslash( $_GET[ $key ] );
		if ( ! is_string( $raw ) ) {
			return $default;
		}
		return sanitize_text_field( $raw );
	}

	/**
	 * Read + `sanitize_key()` a `$_GET` value.
	 *
	 * The sibling of {@see self::get_get_string()} for the slug-shaped
	 * parameters that make up most of a wp-admin URL — `page`, `tab`,
	 * `action`, `status`, a flash-message key. `sanitize_key()` is the
	 * WordPress idiom for those (lowercase alphanumerics, `_` and `-`);
	 * `sanitize_text_field()` would let through characters that never
	 * belong in a routing slug. Caller is responsible for nonce
	 * verification BEFORE calling this helper.
	 *
	 * @since 6.22.0
	 * @param string $key     `$_GET` key.
	 * @param string $default Returned when the key is absent/non-scalar.
	 * @return string Sanitized key.
	 */
	public static function get_get_key( string $key, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Caller responsibility.
		if ( ! isset( $_GET[ $key ] ) ) {
			return $default;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller responsibility. This IS the sanitiser: type-checked below, then sanitize_key().
		$raw = wp_unslash( $_GET[ $key ] );
		if ( ! is_scalar( $raw ) ) {
			return $default;
		}
		return sanitize_key( (string) $raw );
	}

	/**
	 * Read a non-negative integer `$_GET` value via `absint()`. Same
	 * contract as {@see self::get_post_int()}, scalar guard included,
	 * just for `$_GET`.
	 *
	 * @since 6.22.0
	 * @param string $key     `$_GET` key.
	 * @param int    $default Returned when the key is absent or not scalar.
	 * @return int Non-negative integer.
	 */
	public static function get_get_int( string $key, int $default = 0 ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Caller responsibility.
		if ( ! isset( $_GET[ $key ] ) ) {
			return $default;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller responsibility. This IS the sanitiser: type-checked below, then absint().
		$raw = wp_unslash( $_GET[ $key ] );
		if ( ! is_scalar( $raw ) ) {
			return $default;
		}
		return absint( $raw );
	}

	/**
	 * Whether a `$_GET` key is present, without reading its value.
	 *
	 * For the parameters whose mere presence is the signal — a `?ffc_saved`
	 * flash flag, WP core's `?force-check`, a routing guard that only needs
	 * to know it is on the right screen. Reading the value through one of
	 * the typed accessors above and comparing to `''` is not equivalent:
	 * `?ffc_saved=` (present, empty) is a legitimate flag. Caller is
	 * responsible for nonce verification BEFORE calling this helper.
	 *
	 * @since 6.22.0
	 * @param string $key `$_GET` key.
	 * @return bool
	 */
	public static function has_get( string $key ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Caller responsibility.
		return isset( $_GET[ $key ] );
	}

	/**
	 * Whether a `$_POST` key is present at all.
	 *
	 * Distinct from reading it: a handler that only writes the fields its
	 * own metabox rendered has to tell "absent" (another box was saved —
	 * leave the stored value alone) from "present but empty" (the admin
	 * cleared it). The typed readers collapse both to their default.
	 *
	 * @since 6.23.0
	 * @param string $key `$_POST` key.
	 * @return bool
	 */
	public static function has_post( string $key ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller responsibility.
		return isset( $_POST[ $key ] );
	}

	/**
	 * Read a non-negative integer `$_POST` value via `absint()`.
	 * Returns `$default` when the key is absent or not scalar.
	 *
	 * **The scalar guard is the point.** `absint()` on an array is `1` for a
	 * non-empty one and `0` for an empty one, with no notice either way — so
	 * `?limit[]=x` silently reads as the number 1, which is a plausible id, a
	 * plausible count and a plausible ceiling. That is how a slot duration
	 * became one minute (#1075) and how a corrupted cursor skipped row 1
	 * (#1079). The string siblings above have always type-checked; these two
	 * did not, and #1087 closed the asymmetry.
	 *
	 * Caller is responsible for nonce verification BEFORE calling this helper.
	 *
	 * @since 6.6.1
	 * @param string $key     `$_POST` key.
	 * @param int    $default Returned when the key is absent or not scalar.
	 * @return int Non-negative integer.
	 */
	public static function get_post_int( string $key, int $default = 0 ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller responsibility.
		if ( ! isset( $_POST[ $key ] ) ) {
			return $default;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller responsibility. This IS the sanitiser: type-checked below, then absint().
		$raw = wp_unslash( $_POST[ $key ] );
		if ( ! is_scalar( $raw ) ) {
			return $default;
		}
		return absint( $raw );
	}

	/**
	 * Read a `$_POST` number that may be left out.
	 *
	 * A cleared number field posts the empty string, and `absint( '' )` is 0,
	 * so a reader that defaults would store a value nobody typed. This one
	 * answers null when the key is absent, empty or not a whole number, so
	 * the caller keeps the stored value. Caller verifies the nonce.
	 *
	 * @param string $key `$_POST` key.
	 * @return int|null The non-negative integer posted, or null when none was.
	 */
	public static function get_post_optional_int( string $key ): ?int {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller responsibility.
		if ( ! isset( $_POST[ $key ] ) ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller responsibility. Type-checked below.
		return self::optional_int( wp_unslash( $_POST[ $key ] ) );
	}

	/**
	 * A posted value as a non-negative integer, or null when it is empty or
	 * not a whole number.
	 *
	 * @param mixed $raw Posted value.
	 * @return int|null
	 */
	public static function optional_int( $raw ): ?int {
		if ( ! is_scalar( $raw ) ) {
			return null;
		}
		$text = trim( (string) $raw );
		if ( '' === $text || 1 !== preg_match( '/^\d+$/', $text ) ) {
			return null;
		}
		return absint( $text );
	}

	/**
	 * Read a checkbox-style `$_POST` bool. `! empty()` semantics:
	 * any non-empty value (`'1'`, `'on'`, etc.) returns true; absence
	 * or empty-string returns false. Caller is responsible for nonce
	 * verification BEFORE calling this helper.
	 *
	 * @since 6.6.1
	 * @param string $key     `$_POST` key.
	 * @param bool   $default Returned when the key is absent.
	 * @return bool
	 */
	public static function get_post_bool( string $key, bool $default = false ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller responsibility.
		if ( ! isset( $_POST[ $key ] ) ) {
			return $default;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller responsibility.
		return ! empty( $_POST[ $key ] );
	}

	/**
	 * Coerce an already-read raw value to bool using the `1` / `true` / `on` /
	 * `yes` allowlist (case-insensitive); anything else — including an array —
	 * is false.
	 *
	 * This is the stricter sibling of {@see self::get_post_bool()} (which uses
	 * `! empty()` semantics): it is for values that carry an explicit truthy
	 * token, such as a checkbox `value="on"` or a JSON `"true"`, where a bare
	 * non-empty string like `"0"` must read as false. Takes the raw value (not
	 * a `$_POST` key) so it composes with a caller's own read/unslash.
	 *
	 * @since 6.20.0
	 * @param mixed $raw Raw value (already read; may be any type).
	 * @return bool
	 */
	public static function is_truthy( $raw ): bool {
		if ( is_array( $raw ) ) {
			return false;
		}
		return in_array( strtolower( (string) $raw ), array( '1', 'true', 'on', 'yes' ), true );
	}

	/**
	 * Get the client IP address, with proxy / CDN support.
	 *
	 * Thin delegate to {@see ClientIpResolver::resolve()} — the single home for
	 * IP resolution since #899. During phase 1 the resolver's effective strategy
	 * is `legacy`, so this returns exactly what the historical inline header walk
	 * returned (first public, non-reserved IP; `'0.0.0.0'` when none validates).
	 * Reads from `$_SERVER` (the request envelope), which is why the accessor
	 * lives on the request-input reader.
	 *
	 * @since 6.12.0
	 * @return string IP address, or `'0.0.0.0'` when none could be resolved.
	 */
	public static function get_user_ip(): string {
		return ClientIpResolver::resolve();
	}

	/**
	 * Whether this request is a WordPress autosave.
	 *
	 * Every save handler returns early on an autosave, and they all ask here
	 * rather than reading DOING_AUTOSAVE themselves, so the answer has one
	 * home. The `ffc_is_autosave` filter receives what the constant says; a
	 * test answers through it instead of defining a constant that would hold
	 * for the rest of the process.
	 *
	 * @since 7.7.0
	 * @return bool True during an autosave.
	 */
	public static function is_autosave(): bool {
		return (bool) apply_filters( 'ffc_is_autosave', defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE );
	}
}
