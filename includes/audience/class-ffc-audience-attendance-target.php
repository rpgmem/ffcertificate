<?php
/**
 * Audience Attendance Target
 *
 * The audience booking as an attendance target (#2740): what
 * {@see \FreeFormCertificate\Core\Attendance::record()} calls for the type
 * `audience_booking`, so a caller outside this module — the self-service
 * terminal — records attendance without knowing the audience tables.
 *
 * It is also what a terminal reads for a booking (#2890): its windows, what
 * the screen shows and what a reading means. The rules are the ones #2745
 * and #2746 set for bookings; they moved here from the terminal code so the
 * terminal can hold a target of another type beside them.
 *
 * @package FreeFormCertificate\Audience
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\CheckoutRule;
use FreeFormCertificate\Core\DateFormatter;
use FreeFormCertificate\Core\TerminalTargetInterface;
use FreeFormCertificate\Core\TerminalVerdict;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records attendance at an audience booking, and reads one at a terminal.
 *
 * @phpstan-import-type Verdict from \FreeFormCertificate\Core\TerminalVerdict
 * @phpstan-import-type TerminalWindow from \FreeFormCertificate\Core\TerminalTargetInterface
 * @phpstan-import-type TerminalEntry from \FreeFormCertificate\Core\TerminalTargetInterface
 * @phpstan-import-type TerminalReading from \FreeFormCertificate\Core\TerminalTargetInterface
 * @phpstan-import-type TerminalCheckouts from \FreeFormCertificate\Core\TerminalTargetInterface
 */
final class AudienceAttendanceTarget implements TerminalTargetInterface {

	/**
	 * Target type id.
	 *
	 * @var string
	 */
	public const TYPE = 'audience_booking';

	/**
	 * Target type id.
	 *
	 * @return string
	 */
	public function type(): string {
		return self::TYPE;
	}

	/**
	 * Record a person present at a booking, on the site-local day of the
	 * reading.
	 *
	 * The day comes from the reading's own time in the site's timezone, so a
	 * reading synced after midnight still lands on the day it was taken. The
	 * table's unique key on booking, person and day is what makes every path
	 * — projected QR, by hand, terminal — count a person once a day.
	 *
	 * @param int      $target_id  Booking id.
	 * @param int      $user_id    The person.
	 * @param int      $checked_at Unix UTC seconds of the reading.
	 * @param string   $method     One of {@see \FreeFormCertificate\Core\Attendance::METHODS}.
	 * @param int|null $marked_by  The operator, for a mark by hand.
	 * @return string
	 */
	public function record( int $target_id, int $user_id, int $checked_at, string $method, ?int $marked_by ): string {
		$day     = wp_date( 'Y-m-d', $checked_at );
		$booking = AudienceBookingReader::get_by_id( $target_id );
		// An event that keeps one list records every space there (#3348).
		$list  = null === $booking ? $target_id : AudienceEventAttendance::list_of( $booking );
		$entry = null === $booking ? null : AudienceEventAttendance::entry_of( $booking );

		return AudienceAttendanceWriter::record( $list, $user_id, false === $day ? '' : $day, $method, $marked_by, $checked_at, false, '', $entry );
	}

	/**
	 * One window per counted day of an active booking: from that day's
	 * planned open to its automatic close (#2746).
	 *
	 * @param int $target_id Booking id.
	 * @return list<TerminalWindow>
	 */
	public function terminal_windows( int $target_id ): array {
		$booking = self::active_booking( $target_id );
		if ( null === $booking ) {
			return array();
		}
		$out = array();
		foreach ( AudienceAttendanceRule::counted_days( $booking ) as $date ) {
			$out[] = array(
				'date'   => $date,
				'opens'  => AudienceCheckinWindowWriter::planned_open_at( $booking, $date ),
				'closes' => AudienceCheckinWindowWriter::auto_close_at( $booking, $date ),
			);
		}
		return $out;
	}

	/**
	 * When the booking's last day ends.
	 *
	 * @param int $target_id Booking id.
	 * @return int|null
	 */
	public function terminal_ends_at( int $target_id ): ?int {
		return AudienceTerminalPairing::booking_end( $target_id );
	}

	/**
	 * The form a person without the app signs up on from the terminal
	 * (#2968): the certificate form linked to the booking, while its
	 * "Accepts on-site sign-up" switch is on.
	 *
	 * @param int $target_id Booking id.
	 * @return int
	 */
	public function terminal_join_form( int $target_id ): int {
		$booking = AudienceBookingReader::get_by_id( $target_id );
		if ( null === $booking || ! AudienceCheckinPolicy::join_allowed( $booking ) ) {
			return 0;
		}
		return AudienceCheckinPolicy::join_form( $booking );
	}

