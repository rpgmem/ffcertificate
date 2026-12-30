<?php
/**
 * Audience Presence Events
 *
 * The events a participant's app can show a presence code for (#2742).
 *
 * @package FreeFormCertificate\Audience
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\DateFormatter;
use FreeFormCertificate\Core\SigningKeys;
use FreeFormCertificate\Frontend\CertificateFormTarget;
use FreeFormCertificate\Frontend\CertificateTerminalReadingRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The bookings a user takes part in over the next days, each with a ticket.
 *
 * The app fetches this while online and keeps it, so it can still show a code
 * for the right event offline. The window is {@see self::DAYS_AHEAD} days,
 * the same horizon a terminal's queue has (#2738).
 *
 * @phpstan-import-type AttendanceConfirmation from AudienceAttendanceStatus
 * @phpstan-type PresencePending array{type: string, key: string, title: string, text: string, detail: string, url?: string, closes?: string}
 * @phpstan-type PresenceDay array{date: string, label: string}
 * @phpstan-type PresenceRecorded array{date: string, time: string}
 * @phpstan-type PresenceEvent array{target_type: string, target_id: int, title: string, place: string, date: string, time: string, first_date: string, last_date: string, days: list<PresenceDay>, recorded: list<PresenceRecorded>, expires: int, ticket: string, attendance: string, needs_ticket?: bool, consent?: string, terms?: string, awaiting?: bool}
 */
final class AudiencePresenceEvents {

	/**
	 * How far ahead the list reaches, in days.
	 */
	public const DAYS_AHEAD = 7;

	/**
	 * The user's upcoming events, soonest first.
	 *
	 * @param int $user_id User.
	 * @param int $now     Unix time.
	 * @return list<PresenceEvent>
	 */
	public static function for_user( int $user_id, int $now ): array {
		$today    = wp_date( 'Y-m-d', $now );
		$horizon  = wp_date( 'Y-m-d', $now + self::DAYS_AHEAD * DAY_IN_SECONDS );
		$filter   = array(
			'start_date'     => (string) $today,
			'end_date'       => (string) $horizon,
			'exclude_status' => 'cancelled',
		);
		$bookings = AudienceQueryService::find_user_bookings( $user_id, $filter );
		// An event open to everyone (#2748) is listed for anyone signed in,
		// so a person who is not enrolled can still pick it at a terminal.
		foreach ( AudienceQueryService::find_open_checkin_bookings( $filter ) as $open ) {
			$bookings[] = $open;
		}

		// The attendance each event already has (#2749), from one query: the
		// label, and the days recorded, so the app hides the code of a day
		// already done (#2842).
		// An event that keeps one list reads it for every space (#3348).
		$ids = array();
		foreach ( $bookings as $booking ) {
			$id = (int) ( $booking['id'] ?? 0 );
			if ( $id > 0 ) {
				$ids[ $id ] = AudienceEventAttendance::list_of( (object) $booking );
			}
		}
		$rows   = array() === $ids ? array() : AudienceEventAttendance::per_booking( $ids, AudienceAttendanceReader::for_user( $user_id, array_values( array_unique( $ids ) ) ) );
		$events = array();
		$seen   = array();
		foreach ( $bookings as $booking ) {
			$id = (int) ( $booking['id'] ?? 0 );
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$event       = self::event( $booking, $user_id, $now );
			if ( null === $event ) {
				continue;
			}
			$lines               = $rows[ $id ] ?? array();
			$status              = AudienceAttendanceStatus::of( (object) $booking, $lines );
			$event['attendance'] = null === $status ? '' : $status['label'];
			$event['recorded']   = self::recorded( $lines );
			$events[]            = $event;
		}
		foreach ( self::certificate_forms( $user_id, $now ) as $form ) {
			$events[] = $form;
		}
		usort(
			$events,
			static fn( array $a, array $b ): int => array( $a['first_date'], $a['target_id'] ) <=> array( $b['first_date'], $b['target_id'] )
		);
		return $events;
	}

