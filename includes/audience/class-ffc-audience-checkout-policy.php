<?php
/**
 * Audience Checkout Policy
 *
 * The check-out rule of an audience booking (#2974).
 *
 * @package FreeFormCertificate\Audience
 * @since 6.50.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\CheckoutRule;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads a booking's check-out columns into {@see CheckoutRule} settings and
 * answers whether a check-out is accepted on one of its days.
 *
 * @phpstan-import-type CheckoutSettings from CheckoutRule
 */
final class AudienceCheckoutPolicy {

	/**
	 * The booking columns that hold the rule.
	 */
	public const FIELDS = array( 'checkout_required', 'checkout_rule', 'checkout_min_stay', 'checkout_opens_before', 'checkout_closes_after' );

	/**
	 * A booking's check-out rule.
	 *
	 * @param object $booking Booking row.
	 * @return CheckoutSettings
	 */
	public static function settings( object $booking ): array {
		return CheckoutRule::normalize(
			$booking->checkout_required ?? 0,
			$booking->checkout_rule ?? null,
			$booking->checkout_min_stay ?? null,
			$booking->checkout_opens_before ?? null,
			$booking->checkout_closes_after ?? null
		);
	}

	/**
	 * Whether the booking counts a day only once the person checks out.
	 *
	 * @param object $booking Booking row.
	 * @return bool
	 */
	public static function required( object $booking ): bool {
		return self::settings( $booking )['required'];
	}

	/**
	 * Whether a check-out is accepted at a moment on one day of the booking.
	 *
	 * The day ends at its own end time; the check-out closes no later than the
	 * day's check-in window would close by itself.
	 *
	 * @param object $booking       Booking row.
	 * @param string $date          Day (Y-m-d).
	 * @param int    $checked_in_at When the person checked in.
	 * @param int    $at            The moment of the check-out.
	 * @return string {@see CheckoutRule::OPEN}, {@see CheckoutRule::EARLY} or {@see CheckoutRule::LATE}.
	 */
	public static function verdict( object $booking, string $date, int $checked_in_at, int $at ): string {
		return CheckoutRule::verdict(
			self::settings( $booking ),
			$checked_in_at,
			AudienceCheckinWindowWriter::day_moment( $booking, $date, 'end_time' ),
			AudienceCheckinWindowWriter::auto_close_at( $booking, $date ),
			$at
		);
	}

	/**
	 * Record the check-out of everyone still pending on one day, at one
	 * moment, on behalf of an operator (#2974). On the minimum-stay rule, a
	 * person whose stay that moment does not complete stays pending.
	 *
	 * @param object $booking  Booking row.
	 * @param string $date     Day (Y-m-d).
	 * @param int    $at       The check-out moment.
	 * @param int    $operator The operator.
	 * @return array{recorded: int, pending: int}
	 */
	public static function check_out_pending( object $booking, string $date, int $at, int $operator ): array {
		$booking_id = (int) ( $booking->id ?? 0 );
		$recorded   = 0;
		$pending    = 0;
		foreach ( AudienceAttendanceReader::for_day( $booking_id, $date ) as $row ) {
			if ( null === $row['user_id'] || ! $row['checkout_due'] || null !== $row['checked_out_at'] ) {
				continue;
			}
			$stay_short = CheckoutRule::STAY === self::settings( $booking )['rule'] && $at < self::opens_at( $booking, $date, $row['checked_at'] );
			if ( $stay_short || AudienceAttendanceWriter::RECORDED !== AudienceAttendanceWriter::check_out( $booking_id, $row['user_id'], $date, AudienceAttendanceWriter::METHOD_MANUAL, $operator, $at ) ) {
				++$pending;
				continue;
			}
			++$recorded;
		}
		return array(
			'recorded' => $recorded,
			'pending'  => $pending,
		);
	}

	/**
	 * A time of day an operator typed, as a moment on one day in the site's
	 * timezone, or null when it is not a time.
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
	 * When the check-out opens for a person on one day.
	 *
	 * @param object $booking       Booking row.
	 * @param string $date          Day (Y-m-d).
	 * @param int    $checked_in_at When the person checked in.
	 * @return int Unix time.
	 */
	public static function opens_at( object $booking, string $date, int $checked_in_at ): int {
		return CheckoutRule::opens_at( self::settings( $booking ), $checked_in_at, AudienceCheckinWindowWriter::day_moment( $booking, $date, 'end_time' ) );
	}
}