	/**
	 * Why the booking offers no on-site sign-up (#2968): no certificate form
	 * is linked to it, which is what the sign-up is. A booking whose switch
	 * is off by choice needs no note.
	 *
	 * @param int $target_id Booking id.
	 * @return string
	 */
	public function terminal_join_note( int $target_id ): string {
		$booking = AudienceBookingReader::get_by_id( $target_id );
		if ( null === $booking || AudienceCheckinPolicy::join_form( $booking ) > 0 ) {
			return '';
		}
		return __( 'No certificate form is linked to this event, so the terminal offers no sign-up for people without the app.', 'ffcertificate' );
	}

	/**
	 * None: a booking is offered by its environment, with the place and the
	 * hours the terminal module lists itself.
	 *
	 * @param int $now  Unix time.
	 * @param int $days How many days ahead.
	 * @return list<array{id: int, title: string, location_ids: list<string>, opens: int, closes: int}>
	 */
	public function terminal_offered( int $now, int $days ): array {
		return array();
	}

	/**
	 * Whether the booking counts a day only once the person checks out.
	 *
	 * @param int $target_id Booking id.
	 * @return bool
	 */
	public function terminal_requires_checkout( int $target_id ): bool {
		$booking = AudienceBookingReader::get_by_id( $target_id );
		return null !== $booking && AudienceCheckoutPolicy::required( $booking );
	}

	/**
	 * Whether the days the person was present, with the day a sign-up
	 * records, meet the booking's attendance rule (#3231). A booking that
	 * cannot be read completes nothing, so the sign-up issues no
	 * certificate in its name.
	 *
	 * @param int $target_id Booking id.
	 * @param int $user_id   The person, or 0 when not known yet.
	 * @param int $now       Unix time of the sign-up.
	 * @return bool
	 */
	public function terminal_join_completes_attendance( int $target_id, int $user_id, int $now ): bool {
		$booking = AudienceBookingReader::get_by_id( $target_id );
		// A weekly series issues one certificate, after its last date (#3359):
		// a sign-up at any of its dates is a check-in.
		if ( null === $booking || (int) ( $booking->series_id ?? 0 ) > 0 ) {
			return false;
		}
		$days   = $user_id > 0 ? AudienceAttendanceReader::days_present( AudienceEventAttendance::list_of( $booking ), $user_id ) : array();
		$days[] = (string) wp_date( 'Y-m-d', $now );
		return AudienceAttendanceRule::satisfied_by( $booking, $days );
	}

	/**
	 * Where an on-site sign-up must be read (#3233), the first found: the
	 * location the terminal that showed the code is paired to, since the
	 * code was on that screen; the areas of the check-in window covering
	 * the moment, which the projected QR check-in asks for; the location of
	 * the booking's environment. None leaves the form's own rule.
	 *
	 * @param int $target_id   Booking id.
	 * @param int $terminal_id The terminal that showed the code.
	 * @param int $now         Unix time.
	 * @return list<string>
	 */
	public function terminal_join_areas( int $target_id, int $terminal_id, int $now ): array {
		$terminal = $terminal_id > 0 ? AudienceTerminalReader::terminal( $terminal_id ) : null;
		if ( null !== $terminal && '' !== $terminal['location_id'] ) {
			return array( $terminal['location_id'] );
		}

		$window = AudienceCheckinWindowReader::covering( $target_id, (string) wp_date( 'Y-m-d', $now ), $now );
		if ( null !== $window && array() !== $window['geofence_locations'] ) {
			return $window['geofence_locations'];
		}

		$booking     = AudienceBookingReader::get_by_id( $target_id );
		$environment = null === $booking ? null : AudienceEnvironmentRepository::get_by_id( (int) ( $booking->environment_id ?? 0 ) );
		$location    = null === $environment ? '' : (string) ( $environment->location_id ?? '' );
		return '' === $location ? array() : array( $location );
	}