	/**
	 * The certificate forms a terminal reads that the person may present
	 * (#2893): open over the same horizon, with the terminal on, and passing
	 * the form's deny and allow lists. A form needs no enrolment, so without
	 * this the app had no code to show for it. A form whose certificate the
	 * terminal already issued to the person lists it as recorded, so the app
	 * shows the line instead of a code that has nothing left to do.
	 *
	 * @param int $user_id User.
	 * @param int $now     Unix time.
	 * @return list<PresenceEvent>
	 */
	public static function certificate_forms( int $user_id, int $now ): array {
		$offered = CertificateFormTarget::offered( $now, self::DAYS_AHEAD );
		if ( array() === $offered ) {
			return array();
		}
		$cpf_rf = CertificateFormTarget::person( $user_id )['cpf_rf'];
		$out    = array();
		foreach ( $offered as $form ) {
			if ( ! CertificateFormTarget::lists_person( $form['id'], $cpf_rf ) ) {
				continue;
			}
			$ticket = AudiencePresenceTicket::issue( $user_id, CertificateFormTarget::TYPE, $form['id'], $form['closes'] );
			if ( null === $ticket ) {
				continue;
			}
			$day      = (string) wp_date( 'Y-m-d', $form['opens'] );
			$label    = DateFormatter::format_wallclock_date( $day );
			$label    = '' === $label ? $day : $label;
			$reading  = CertificateTerminalReadingRepository::for_person( $form['id'], $user_id );
			$recorded = null !== $reading && CertificateTerminalReadingRepository::ISSUED === $reading['result']
				? array(
					array(
						'date' => $day,
						'time' => DateFormatter::format_time( $reading['read_at'] ),
					),
				)
				: array();
			$out[]    = array(
				'target_type'  => CertificateFormTarget::TYPE,
				'target_id'    => $form['id'],
				'title'        => $form['title'],
				'place'        => '',
				'date'         => $label,
				'time'         => DateFormatter::format_time( $form['opens'] ) . '–' . DateFormatter::format_time( self::last_minute( $form['closes'] ) ),
				'first_date'   => $day,
				'last_date'    => $day,
				'days'         => array(
					array(
						'date'  => $day,
						'label' => $label,
					),
				),
				'recorded'     => $recorded,
				'expires'      => $form['closes'],
				'ticket'       => SigningKeys::b64( $ticket ),
				'attendance'   => '',
				// The terminal asks for the ticket code before the QR.
				'needs_ticket' => CertificateFormTarget::asks_ticket( $form['id'] ),
				// Showing the QR accepts the form's consent field (#2901).
				'consent'      => CertificateFormTarget::consent_text( $form['id'] ),
				'terms'        => (string) get_privacy_policy_url(),
				// Recorded, but the certificate waits on profile data the
				// person completes on Certificates (#2893).
				'awaiting'     => null !== $reading && CertificateTerminalReadingRepository::AWAITING_DATA === $reading['result'],
			);
		}
		return $out;
	}

	/**
	 * The last minute a form takes readings, for its hours as people read
	 * them. A form open to 23:59 closes at the next midnight, which would
	 * read as "00:00"; a window never spans days, so a closing at midnight
	 * can only be that one (#2893).
	 *
	 * @param int $closes Unix time the form closes.
	 * @return int
	 */
	private static function last_minute( int $closes ): int {
		$local = ( new \DateTimeImmutable( '@' . $closes ) )->setTimezone( wp_timezone() );
		return '00:00' === $local->format( 'H:i' ) ? $closes - MINUTE_IN_SECONDS : $closes;
	}

	/**
	 * What waits for the person in the app (#2749): a confirmation for each
	 * day recorded lately, and each post-event form still open to them.
	 *
	 * Built from what the site already holds and sent with the events, so the
	 * app asks for nothing per item and keeps the list for when it is offline.
	 *
	 * A caller that already holds the person's bookings over a wider window
	 * (the app home, #3129) passes them, and only the ones this list reaches
	 * are kept, so the list is the same whichever way it was read.
	 *
	 * @param int                             $user_id  User.
	 * @param int                             $now      Unix time.
	 * @param list<array<string, mixed>>|null $bookings Bookings from {@see self::bookings_around()}, or null to read them.
	 * @return list<PresencePending>
	 */
	public static function pending( int $user_id, int $now, ?array $bookings = null ): array {
		$since    = self::pending_since( $now );
		$today    = (string) wp_date( 'Y-m-d', $now );
		$bookings = null === $bookings
			? AudienceQueryService::find_user_bookings(
				$user_id,
				array(
					'start_date'     => $since,
					'end_date'       => $today,
					'exclude_status' => 'cancelled',
				)
			)
			: self::within( $bookings, $since, $today );

		$items = AudienceAttendanceStatus::confirmations( $user_id, $bookings, $now );
		foreach ( $bookings as $booking ) {
			$form = AudiencePostEventPending::for_user( (object) $booking, $user_id, $now );
			if ( null === $form ) {
				continue;
			}
			$items[] = array(
				'type'   => 'form',
				'key'    => 'form:' . (int) $booking['id'],
				'title'  => AudienceAttendanceStatus::title( $booking ),
				/* translators: %s: date the form closes */
				'text'   => sprintf( __( 'Post-event form · until %s', 'ffcertificate' ), $form['closes_label'] ),
				'detail' => '' === $form['form_title'] ? AudienceAttendanceStatus::title( $booking ) : $form['form_title'],
				'url'    => $form['url'],
				// The closing date alone, for a line that names the event (site-pwa#23).
				'closes' => $form['closes_label'],
			);
		}
		return $items;
	}

	/**
	 * The person's bookings from the first day {@see self::pending()} reaches
	 * to the last day the upcoming list reaches, in one read, for a screen
	 * that shows both (the app home, #3129). Same rows and order as
	 * {@see AudienceQueryService::find_user_bookings()}.
	 *
	 * @param int $user_id User.
	 * @param int $now     Unix time.
	 * @return list<array<string, mixed>>
	 */
	public static function bookings_around( int $user_id, int $now ): array {
		return AudienceQueryService::find_user_bookings(
			$user_id,
			array(
				'start_date'     => self::pending_since( $now ),
				'end_date'       => (string) wp_date( 'Y-m-d', $now + self::DAYS_AHEAD * DAY_IN_SECONDS ),
				'exclude_status' => 'cancelled',
			)
		);
	}

