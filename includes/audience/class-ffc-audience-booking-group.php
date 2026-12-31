<?php
/**
 * AudienceBookingGroup
 *
 * Cancelling every space of an event at once (#3348). Shared by the
 * participant's cancel request and the bookings list, so both take the same
 * bookings and announce them the same way: one e-mail for the event.
 *
 * @package FreeFormCertificate\Audience
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The "every space" half of a cancel. An event in several spaces is one
 * booking per space, tied by `group_id` on each date; a weekly series in
 * several spaces is one series per space, so "this date and the following
 * ones in every space" takes each space's series from that date on.
 *
 * @phpstan-import-type BookingRow from AudienceBookingReader
 * @since 7.10.0
 */
class AudienceBookingGroup {

	/**
	 * The cancel answer that takes every space of the event.
	 *
	 * @var string
	 */
	public const SPACES_ALL = 'all';

	/**
	 * Whether a cancel request asks for every space of the booking's event.
	 *
	 * @param object $booking The booking the request named.
	 * @param mixed  $spaces  The request's `spaces` answer.
	 * @return bool
	 */
	public static function wants_all( object $booking, $spaces ): bool {
		return self::SPACES_ALL === $spaces && (int) ( $booking->group_id ?? 0 ) > 0;
	}

	/**
	 * Whether this booking keeps the attendance list of an event whose other
	 * spaces are still on. Cancelling it alone would leave them recording
	 * on a cancelled booking, so it is cancelled with every space or after
	 * them.
	 *
	 * @param object $booking The booking the request named.
	 * @return bool
	 */
	public static function holds_the_list( object $booking ): bool {
		if ( ! AudienceEventAttendance::is_event_wide( $booking ) || AudienceEventAttendance::is_follower( $booking ) ) {
			return false;
		}
		return count( AudienceBookingReader::get_group( (int) ( $booking->group_id ?? 0 ) ) ) > 1;
	}

	/**
	 * The refusal for cancelling alone the space that keeps the event's list.
	 *
	 * @return string
	 */
	public static function holds_the_list_message(): string {
		return __( 'This space keeps the attendance list of the whole event. Cancel every space, or the other spaces first.', 'ffcertificate' );
	}

	/**
	 * Cancel every active space of the booking's event on its date, or, with
	 * `$following`, each space's series from that date on.
	 *
	 * Each booking goes through the same conditional cancel as a single one,
	 * so a booking another request cancelled meanwhile is skipped. The
	 * cancellation hook fires once per booking for other listeners, with a
	 * context naming the event's first booking that was cancelled, which
	 * sends the one e-mail, the spaces, and that space's dates.
	 *
	 * @param object $booking   The booking the request named.
	 * @phpstan-param BookingRow $booking
	 * @param string $reason    The cancellation reason.
	 * @param bool   $following Whether each space's later dates go too.
	 * @return list<int> The ids this call cancelled.
	 */
	public static function cancel( object $booking, string $reason, bool $following ): array {
		$group_id = (int) ( $booking->group_id ?? 0 );
		$by_space = array();
		$spaces   = array();
		foreach ( AudienceBookingReader::get_group( $group_id ) as $member ) {
			$row = $following ? AudienceBookingReader::get_by_id( (int) $member->id ) : null;
			if ( null !== $row && (int) ( $row->series_id ?? 0 ) > 0 ) {
				$ids = array_keys( AudienceBookingSeries::cancel_from( $row, $reason ) );
			} else {
				$ids = AudienceBookingWriter::cancel( (int) $member->id, $reason ) ? array( (int) $member->id ) : array();
			}
			if ( array() !== $ids ) {
				$by_space[ (int) $member->id ] = $ids;
				$spaces[]                      = (string) $member->environment_name;
			}
		}
		if ( array() === $by_space ) {
			return array();
		}

		// The first space left announces the event, as the first announced its
		// creation (the group reads first booking first).
		$lead    = (int) array_key_first( $by_space );
		$context = array(
			'group_lead'   => $lead,
			'group_spaces' => $spaces,
			'series_ids'   => $by_space[ $lead ],
		);

		$cancelled = array_merge( ...array_values( $by_space ) );
		foreach ( $cancelled as $booking_id ) {
			/** This action is documented in includes/audience/class-ffc-audience-booking-service.php */
			do_action( 'ffc_audience_booking_cancelled', $booking_id, $reason, $context );
		}

		return $cancelled;
	}
}