	/**
	 * Who owes a check-out on one day of the booking, and who checked out
	 * (#2974). Readings that never needed one, from a day the booking did
	 * not yet require it, are in neither list.
	 *
	 * @param int   $target_id Booking id.
	 * @param array $window    One of the booking's windows.
	 * @phpstan-param TerminalWindow $window
	 * @return TerminalCheckouts
	 */
	public function terminal_checkouts( int $target_id, array $window ): array {
		$out     = array(
			'required' => false,
			'pending'  => array(),
			'done'     => array(),
		);
		$booking = AudienceBookingReader::get_by_id( $target_id );
		if ( null === $booking || ! AudienceCheckoutPolicy::required( $booking ) ) {
			return $out;
		}
		$out['required'] = true;
		foreach ( AudienceAttendanceReader::for_day( AudienceEventAttendance::list_of( $booking ), $window['date'] ) as $row ) {
			if ( null === $row['user_id'] || ! $row['checkout_due'] ) {
				continue;
			}
			if ( null === $row['checked_out_at'] ) {
				$out['pending'][] = array(
					'user_id' => $row['user_id'],
					'since'   => $row['checked_at'],
				);
				continue;
			}
			$out['done'][] = array(
				'user_id' => $row['user_id'],
				'since'   => $row['checked_at'],
				'at'      => $row['checked_out_at'],
			);
		}
		return $out;
	}

	/**
	 * A booking whose Check-in tab turned the terminal path off is refused.
	 *
	 * @param int $target_id Booking id.
	 * @return \WP_Error|null
	 */
	public function terminal_queue_error( int $target_id ): ?\WP_Error {
		$booking = AudienceBookingReader::get_by_id( $target_id );
		if ( null !== $booking && ! AudienceCheckinPolicy::terminal_allowed( $booking ) ) {
			return new \WP_Error( 'ffc_terminal_path_off', __( 'One of these events does not take check-in at a terminal. Turn the terminal path on in its Check-in tab, or leave it out.', 'ffcertificate' ), array( 'status' => 400 ) );
		}
		return null;
	}

	/**
	 * The booking's description, or "Event #id".
	 *
	 * @param int $target_id Booking id.
	 * @return string
	 */
	public function terminal_title( int $target_id ): string {
		$booking = AudienceBookingReader::get_by_id( $target_id );
		$title   = null === $booking ? '' : trim( (string) ( $booking->description ?? '' ) );
		/* translators: %d: event id */
		return '' !== $title ? $title : sprintf( __( 'Event #%d', 'ffcertificate' ), $target_id );
	}

	/**
	 * What the terminal shows for one day of the booking: the window an
	 * operator opened, when there is one today, and today's counter (#2780).
	 *
	 * @param int   $target_id Booking id.
	 * @param array $window    One of {@see self::terminal_windows()}.
	 * @param int   $now       Unix time.
	 * @phpstan-param TerminalWindow $window
	 * @return TerminalEntry
	 */
	public function terminal_entry( int $target_id, array $window, int $now ): array {
		$booking = AudienceBookingReader::get_by_id( $target_id );
		$today   = (string) wp_date( 'Y-m-d', $now ) === $window['date'];
		$open    = $today ? AudienceCheckinWindowReader::covering( $target_id, $window['date'], $now ) : null;
		$closes  = null === $open ? $window['closes'] : ( null === $open['closed_at'] ? $open['closes_at'] : min( $open['closed_at'], $open['closes_at'] ) );
		return array(
			'title'    => $this->terminal_title( $target_id ),
			'place'    => null === $booking ? '' : (string) ( $booking->environment_name ?? '' ),
			'hours'    => null === $booking ? '' : self::hours( $booking, $window['date'] ),
			'open'     => null !== $open,
			'closes'   => $closes,
			'present'  => $today ? count( array_unique( array_column( AudienceAttendanceReader::for_day( null === $booking ? $target_id : AudienceEventAttendance::list_of( $booking ), $window['date'] ), 'user_id' ) ) ) : 0,
			'enrolled' => $today ? count( AudiencePostEventForm::participants( $target_id ) ) : 0,
		);
	}

