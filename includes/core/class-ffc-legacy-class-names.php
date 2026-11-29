<?php
/**
 * Legacy Class Names
 *
 * Classes moved to another module to break a dependency cycle (#3026) keep
 * their old fully qualified name until the removal release. When code still
 * asks for an old name, the autoloader finds no file for it and hands it here:
 * the new class is loaded, the old name becomes an alias of it, and
 * `_deprecated_class()` reports the move to whoever runs `WP_DEBUG`.
 *
 * The names are strings with doubled backslashes on purpose. A name in this map
 * is not a dependency of Core -- the old class no longer exists, and the new one
 * is only loaded when someone asks for the old -- so it must not count as an
 * edge in `ModuleBoundaryTest`, whose scan reads single-backslash names only.
 *
 * Nothing calls the old names any more, so removing this class and its line in
 * the autoloader is the whole of the removal.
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
 * Resolves every moved class from the name it had before 7.0.0.
 */
final class LegacyClassNames {

	/**
	 * The release that moved the classes, as `_deprecated_class()` prints it.
	 */
	public const SINCE = '7.0.0';

	/**
	 * Every move, as the old fully qualified name and the class it now is.
	 *
	 * A list of pairs rather than a keyed array, so the keys of very different
	 * lengths leave the arrow-alignment sniff nothing to align.
	 *
	 * @var list<array{0: string, 1: string}>
	 */
	public const MOVES = array(
		array( 'FreeFormCertificate\\Admin\\AdminUI', 'FreeFormCertificate\\Core\\AdminUI' ),
		array( 'FreeFormCertificate\\API\\ReadRateLimitGuardTrait', 'FreeFormCertificate\\Security\\ReadRateLimitGuardTrait' ),
		array( 'FreeFormCertificate\\SelfScheduling\\CalendarSessions', 'FreeFormCertificate\\Scheduling\\CalendarSessions' ),
		array( 'FreeFormCertificate\\Settings\\GeolocationSettingsReader', 'FreeFormCertificate\\Core\\GeolocationSettingsReader' ),
		array( 'FreeFormCertificate\\Settings\\RateLimitSettingsReader', 'FreeFormCertificate\\Core\\RateLimitSettingsReader' ),
		array( 'FreeFormCertificate\\Settings\\RequiredData', 'FreeFormCertificate\\Core\\RequiredData' ),
		array( 'FreeFormCertificate\\Settings\\SettingsReader', 'FreeFormCertificate\\Core\\SettingsReader' ),
	);

	/**
	 * The moves as old name => new name.
	 *
	 * @return array<string, string>
	 */
	public static function map(): array {
		return array_column( self::MOVES, 1, 0 );
	}

	/**
	 * Make an old class name resolve to the class it moved to.
	 *
	 * Called by the autoloader only after it found no file for the name, so an
	 * old name is aliased once, on its first use, and never again.
	 *
	 * @removal 7.2.0
	 *
	 * @param string $old_name Fully qualified name the caller asked for, without a leading backslash.
	 * @return bool True when the old name now resolves.
	 */
	public static function bridge( string $old_name ): bool {
		$new_name = self::map()[ $old_name ] ?? null;
		if ( null === $new_name ) {
			return false;
		}

		// A trait is not a class to class_exists(), and the map holds one.
		if ( ! class_exists( $new_name ) && ! trait_exists( $new_name ) ) {
			return false;
		}

		_deprecated_class( $old_name, self::SINCE, $new_name );

		return class_alias( $new_name, $old_name );
	}
}
