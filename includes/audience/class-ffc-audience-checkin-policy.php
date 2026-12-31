<?php
/**
 * Audience Check-in Policy
 *
 * Who may check in at an event and by which paths (#2748).
 *
 * @package FreeFormCertificate\Audience
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads an event's check-in switches off its booking row.
 *
 * Every path asks here, so the projected QR code, the terminal and the
 * pairing agree on what an event allows. A row read before the columns
 * existed answers as every event did then: enrolled only, both paths on.
 */
final class AudienceCheckinPolicy {

	/**
	 * The booking columns an operator may switch, as the Check-in tab saves them.
	 *
	 * @var list<string>
	 */
	public const FIELDS = array( 'checkin_open', 'checkin_qr', 'checkin_terminal', 'checkin_join' );

	/**
	 * Minutes a window opens before each day starts, when an event sets none.
	 *
	 * @var int
	 */
	public const OPENS_BEFORE = 0;

	/**
	 * Minutes a window closes after each day ends, when an event sets none.
	 *
	 * @var int
	 */
	public const CLOSES_AFTER = 30;

	/**
	 * Minutes a new calendar's windows open before each day starts (#3358).
	 * An existing calendar keeps {@see self::OPENS_BEFORE} until it sets its own.
	 *
	 * @var int
	 */
	public const NEW_CALENDAR_OPENS_BEFORE = 30;

	/**
	 * The furthest either end of a window may sit from the day's hours, in
	 * minutes: twelve hours before the start or after the end.
	 *
	 * @var int
	 */
	public const OFFSET_MAX = 720;

	/**
	 * Minutes the event's check-in window opens before each day starts: the
	 * booking's distance, else its calendar's, else the default (#3358). A
	 * negative value opens it after the start.
	 *
	 * @param object $booking Booking row.
	 * @return int
	 */
	public static function opens_before( object $booking ): int {
		return self::offset( $booking->checkin_opens_before ?? null, self::calendar_opens_before( self::calendar_of( $booking ) ) );
	}

	/**
	 * Minutes a calendar's windows open before each day starts: its own
	 * distance, else the default (#3358).
	 *
	 * @param object|null $calendar Calendar row.
	 * @return int
	 */
	public static function calendar_opens_before( ?object $calendar ): int {
		return self::offset( null === $calendar ? null : ( $calendar->checkin_opens_before ?? null ), self::OPENS_BEFORE );
	}

	/**
	 * Minutes a calendar's windows close after each day ends: its own
	 * distance, else the default (#3358).
	 *
	 * @param object|null $calendar Calendar row.
	 * @return int
	 */
	public static function calendar_closes_after( ?object $calendar ): int {
		return self::offset( null === $calendar ? null : ( $calendar->checkin_closes_after ?? null ), self::CLOSES_AFTER );
	}

	/**
	 * Whether a calendar's check-in windows open on their own (#3358).
	 *
	 * @param object|null $calendar Calendar row.
	 * @return bool
	 */
	public static function calendar_opens_itself( ?object $calendar ): bool {
		return null !== $calendar && 1 === (int) ( $calendar->checkin_auto ?? 0 );
	}

	/**
	 * Whether the event's check-in window opens on its own each day at its
	 * opening time (#3358): the booking's switch, else its calendar's. An
	 * event with no path to check in by has nothing to open.
	 *
	 * @param object $booking Booking row.
	 * @return bool
	 */
	public static function opens_itself( object $booking ): bool {
		if ( ! self::qr_allowed( $booking ) && ! self::terminal_allowed( $booking ) ) {
			return false;
		}
		$own = $booking->checkin_auto ?? null;
		return null === $own || '' === $own ? self::calendar_opens_itself( self::calendar_of( $booking ) ) : 1 === (int) $own;
	}

	/**
	 * The calendar a booking belongs to, when the row names it.
	 *
	 * @param object $booking Booking row.
	 * @return object|null
	 */
	public static function calendar_of( object $booking ): ?object {
		$id = (int) ( $booking->schedule_id ?? 0 );
		return $id > 0 ? AudienceScheduleRepository::get_by_id( $id ) : null;
	}

	/**
	 * A stored distance, bounded, or the fallback when none is stored.
	 *
	 * @param mixed $value    Stored value.
	 * @param int   $fallback Distance when none is stored.
	 * @return int
	 */
	private static function offset( $value, int $fallback ): int {
		return null === $value || '' === $value || ! is_numeric( $value ) ? $fallback : self::clamp_offset( (int) $value );
	}