	/**
	 * The bookings that reach into a range of days, by the rule the query's
	 * date filter applies: the last day (its end date, or its date) on or
	 * after `$from`, the first day on or before `$to`. Order is kept.
	 *
	 * @param list<array<string, mixed>> $bookings Booking rows.
	 * @param string                     $from     First day, Y-m-d.
	 * @param string                     $to       Last day, Y-m-d.
	 * @return list<array<string, mixed>>
	 */
	public static function within( array $bookings, string $from, string $to ): array {
		$out = array();
		foreach ( $bookings as $booking ) {
			$first = (string) ( $booking['booking_date'] ?? '' );
			$last  = isset( $booking['end_date'] ) ? (string) $booking['end_date'] : $first;
			if ( $last >= $from && $first <= $to ) {
				$out[] = $booking;
			}
		}
		return $out;
	}

	/**
	 * The first day a pending item can come from: a post-event form stays
	 * open up to the longest window after its event.
	 *
	 * @param int $now Unix time.
	 */
	private static function pending_since( int $now ): string {
		return (string) wp_date( 'Y-m-d', $now - ( AudiencePostEventForm::MAX_WINDOW_DAYS + 1 ) * DAY_IN_SECONDS );
	}

	/**
	 * The days a person was recorded on, each once, with the time of the
	 * first reading that day in the site's format.
	 *
	 * A day waiting on its check-out (#2974) is not recorded yet, so the app
	 * keeps its code for the check-out.
	 *
	 * @param list<array{date: string, checked_at: int, method: string, complete?: bool}> $lines The person's rows, oldest first.
	 * @return list<PresenceRecorded>
	 */
	private static function recorded( array $lines ): array {
		$days = array();
		foreach ( $lines as $line ) {
			$date = (string) $line['date'];
			if ( '' === $date || isset( $days[ $date ] ) || ! ( $line['complete'] ?? true ) ) {
				continue;
			}
			$days[ $date ] = array(
				'date' => $date,
				'time' => DateFormatter::format_time( (int) $line['checked_at'] ),
			);
		}
		return array_values( $days );
	}

	/**
	 * One booking as the app shows it, or null when no ticket can be signed
	 * for it or it has already ended.
	 *
	 * @param array<string, mixed> $booking Booking row.
	 * @param int                  $user_id User.
	 * @param int                  $now     Unix time.
	 * @return PresenceEvent|null
	 */
	public static function event( array $booking, int $user_id, int $now ): ?array {
		$id    = (int) ( $booking['id'] ?? 0 );
		$first = (string) ( $booking['booking_date'] ?? '' );
		$last  = (string) ( $booking['end_date'] ?? '' );
		$last  = '' === $last ? $first : $last;
		if ( $id <= 0 || '' === $first ) {
			return null;
		}
		$row     = (object) $booking;
		$expires = AudienceCheckinWindowWriter::auto_close_at( $row, $last );
		if ( $expires <= $now ) {
			return null;
		}
		$ticket = AudiencePresenceTicket::issue( $user_id, AudienceAttendanceTarget::TYPE, $id, $expires );
		if ( null === $ticket ) {
			return null;
		}

		$wallclock = static function ( string $date ): string {
			$formatted = DateFormatter::format_wallclock_date( $date );
			return '' === $formatted ? $date : $formatted;
		};
		$time      = static function ( string $value ): string {
			$formatted = DateFormatter::format_wallclock_time( $value );
			return '' === $formatted ? substr( $value, 0, 5 ) : $formatted;
		};
		$title     = trim( (string) ( $booking['description'] ?? '' ) );

		return array(
			'target_type' => AudienceAttendanceTarget::TYPE,
			'target_id'   => $id,
			'title'       => '' === $title ? (string) ( $booking['schedule_name'] ?? '' ) : $title,
			'place'       => (string) ( $booking['environment_name'] ?? '' ),
			'date'        => AudienceBookingRules::date_label( $first, $last === $first ? null : $last, $wallclock ),
			'time'        => ! empty( $booking['is_all_day'] ) ? __( 'All day', 'ffcertificate' ) : AudienceBookingRules::time_label(
				(string) ( $booking['start_time'] ?? '' ),
				(string) ( $booking['end_time'] ?? '' ),
				AudienceBookingRules::is_span( $row ),
				$time
			),
			'first_date'  => $first,
			'last_date'   => $last,
			// The days the event counts, so the app shows the code on those
			// days only (#2842).
			'days'        => array_map(
				static fn( string $day ): array => array(
					'date'  => $day,
					'label' => $wallclock( $day ),
				),
				AudienceAttendanceRule::counted_days( $row )
			),
			'recorded'    => array(),
			'expires'     => $expires,
			'ticket'      => SigningKeys::b64( $ticket ),
			'attendance'  => '',
		);
	}
}
