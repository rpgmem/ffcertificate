<?php
/**
 * The site's terms of use, and who accepted which version (#3360).
 *
 * @package FreeFormCertificate\Core
 * @since 7.10.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A person accepts the terms once, on the screen that completes their
 * details, and the acceptance is kept on their account with the version
 * they read and when. Raising the version asks everyone again.
 *
 * The acceptance is an act of the person, so it is what a certificate
 * issued from the profile may take as the consent a form requires, where
 * nobody is at the form to tick it. With no terms written, nothing is asked
 * and nothing is accepted.
 */
final class TermsAcceptance {

	/**
	 * User meta: `array{version: int, at: int}`, `at` a Unix UTC timestamp.
	 */
	public const META = 'ffc_terms_accepted';

	/**
	 * The terms as the administrator wrote them, or '' when there are none.
	 */
	public static function text(): string {
		return trim( SettingsReader::terms_text() );
	}

	/**
	 * The current version, at least 1.
	 */
	public static function version(): int {
		return max( 1, SettingsReader::terms_version() );
	}

	/**
	 * Whether the site has terms to accept.
	 */
	public static function active(): bool {
		return '' !== self::text();
	}

	/**
	 * What a person accepted, or null.
	 *
	 * @param int $user_id The person.
	 * @return array{version: int, at: int}|null
	 */
	public static function record( int $user_id ): ?array {
		$stored = get_user_meta( $user_id, self::META, true );
		if ( ! is_array( $stored ) || ! isset( $stored['version'], $stored['at'] ) ) {
			return null;
		}
		return array(
			'version' => (int) $stored['version'],
			'at'      => (int) $stored['at'],
		);
	}

	/**
	 * Whether a person accepted the current version of the terms there are.
	 *
	 * @param int $user_id The person.
	 */
	public static function accepted( int $user_id ): bool {
		$record = self::record( $user_id );
		return self::active() && null !== $record && self::version() === $record['version'];
	}

	/**
	 * Whether a person still has to accept the terms.
	 *
	 * @param int $user_id The person.
	 */
	public static function pending( int $user_id ): bool {
		return self::active() && ! self::accepted( $user_id );
	}

	/**
	 * Record a person's acceptance of the current version.
	 *
	 * @param int $user_id The person.
	 * @param int $now     When, as a Unix UTC timestamp.
	 */
	public static function accept( int $user_id, int $now ): void {
		if ( $user_id <= 0 || ! self::active() ) {
			return;
		}
		$version = self::version();
		update_user_meta(
			$user_id,
			self::META,
			array(
				'version' => $version,
				'at'      => $now,
			)
		);
		ActivityLog::log( 'terms_accepted', ActivityLog::LEVEL_INFO, array( 'version' => $version ), $user_id );
	}
}