	/**
	 * What one reading means for the booking (#2745):
	 *
	 * 1. the booking runs today and takes check-in at a terminal;
	 * 2. its check-in window is open;
	 * 3. the person is on the booking, or carries the site's ticket for it;
	 * 4. nobody recorded them today already.
	 *
	 * The window's geofence does not apply: the terminal stands at the
	 * entrance, and that is the point of it.
	 *
	 * @param int   $target_id Booking id.
	 * @param array $reading   The reading.
	 * @phpstan-param TerminalReading $reading
	 * @return Verdict
	 */
	public function terminal_read( int $target_id, array $reading ): array {
		$user_id = $reading['user_id'];
		$name    = $reading['name'];
		$ticket  = $reading['ticket'];
		$at      = $reading['at'];
		$booking = AudienceBookingReader::get_by_id( $target_id );
		$day     = (string) wp_date( 'Y-m-d', $at );
		if ( null === $booking || 'active' !== ( $booking->status ?? '' ) || ! in_array( $day, AudienceAttendanceRule::counted_days( $booking ), true ) ) {
			return TerminalVerdict::refused( 'ffc_terminal_not_today', __( 'This event has no check-in today.', 'ffcertificate' ) );
		}

		if ( ! AudienceCheckinPolicy::terminal_allowed( $booking ) ) {
			return TerminalVerdict::refused( 'ffc_terminal_path_off', __( 'This event does not take check-in at a terminal. Speak to the organiser.', 'ffcertificate' ) );
		}

		if ( null === AudienceCheckinWindowReader::covering( $target_id, $day, $at ) ) {
			return ! AudienceCheckinWindowReader::opened_by( $target_id, $day, $at )
				? TerminalVerdict::refused( 'ffc_terminal_window_not_open', __( 'Check-in for this event has not opened yet. Wait for the organiser to open it.', 'ffcertificate' ) )
				: TerminalVerdict::refused( 'ffc_terminal_window_closed', __( 'Check-in for this event has closed. Speak to the organiser.', 'ffcertificate' ) );
		}

		if ( ! $ticket && ! AudienceCheckinPolicy::may_check_in( $booking, $user_id ) ) {
			return TerminalVerdict::refused( 'ffc_terminal_not_enrolled', __( 'This person is not enrolled in this event. Speak to the organiser.', 'ffcertificate' ) );
		}

		// An event that keeps one list reads and writes it, whatever space's
		// terminal took the reading, naming the space (#3348).
		$list     = AudienceEventAttendance::list_of( $booking );
		$entry    = AudienceEventAttendance::entry_of( $booking );
		$checkout = AudienceCheckoutPolicy::required( $booking );
		foreach ( AudienceAttendanceReader::for_day( $list, $day ) as $row ) {
			if ( $row['user_id'] !== $user_id ) {
				continue;
			}
			// The second reading of a day that waits on its check-out is the
			// check-out (#2974): the QR is all it needs.
			if ( $checkout && $row['checkout_due'] && null === $row['checked_out_at'] ) {
				return self::check_out( $booking, $day, $row['checked_at'], $user_id, $name, $at );
			}
			return array(
				'status'  => TerminalVerdict::ALREADY,
				'code'    => 'ffc_terminal_already',
				'message' => $checkout
					/* translators: %s: the time the check-out was recorded */
					? sprintf( __( 'Attendance for the day is already complete, with the check-out at %s.', 'ffcertificate' ), DateFormatter::format_time( (int) ( $row['checked_out_at'] ?? $row['checked_at'] ) ) )
					/* translators: %s: the time attendance was recorded */
					: sprintf( __( 'Attendance already recorded at %s.', 'ffcertificate' ), DateFormatter::format_time( (int) $row['checked_at'] ) ),
				'name'    => $name,
			);
		}

		if ( $checkout ) {
			$status = AudienceAttendanceWriter::record( $list, $user_id, $day, AudienceAttendanceWriter::METHOD_TERMINAL, null, $at, true, '', $entry );
			if ( AudienceAttendanceWriter::FAILED === $status ) {
				return TerminalVerdict::refused( 'ffc_terminal_failed', __( 'The attendance could not be saved. Show the code again.', 'ffcertificate' ) );
			}
			return array(
				'status'  => TerminalVerdict::RECORDED,
				'code'    => 'ffc_terminal_checked_in',
				/* translators: %s: the time the check-out opens */
				'message' => sprintf( __( 'Come back to the terminal for the check-out, from %s.', 'ffcertificate' ), DateFormatter::format_time( max( $at, AudienceCheckoutPolicy::opens_at( $booking, $day, $at ) ) ) ),
				'name'    => $name,
				'open'    => AudienceCheckinPolicy::is_open( $booking ) && ! in_array( $user_id, AudiencePostEventForm::participants( $target_id ), true ),
				'time'    => DateFormatter::format_time( $at ),
			);
		}

		$status = AudienceAttendanceWriter::record( $list, $user_id, $day, AudienceAttendanceWriter::METHOD_TERMINAL, null, $at, false, '', $entry );
		if ( AudienceAttendanceWriter::FAILED === $status ) {
			return TerminalVerdict::refused( 'ffc_terminal_failed', __( 'The attendance could not be saved. Show the code again.', 'ffcertificate' ) );
		}

		$already = AudienceAttendanceWriter::ALREADY === $status;
		return array(
			'status'  => $already ? TerminalVerdict::ALREADY : TerminalVerdict::RECORDED,
			'code'    => $already ? 'ffc_terminal_already' : 'ffc_terminal_recorded',
			'message' => $already ? __( 'Attendance already recorded.', 'ffcertificate' ) : __( 'Attendance recorded.', 'ffcertificate' ),
			'name'    => $name,
			// Recorded only because the event is open to everyone (#2748):
			// the terminal says so, as the organiser's list does (#2780).
			'open'    => AudienceCheckinPolicy::is_open( $booking ) && ! in_array( $user_id, AudiencePostEventForm::participants( $target_id ), true ),
			'time'    => DateFormatter::format_time( $at ),
		);
	}