	/**
	 * Minutes the event's check-in window closes after each day ends: the
	 * booking's distance, else its calendar's, else the default (#3358). A
	 * negative value closes it before the end.
	 *
	 * @param object $booking Booking row.
	 * @return int
	 */
	public static function closes_after( object $booking ): int {
		return self::offset( $booking->checkin_closes_after ?? null, self::calendar_closes_after( self::calendar_of( $booking ) ) );
	}

	/**
	 * An offset held inside the bounds the screen offers.
	 *
	 * @param int $minutes Offset.
	 * @return int
	 */
	public static function clamp_offset( int $minutes ): int {
		return max( -self::OFFSET_MAX, min( self::OFFSET_MAX, $minutes ) );
	}

	/**
	 * Whether anyone signed in may check in, enrolled or not. Attendance is
	 * then recorded without enrolling the person, so it counts toward no
	 * attendance rule and earns no post-event invitation.
	 *
	 * @param object $booking Booking row.
	 * @return bool
	 */
	public static function is_open( object $booking ): bool {
		return 1 === (int) ( $booking->checkin_open ?? 0 );
	}

	/**
	 * Whether the event takes check-in by the projected QR code.
	 *
	 * @param object $booking Booking row.
	 * @return bool
	 */
	public static function qr_allowed( object $booking ): bool {
		return 1 === (int) ( $booking->checkin_qr ?? 1 );
	}

	/**
	 * Whether the event's projected code stays the same (#3372), rather than
	 * rotating. A booking made before it rotates, as the stored 0 says.
	 *
	 * @param object $booking Booking row.
	 * @return bool
	 */
	public static function qr_fixed( object $booking ): bool {
		return 1 === (int) ( $booking->checkin_qr_fixed ?? 0 );
	}

	/**
	 * Whether the event takes check-in by a terminal.
	 *
	 * @param object $booking Booking row.
	 * @return bool
	 */
	public static function terminal_allowed( object $booking ): bool {
		return 1 === (int) ( $booking->checkin_terminal ?? 1 );
	}

	/**
	 * Whether the event takes on-site sign-up from the terminal's code
	 * (#2968): its switch is on, the terminal path is on, and a certificate
	 * form is linked to the booking, since that form is the sign-up.
	 *
	 * @param object $booking Booking row.
	 * @return bool
	 */
	public static function join_allowed( object $booking ): bool {
		return self::join_on( $booking ) && self::terminal_allowed( $booking );
	}

	/**
	 * Whether the event takes on-site sign-up from its projected code
	 * (#3358): the same switch, with the projected path on.
	 *
	 * @param object $booking Booking row.
	 * @return bool
	 */
	public static function code_join_allowed( object $booking ): bool {
		return self::join_on( $booking ) && self::qr_allowed( $booking );
	}

	/**
	 * Whether the event's on-site sign-up switch is on and a certificate
	 * form is linked to take it, whatever path reads the code.
	 *
	 * @param object $booking Booking row.
	 * @return bool
	 */
	public static function join_on( object $booking ): bool {
		return 1 === (int) ( $booking->checkin_join ?? 0 ) && self::join_form( $booking ) > 0;
	}

	/**
	 * The certificate form the booking's on-site sign-up is made on: the
	 * one linked to it for after the event, as the booking or its calendar
	 * sets it. 0 when none is.
	 *
	 * @param object $booking Booking row.
	 * @return int
	 */
	public static function join_form( object $booking ): int {
		// Another space of an event that keeps one list signs people up on
		// the form of the event's first booking (#3348).
		if ( AudienceEventAttendance::is_follower( $booking ) ) {
			$first = AudienceBookingReader::get_by_id( (int) ( $booking->group_id ?? 0 ) );
			if ( null === $first ) {
				return 0;
			}
			$booking = $first;
		}
		// A later date of a weekly series signs people up on the form of the
		// series' first date, which holds it (#3359).
		if ( AudienceSeriesCertificate::is_member( $booking ) ) {
			$first = AudienceBookingReader::get_by_id( AudienceSeriesCertificate::owner_id( $booking ) );
			return null === $first ? 0 : AudiencePostEventForm::settings( $first )['form_id'];
		}
		return AudiencePostEventForm::settings( $booking )['form_id'];
	}

	/**
	 * Whether a person may check in at the event: anyone, when it is open;
	 * otherwise only someone the booking expects.
	 *
	 * @param object $booking Booking row.
	 * @param int    $user_id The person.
	 * @return bool
	 */
	public static function may_check_in( object $booking, int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( self::is_open( $booking ) ) {
			return true;
		}
		return in_array( $user_id, array_map( 'intval', AudienceBookingReader::get_all_affected_users( (int) ( $booking->id ?? 0 ) ) ), true );
	}
}
