<?php
/**
 * Audience Terminal Join Presence
 *
 * What a sign-up at the event from the terminal's code does to the booking
 * (#2968).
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
 * Records presence on a booking for a person who signed up from its
 * terminal's code, and admits them to it when they were not enrolled.
 *
 * The certificate form the booking links to is the sign-up; once it issued
 * its certificate, the submission pipeline fires
 * {@see \FreeFormCertificate\Frontend\Submission\TerminalJoinAccount::SUBMITTED_ACTION}
 * and this answers it. The pass that opened the form proves the phone read
 * the terminal at the event, so the attendance is recorded as a terminal's.
 * The booking's own rules still hold: its sign-up switch, a day it counts
 * and an open check-in window.
 */
final class AudienceTerminalJoinPresence {

	/**
	 * The pass's name for an audience booking.
	 */
	private const TYPE = 'audience_booking';

	/**
	 * Listen to the submission pipeline. Priority 10, five arguments: the
	 * hook passes the target, the person, the terminal and the submission.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( \FreeFormCertificate\Frontend\Submission\TerminalJoinAccount::SUBMITTED_ACTION, array( self::class, 'on_submitted' ), 10, 5 );
	}

	/**
	 * Answer the action: record presence for a booking's sign-up.
	 *
	 * @param mixed $target_type   Target type.
	 * @param mixed $target_id     Target id.
	 * @param mixed $user_id       The person.
	 * @param mixed $terminal_id   The terminal whose code opened the form.
	 * @param mixed $submission_id The certificate.
	 * @return void
	 */
	public static function on_submitted( $target_type, $target_id, $user_id, $terminal_id, $submission_id ): void {
		unset( $submission_id );
		if ( self::TYPE !== $target_type ) {
			return;
		}
		if ( 'refused' === self::record( (int) $target_id, (int) $user_id, time(), (int) $terminal_id > 0 ) ) {
			\FreeFormCertificate\Core\TerminalJoinRefusals::record( 'booking_refused', array( 'booking_id' => (int) $target_id ) );
		}
	}

	/**
	 * Record a sign-up's presence on a booking.
	 *
	 * A sign-up from the projected code (#3358) carries no terminal: it is
	 * held to the projected path and recorded as a QR check-in.
	 *
	 * @param int  $booking_id    Booking.
	 * @param int  $user_id       The person.
	 * @param int  $now           Unix time.
	 * @param bool $from_terminal Whether a terminal's code opened the form; false for the projected code.
	 * @return string `recorded`, `already`, `admitted` (recorded after enrolling the person) or why nothing was: `refused`, `failed`.
	 */
	public static function record( int $booking_id, int $user_id, int $now, bool $from_terminal = true ): string {
		$booking = AudienceBookingReader::get_by_id( $booking_id );
		$day     = (string) wp_date( 'Y-m-d', $now );
		if ( $user_id <= 0 || null === $booking || 'active' !== ( $booking->status ?? '' )
			|| ! ( $from_terminal ? AudienceCheckinPolicy::join_allowed( $booking ) : AudienceCheckinPolicy::code_join_allowed( $booking ) )
			|| ! in_array( $day, AudienceAttendanceRule::counted_days( $booking ), true )
			|| null === AudienceCheckinWindowReader::covering( $booking_id, $day, $now ) ) {
			return 'refused';
		}

		// Signing up at the event is enrolling in it: the person is then on
		// the booking like everyone else, and the attendance rules and the
		// post-event invitation count them.
		// An event that keeps one list enrols on its first booking, whose
		// list and form count the person (#3348).
		$admitted = false;
		$enrol_on = AudienceEventAttendance::list_of( $booking );
		if ( ! in_array( $user_id, array_map( 'intval', AudienceBookingReader::get_all_affected_users( $enrol_on ) ), true ) ) {
			if ( ! AudienceBookingWriter::add_booking_user( $enrol_on, $user_id ) ) {
				return 'failed';
			}
			$admitted = true;
		}

		// A sign-up is a check-in: the day then waits on its check-out (#2974).
		$status = AudienceAttendanceWriter::record( $enrol_on, $user_id, $day, $from_terminal ? AudienceAttendanceWriter::METHOD_TERMINAL : AudienceAttendanceWriter::METHOD_QR, null, $now, AudienceCheckoutPolicy::required( $booking ), '', AudienceEventAttendance::entry_of( $booking ) );
		if ( AudienceAttendanceWriter::FAILED === $status ) {
			return 'failed';
		}
		if ( AudienceAttendanceWriter::ALREADY === $status ) {
			return 'already';
		}
		return $admitted ? 'admitted' : 'recorded';
	}
}