	/**
	 * A reading that checks a person out of one day of a booking (#2974).
	 *
	 * @param object $booking       Booking row.
	 * @param string $day           Day (Y-m-d).
	 * @param int    $checked_in_at When the person checked in.
	 * @param int    $user_id       The person.
	 * @param string $name          The person's name, as the terminal shows it.
	 * @param int    $at            Unix time of the reading.
	 * @return Verdict
	 */
	private static function check_out( object $booking, string $day, int $checked_in_at, int $user_id, string $name, int $at ): array {
		$state = AudienceCheckoutPolicy::verdict( $booking, $day, $checked_in_at, $at );
		if ( CheckoutRule::EARLY === $state ) {
			return array(
				'status'  => TerminalVerdict::PENDING,
				'code'    => 'ffc_terminal_checkout_early',
				'message' => sprintf(
					/* translators: 1: the time the person checked in, 2: the time the check-out opens */
					__( 'Checked in at %1$s. The check-out opens at %2$s.', 'ffcertificate' ),
					DateFormatter::format_time( $checked_in_at ),
					DateFormatter::format_time( AudienceCheckoutPolicy::opens_at( $booking, $day, $checked_in_at ) )
				),
				'name'    => $name,
			);
		}
		if ( CheckoutRule::LATE === $state ) {
			return TerminalVerdict::refused( 'ffc_terminal_checkout_closed', __( 'The check-out for today has closed. Speak to the organiser.', 'ffcertificate' ) );
		}

		$status = AudienceAttendanceWriter::check_out( AudienceEventAttendance::list_of( $booking ), $user_id, $day, AudienceAttendanceWriter::METHOD_TERMINAL, null, $at );
		if ( AudienceAttendanceWriter::FAILED === $status ) {
			return TerminalVerdict::refused( 'ffc_terminal_failed', __( 'The attendance could not be saved. Show the code again.', 'ffcertificate' ) );
		}
		return array(
			'status'  => AudienceAttendanceWriter::ALREADY === $status ? TerminalVerdict::ALREADY : TerminalVerdict::RECORDED,
			'code'    => AudienceAttendanceWriter::ALREADY === $status ? 'ffc_terminal_already' : 'ffc_terminal_checked_out',
			'message' => __( 'Attendance for the day is complete.', 'ffcertificate' ),
			'name'    => $name,
			'time'    => DateFormatter::format_time( $at ),
		);
	}

	/**
	 * An active booking, or null.
	 *
	 * @param int $booking_id Booking.
	 * @return object|null
	 */
	private static function active_booking( int $booking_id ): ?object {
		$booking = AudienceBookingReader::get_by_id( $booking_id );
		return null !== $booking && 'active' === ( $booking->status ?? '' ) ? $booking : null;
	}

	/**
	 * The day's hours, as the terminal shows them.
	 *
	 * @param object $booking Booking.
	 * @param string $date    Day.
	 * @return string
	 */
	private static function hours( object $booking, string $date ): string {
		if ( ! empty( $booking->is_all_day ) ) {
			return __( 'All day', 'ffcertificate' );
		}
		$times = AudienceBookingRules::stored_day_times( $booking, $date );
		$start = DateFormatter::format_wallclock_time( $times['start_time'] . ':00' );
		$end   = DateFormatter::format_wallclock_time( $times['end_time'] . ':00' );
		return '' === $start ? '' : ( '' === $end ? $start : $start . '–' . $end );
	}
}
