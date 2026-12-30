<?php
/**
 * Audience Event Attendance
 *
 * Which attendance list a booking writes to and reads from (#3348).
 *
 * @package FreeFormCertificate\Audience
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An event in several spaces is one booking per space, tied by `group_id`.
 * Its attendance is counted either per space, each booking keeping its own
 * list as any booking does, or for the whole event: then every space's
 * check-in, terminal and hand mark lands in one list, kept on the event's
 * first booking, and the post-event form runs from that booking alone, so a
 * person is counted and certified once.
 *
 * Each path that records or reads attendance asks here which list a booking
 * uses, from the row it already holds.
 *
 * @since 7.10.0
 */
class AudienceEventAttendance {

	/**
	 * Each space keeps its own list.
	 *
	 * @var string
	 */
	public const SCOPE_SPACE = 'space';

	/**
	 * The event keeps one list, on its first booking.
	 *
	 * @var string
	 */
	public const SCOPE_EVENT = 'event';

	/**
	 * Whether a booking counts attendance for its whole event.
	 *
	 * @param object $booking Booking row.
	 * @return bool
	 */
	public static function is_event_wide( object $booking ): bool {
		return self::SCOPE_EVENT === ( $booking->attendance_scope ?? self::SCOPE_SPACE ) && (int) ( $booking->group_id ?? 0 ) > 0;
	}

	/**
	 * Whether a booking is one of the other spaces of an event that keeps one
	 * list: its attendance and post-event form live on the first booking.
	 *
	 * @param object $booking Booking row.
	 * @return bool
	 */
	public static function is_follower( object $booking ): bool {
		return self::is_event_wide( $booking ) && (int) ( $booking->group_id ?? 0 ) !== (int) ( $booking->id ?? 0 );
	}

	/**
	 * The booking whose list a booking's attendance goes to.
	 *
	 * Read off the row the caller already holds, so resolving the list costs
	 * no query: every path that records or reads attendance has the booking.
	 *
	 * @param object $booking Booking row.
	 * @return int The event's first booking for an event-wide list, the booking itself otherwise.
	 */
	public static function list_of( object $booking ): int {
		return self::is_event_wide( $booking ) ? (int) ( $booking->group_id ?? 0 ) : (int) ( $booking->id ?? 0 );
	}

	/**
	 * The space a check-in through a booking entered by, for an event-wide
	 * list; null for a list of one space, where the space goes without saying.
	 *
	 * @param object $booking The booking the check-in came through.
	 * @return int|null
	 */
	public static function entry_of( object $booking ): ?int {
		return self::is_event_wide( $booking ) ? (int) ( $booking->environment_id ?? 0 ) : null;
	}

	/**
	 * The list each booking reads (#3348), for the reads that take many
	 * bookings at once.
	 *
	 * @param iterable $bookings Booking rows.
	 * @phpstan-param iterable<object> $bookings
	 * @return array<int, int> Booking ID => the booking whose list it reads.
	 */
	public static function lists_of( iterable $bookings ): array {
		$lists = array();
		foreach ( $bookings as $booking ) {
			$lists[ (int) ( $booking->id ?? 0 ) ] = self::list_of( $booking );
		}
		return $lists;
	}

	/**
	 * Hand each booking what its list holds (#3348).
	 *
	 * @template T
	 * @param array<int, int> $lists   Booking ID => the booking whose list it reads.
	 * @param array<int, T>   $by_list What each list holds, keyed by the list's booking.
	 * @return array<int, T> Keyed by booking; a booking whose list holds nothing is absent.
	 */
	public static function per_booking( array $lists, array $by_list ): array {
		$out = array();
		foreach ( $lists as $id => $list ) {
			if ( isset( $by_list[ $list ] ) ) {
				$out[ $id ] = $by_list[ $list ];
			}
		}
		return $out;
	}
}
