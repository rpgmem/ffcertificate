<?php
/**
 * Checkout Rule
 *
 * When an event that requires a check-out accepts one (#2974).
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
 * The check-out rule of an event, shared by the audience booking and the
 * stand-alone certificate form.
 *
 * An event that requires a check-out counts a day only once the person has
 * checked in and out. Two rules decide when the check-out is accepted:
 *
 * - `stay`: a minimum stay after the person's own check-in. It is the one
 *   recommended to the operator, because it holds when the event runs late or
 *   ends early.
 * - `window`: from some minutes before the day's end until some minutes
 *   after it.
 *
 * The check-out never closes later than the moment the caller passes as the
 * day's last one (the check-in window's close), so a stay rule does not keep a
 * day open forever.
 *
 * @phpstan-type CheckoutSettings array{required: bool, rule: string, min_stay: int, opens_before: int, closes_after: int}
 */
final class CheckoutRule {

	/** The minimum-stay rule. */
	public const STAY = 'stay';

	/** The end-of-day window rule. */
	public const WINDOW = 'window';

	/** Minutes of stay a new event suggests. */
	public const DEFAULT_MIN_STAY = 60;

	/** Minutes before the day's end a new window opens. */
	public const DEFAULT_OPENS_BEFORE = 30;

	/** Minutes after the day's end a new window closes. */
	public const DEFAULT_CLOSES_AFTER = 60;

	/** The longest distance any of the three may name: a whole day. */
	public const MINUTES_MAX = 1440;

	/** The check-out is accepted now. */
	public const OPEN = 'open';

	/** It is too early for the check-out. */
	public const EARLY = 'early';

	/** The time for the check-out has passed. */
	public const LATE = 'late';

	/**
	 * Settings from stored values, each one bounded. A missing value reads as
	 * its default, and anything but the window rule reads as the stay rule.
	 *
	 * @param mixed $required     Whether the event requires a check-out.
	 * @param mixed $rule         `stay` or `window`.
	 * @param mixed $min_stay     Minutes of minimum stay.
	 * @param mixed $opens_before Minutes before the day's end the window opens.
	 * @param mixed $closes_after Minutes after the day's end the window closes.
	 * @return CheckoutSettings
	 */
	public static function normalize( $required, $rule, $min_stay, $opens_before, $closes_after ): array {
		return array(
			'required'     => 1 === (int) ( is_numeric( $required ) ? $required : ( true === $required ? 1 : 0 ) ),
			'rule'         => self::WINDOW === $rule ? self::WINDOW : self::STAY,
			'min_stay'     => self::minutes( $min_stay, self::DEFAULT_MIN_STAY ),
			'opens_before' => self::minutes( $opens_before, self::DEFAULT_OPENS_BEFORE ),
			'closes_after' => self::minutes( $closes_after, self::DEFAULT_CLOSES_AFTER ),
		);
	}

	/**
	 * When the check-out opens for a person.
	 *
	 * @param array $settings      The event's rule, from {@see self::normalize()}.
	 * @param int   $checked_in_at When the person checked in.
	 * @param int   $day_end       When the day ends.
	 * @return int Unix time.
	 * @phpstan-param CheckoutSettings $settings
	 */
	public static function opens_at( array $settings, int $checked_in_at, int $day_end ): int {
		return self::WINDOW === $settings['rule']
			? $day_end - $settings['opens_before'] * MINUTE_IN_SECONDS
			: $checked_in_at + $settings['min_stay'] * MINUTE_IN_SECONDS;
	}

	/**
	 * When the check-out closes for a day.
	 *
	 * @param array $settings The event's rule, from {@see self::normalize()}.
	 * @param int   $day_end  When the day ends.
	 * @param int   $last     The day's last moment for any reading (its check-in window's close).
	 * @return int Unix time.
	 * @phpstan-param CheckoutSettings $settings
	 */
	public static function closes_at( array $settings, int $day_end, int $last ): int {
		return self::WINDOW === $settings['rule']
			? min( $last, $day_end + $settings['closes_after'] * MINUTE_IN_SECONDS )
			: $last;
	}

	/**
	 * Whether a check-out is accepted at a moment.
	 *
	 * @param array $settings      The event's rule, from {@see self::normalize()}.
	 * @param int   $checked_in_at When the person checked in.
	 * @param int   $day_end       When the day ends.
	 * @param int   $last          The day's last moment for any reading.
	 * @param int   $at            The moment of the check-out.
	 * @return string {@see self::OPEN}, {@see self::EARLY} or {@see self::LATE}.
	 * @phpstan-param CheckoutSettings $settings
	 */
	public static function verdict( array $settings, int $checked_in_at, int $day_end, int $last, int $at ): string {
		if ( $at < self::opens_at( $settings, $checked_in_at, $day_end ) ) {
			return self::EARLY;
		}
		return $at > self::closes_at( $settings, $day_end, $last ) ? self::LATE : self::OPEN;
	}

	/**
	 * A time of day an operator typed, as a moment on one day in the site's
	 * timezone, or null when it is not a time (#2981). The one reading of a
	 * check-out time typed by hand, for a booking and for a form alike.
	 *
	 * @param string $date Day (Y-m-d).
	 * @param string $time `H:i`.
	 * @return int|null
	 */
	public static function moment( string $date, string $time ): ?int {
		if ( 1 !== preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return null;
		}
		$moment = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $date . ' ' . $time, wp_timezone() );
		return false === $moment ? null : $moment->getTimestamp();
	}

	/**
	 * A bounded count of minutes, or its default when none was stored.
	 *
	 * @param mixed $value    Stored value.
	 * @param int   $fallback Default.
	 * @return int
	 */
	private static function minutes( $value, int $fallback ): int {
		if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
			return $fallback;
		}
		return max( 0, min( self::MINUTES_MAX, (int) $value ) );
	}
}
