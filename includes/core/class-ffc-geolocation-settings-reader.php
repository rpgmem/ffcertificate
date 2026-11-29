<?php
/**
 * Geolocation Settings Reader.
 *
 * Centralized accessor for `ffc_geolocation_settings` option reads.
 *
 * @package FreeFormCertificate\Core
 * @since   6.12.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-side facade over the `ffc_geolocation_settings` WP option.
 *
 * Mirrors {@see SettingsReader} but scoped to the geolocation option group.
 *
 * IMPORTANT — defaults / merge ownership:
 *   The admin-facing canonical defaults + the legacy `gps_fallback`
 *   migration live in {@see \FreeFormCertificate\Settings\Tabs\TabGeolocation}.
 *   This reader intentionally does NOT merge that default set — `all()`
 *   returns the raw stored array (exactly like `get_option(KEY, array())`),
 *   and the per-key typed accessors below reproduce the *consumer-side*
 *   `?? default` / `! empty()` semantics that each runtime call site used
 *   before this refactor, NOT the admin tab defaults. The two diverge on
 *   purpose for `ip_cache_enabled` (tab default is true, but every consumer
 *   gates on `! empty()`, so an absent key reads false here).
 */
final class GeolocationSettingsReader {

	/**
	 * How many times an area's radius a reading's error may reach and still
	 * count as inside it (#2070). Below 1 a good reading would fail; above 3
	 * the area stops narrowing anything down.
	 */
	public const TOLERANCE_DEFAULT = 1.5;
	public const TOLERANCE_MIN     = 1.0;
	public const TOLERANCE_MAX     = 3.0;

	/**
	 * Above this share of the accepting area's radius, an accepted reading
	 * is called weak to the visitor (#2072). It changes no decision.
	 */
	public const WEAK_SHARE_DEFAULT = 0.5;
	public const WEAK_SHARE_MIN     = 0.1;
	public const WEAK_SHARE_MAX     = 1.0;

	/**
	 * WP option key that backs every read in this class.
	 */
	public const OPTION_KEY = 'ffc_geolocation_settings';

	/**
	 * Read a value from `ffc_geolocation_settings`.
	 *
	 * @param string $key     Settings key.
	 * @param mixed  $default Value returned when the key is absent.
	 * @return mixed
	 */
	public static function get( string $key, $default = null ) {
		$settings = self::all();
		return $settings[ $key ] ?? $default;
	}

	/**
	 * Return the raw `ffc_geolocation_settings` array — no defaults merge.
	 *
	 * Behaves exactly like `get_option( self::OPTION_KEY, array() )`,
	 * coercing non-arrays to `array()` so consumers that pass the whole
	 * array around are unaffected.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$settings = get_option( self::OPTION_KEY, array() );
		return is_array( $settings ) ? $settings : array();
	}

	/** Whether the IP-geolocation provider lookup is enabled (default false). */
	public static function ip_api_enabled(): bool {
		return ! empty( self::all()['ip_api_enabled'] );
	}

	/**
	 * Whether IP-geolocation lookups are cached.
	 *
	 * NOTE: the admin tab default is `true`, but every consumer gates on
	 * `! empty( $settings['ip_cache_enabled'] )`, so an absent key reads
	 * false here — matching the runtime behaviour, not the tab default.
	 */
	public static function ip_cache_enabled(): bool {
		return ! empty( self::all()['ip_cache_enabled'] );
	}

	/**
	 * TTL for cached IP-resolved locations, in seconds (default 600), kept
	 * between 300 and 3600 on read as on save (#2339), so a value written
	 * before the bound or outside the tab still lands in range.
	 */
	public static function ip_cache_ttl(): int {
		return self::clamp_ttl( self::all()['ip_cache_ttl'] ?? null, 300 );
	}

	/** The ipinfo.io API key (default empty string). */
	public static function ipinfo_api_key(): string {
		return (string) ( self::all()['ipinfo_api_key'] ?? '' );
	}

	/** TTL for cached GPS-resolved locations, in seconds (default 600, kept between 60 and 3600 on read). */
	public static function gps_cache_ttl(): int {
		return self::clamp_ttl( self::all()['gps_cache_ttl'] ?? null, 60 );
	}

	/**
	 * A cache TTL in range: 600 when absent or not a number, otherwise
	 * between `$min` and 3600 seconds.
	 *
	 * @param mixed $value Stored value.
	 * @param int   $min   Lowest TTL in seconds.
	 * @return int
	 */
	public static function clamp_ttl( $value, int $min ): int {
		// 0 is what an absent or cleared value used to read as, and it has
		// always meant the default.
		if ( ! is_numeric( $value ) || (int) $value <= 0 ) {
			return 600;
		}
		return max( $min, min( 3600, (int) $value ) );
	}

	/**
	 * How many times an area's radius a GPS reading's error may reach and
	 * still count as inside it (default 1.5, kept between 1 and 3) (#2070).
	 */
	public static function gps_accuracy_tolerance(): float {
		return self::clamp_tolerance( self::all()['gps_accuracy_tolerance'] ?? null );
	}

	/**
	 * Share of an area's radius above which an accepted GPS reading is
	 * called weak to the visitor (default 0.5, kept between 0.1 and 1) (#2072).
	 */
	public static function gps_weak_share(): float {
		return self::clamp_weak_share( self::all()['gps_weak_share'] ?? null );
	}

	/** Fallback behaviour when the IP API fails (default 'gps_only'). */
	public static function api_fallback(): string {
		return self::all()['api_fallback'] ?? 'gps_only';
	}

	/** Whether admins bypass datetime restrictions (default false). */
	public static function admin_bypass_datetime(): bool {
		return ! empty( self::all()['admin_bypass_datetime'] );
	}

	/** Whether admins bypass geolocation restrictions (default false). */
	public static function admin_bypass_geo(): bool {
		return ! empty( self::all()['admin_bypass_geo'] );
	}

	/**
	 * A weak-reading share kept within its range (#2072).
	 *
	 * @param mixed $value The stored or posted value.
	 * @return float
	 */
	public static function clamp_weak_share( $value ): float {
		if ( ! is_numeric( $value ) ) {
			return self::WEAK_SHARE_DEFAULT;
		}
		return round( max( self::WEAK_SHARE_MIN, min( self::WEAK_SHARE_MAX, (float) $value ) ), 1 );
	}

	/**
	 * A tolerance kept within what the rule can use.
	 *
	 * @param mixed $value The stored or posted value.
	 * @return float
	 */
	public static function clamp_tolerance( $value ): float {
		if ( ! is_numeric( $value ) ) {
			return self::TOLERANCE_DEFAULT;
		}
		return round( max( self::TOLERANCE_MIN, min( self::TOLERANCE_MAX, (float) $value ) ), 1 );
	}
}
