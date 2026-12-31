<?php
/**
 * Audience Series Certificate
 *
 * One certificate for a weekly series, after its last date (#3359).
 *
 * @package FreeFormCertificate\Audience
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A weekly series is one booking per date, tied by `series_id`, which names
 * its first booking (#2243). Its certificate is issued once for the whole
 * series: the first booking carries the post-event form, the invitations and
 * the answers, the way the first space carries them for an event that keeps
 * one list (#3348), while the form opens when the series' last active date
 * ends. A cancelled date leaves every count, so the form opens after the
 * last date that stands, and the attendance rule is measured over the dates
 * that stand.
 *
 * Each date keeps its own attendance list: the rule reads every list and
 * counts each date of each occurrence once.
 *
 * @since 7.10.0
 */
class AudienceSeriesCertificate {

	/**
	 * Whether a booking is a date of a weekly series other than its first:
	 * its certificate is the series', issued from the first date.
	 *
	 * @param object $booking Booking row.
	 * @return bool
	 */
	public static function is_member( object $booking ): bool {
		$series = (int) ( $booking->series_id ?? 0 );
		return $series > 0 && (int) ( $booking->id ?? 0 ) !== $series;
	}

	/**
	 * The booking that carries a booking's certificate: the series' first
	 * date for a date of a weekly series, the booking itself otherwise.
	 *
	 * @param object $booking Booking row.
	 * @return int
	 */
	public static function owner_id( object $booking ): int {
		$series = (int) ( $booking->series_id ?? 0 );
		return $series > 0 ? $series : (int) ( $booking->id ?? 0 );
	}

	/**
	 * The dates a booking's certificate counts, first date first: the
	 * series' active dates for its first booking, the booking alone
	 * otherwise, whatever its status.
	 *
	 * @param object $booking Booking row.
	 * @return list<object>
	 */
	public static function occurrences( object $booking ): array {
		$series = (int) ( $booking->series_id ?? 0 );
		if ( $series <= 0 ) {
			return array( $booking );
		}

		$rows = array();
		foreach ( AudienceBookingReader::get_series( $series ) as $row ) {
			$id   = (int) $row->id;
			$full = (int) ( $booking->id ?? 0 ) === $id ? $booking : AudienceBookingReader::get_by_id( $id );
			if ( null !== $full ) {
				$rows[] = $full;
			}
		}
		return $rows;
	}

	/**
	 * Whether nothing of a booking's event stands: the booking is cancelled,
	 * or, for a series, every one of its dates is.
	 *
	 * @param object $booking Booking row.
	 * @return bool
	 */
	public static function cancelled( object $booking ): bool {
		if ( (int) ( $booking->series_id ?? 0 ) > 0 ) {
			return array() === self::occurrences( $booking );
		}
		return 'cancelled' === ( $booking->status ?? '' );
	}

	/**
	 * The date whose end opens the post-event form: the series' last
	 * active date, or the booking itself.
	 *
	 * @param object $booking Booking row.
	 * @return object
	 */
	public static function last( object $booking ): object {
		if ( (int) ( $booking->series_id ?? 0 ) <= 0 ) {
			return $booking;
		}
		$dates = self::occurrences( $booking );
		return array() === $dates ? $booking : $dates[ count( $dates ) - 1 ];
	}

	/**
	 * The days each date counts.
	 *
	 * @param object $booking Booking row.
	 * @return array<int, list<string>> Occurrence ID => Y-m-d.
	 */
	public static function counted( object $booking ): array {
		$out = array();
		foreach ( self::occurrences( $booking ) as $occurrence ) {
			$out[ (int) ( $occurrence->id ?? 0 ) ] = AudienceAttendanceRule::counted_days( $occurrence );
		}
		return $out;
	}

	/**
	 * The counted days a person was present on, per date, each read from the
	 * list the date keeps (#3348).
	 *
	 * @param object $booking Booking row.
	 * @param int    $user_id User ID.
	 * @return array<int, list<string>> Occurrence ID => Y-m-d.
	 */
	public static function present( object $booking, int $user_id ): array {
		$out = array();
		if ( $user_id <= 0 ) {
			return $out;
		}
		foreach ( self::occurrences( $booking ) as $occurrence ) {
			$days = array_values( array_intersect( AudienceAttendanceRule::counted_days( $occurrence ), AudienceAttendanceReader::days_present( AudienceEventAttendance::list_of( $occurrence ), $user_id ) ) );
			if ( array() !== $days ) {
				$out[ (int) ( $occurrence->id ?? 0 ) ] = $days;
			}
		}
		return $out;
	}

	/**
	 * Whether a person's attendance meets the booking's rule over every date
	 * its certificate counts.
	 *
	 * The rule is the booking's own. One day present is enough under
	 * *single*; under *total* the share is taken of the days every date
	 * counts, rounded up as {@see AudienceAttendanceRule::required_days()}
	 * rounds it.
	 *
	 * @param object $booking Booking row.
	 * @param int    $user_id User ID.
	 * @return bool
	 */
	public static function met( object $booking, int $user_id ): bool {
		$present = 0;
		foreach ( self::present( $booking, $user_id ) as $days ) {
			$present += count( $days );
		}
		return $present >= self::required( $booking );
	}

	/**
	 * How many days present the booking's rule asks for over its dates.
	 *
	 * @param object $booking Booking row.
	 * @return int At least 1.
	 */
	public static function required( object $booking ): int {
		$rule = AudienceAttendanceRule::of( $booking );
		if ( AudienceAttendanceRule::TOTAL !== $rule['mode'] ) {
			return 1;
		}
		$days = 0;
		foreach ( self::counted( $booking ) as $counted ) {
			$days += count( $counted );
		}
		return max( 1, (int) ceil( $days * $rule['percent'] / 100 ) );
	}

	/**
	 * The people a booking's certificate is for: everyone on any of its
	 * dates, so someone admitted to one date only is counted too.
	 *
	 * @param object $booking Booking row.
	 * @return list<int>
	 */
	public static function people( object $booking ): array {
		$people = array();
		foreach ( self::occurrences( $booking ) as $occurrence ) {
			foreach ( AudienceBookingReader::get_all_affected_users( (int) ( $occurrence->id ?? 0 ) ) as $user_id ) {
				$people[ (int) $user_id ] = true;
			}
		}
		return array_keys( $people );
	}

	/**
	 * The bookings the hourly post-event runs visit, from the ones that
	 * ended: each date of a series stands for its first booking, and each
	 * booking is visited once.
	 *
	 * @param iterable $booking_ids Ended booking IDs.
	 * @phpstan-param iterable<int|numeric-string> $booking_ids
	 * @return list<object> Booking rows.
	 */
	public static function owners( iterable $booking_ids ): array {
		$seen = array();
		$out  = array();
		foreach ( $booking_ids as $booking_id ) {
			$booking = AudienceBookingReader::get_by_id( (int) $booking_id );
			if ( null === $booking ) {
				continue;
			}
			$owner_id = self::owner_id( $booking );
			if ( isset( $seen[ $owner_id ] ) ) {
				continue;
			}
			$seen[ $owner_id ] = true;
			$owner             = (int) ( $booking->id ?? 0 ) === $owner_id ? $booking : AudienceBookingReader::get_by_id( $owner_id );
			if ( null !== $owner ) {
				$out[] = $owner;
			}
		}
		return $out;
	}
}
