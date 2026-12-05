<?php
/**
 * UserCalendarFile
 *
 * The .ics behind the app's "Add to calendar" button on a Calendar card
 * (#3160): one appointment or one event booking of the signed-in person.
 *
 * @package FreeFormCertificate\API
 * @since   7.2.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\API;

use FreeFormCertificate\Audience\AudienceBookingRules;
use FreeFormCertificate\Audience\AudienceQueryService;
use FreeFormCertificate\Core\RequestInput;
use FreeFormCertificate\Repositories\AppointmentRepository;
use FreeFormCertificate\Repositories\CalendarRepository;
use FreeFormCertificate\Scheduling\IcsGenerator;
use FreeFormCertificate\SelfScheduling\AppointmentEmailHandler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `admin-post.php?action=ffc_user_calendar_ics&kind=<kind>&id=<id>`.
 *
 * Logged-in only, as `RecruitmentCallIcs` is: there is no
 * `admin_post_nopriv_` variant, the nonce is bound to the kind and the id,
 * and the record must belong to {@see get_current_user_id()}, never to an
 * id the request names. A link is a navigation, not a script download, so
 * an installed app on iOS opens the calendar instead of saving a blob.
 *
 * The UIDs are the dashboard export's (`ffc-apt-<id>`, `ffc-booking-<id>`),
 * so a file imported from both places updates one event.
 */
final class UserCalendarFile {

	/** The `admin-post.php` action. */
	public const ACTION = 'ffc_user_calendar_ics';

	/** An appointment of a personal calendar. */
	public const KIND_APPOINTMENT = 'appointment';

	/** A booking of an audience calendar. */
	public const KIND_BOOKING = 'booking';

	/**
	 * Register the handler on `admin_post_*`, the hook WordPress fires for a
	 * signed-in request to `admin-post.php`; priority 10, the only callback.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * The nonce action of one record.
	 *
	 * @param string $kind One of the KIND_* constants.
	 * @param int    $id   Record id.
	 * @return string
	 */
	public static function nonce_action( string $kind, int $id ): string {
		return self::ACTION . '_' . $kind . '_' . $id;
	}

	/**
	 * The download link of one record, with its nonce.
	 *
	 * @param string $kind One of the KIND_* constants.
	 * @param int    $id   Record id.
	 * @return string
	 */
	public static function url( string $kind, int $id ): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'kind'     => $kind,
				'id'       => $id,
				'_wpnonce' => wp_create_nonce( self::nonce_action( $kind, $id ) ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Send the file, or refuse: 403 for a missing or wrong nonce, 404 for a
	 * record that is not the user's, is cancelled or does not exist, one
	 * answer for the three so the response does not say which ids exist.
	 *
	 * @return void
	 */
	public static function handle(): void {
		$kind  = RequestInput::get_get_string( 'kind' );
		$id    = absint( RequestInput::get_get_string( 'id' ) );
		$nonce = RequestInput::get_get_string( '_wpnonce' );

		if ( $id <= 0 || ! in_array( $kind, array( self::KIND_APPOINTMENT, self::KIND_BOOKING ), true ) || ! wp_verify_nonce( $nonce, self::nonce_action( $kind, $id ) ) ) {
			wp_die( esc_html__( 'This calendar link is not valid.', 'ffcertificate' ), '', array( 'response' => 403 ) );
		}

		$ics = self::build( $kind, $id, (int) get_current_user_id() );
		if ( null === $ics ) {
			wp_die( esc_html__( 'This booking is not available.', 'ffcertificate' ), '', array( 'response' => 404 ) );
		}

		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $kind . '-' . $id . '.ics"' );
		echo $ics; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- an iCalendar file, not HTML; every text value is escaped by IcsGenerator.
		exit;
	}

	/**
	 * The iCalendar body of a record the user owns, or null.
	 *
	 * @param string $kind    One of the KIND_* constants.
	 * @param int    $id      Record id.
	 * @param int    $user_id The requesting user.
	 * @return string|null
	 */
	public static function build( string $kind, int $id, int $user_id ): ?string {
		if ( $id <= 0 || $user_id <= 0 ) {
			return null;
		}
		if ( self::KIND_APPOINTMENT === $kind ) {
			return self::appointment( $id, $user_id );
		}
		if ( self::KIND_BOOKING === $kind ) {
			return self::booking( $id, $user_id );
		}
		return null;
	}

	/**
	 * A confirmed appointment of the user, as the confirmation e-mail
	 * attaches it.
	 *
	 * @param int $id      Appointment id.
	 * @param int $user_id User.
	 * @return string|null
	 */
	private static function appointment( int $id, int $user_id ): ?string {
		$appointment = ( new AppointmentRepository() )->findById( $id );
		if ( ! is_array( $appointment ) || (int) ( $appointment['user_id'] ?? 0 ) !== $user_id ) {
			return null;
		}
		$calendar = ( new CalendarRepository() )->findById( (int) ( $appointment['calendar_id'] ?? 0 ) );
		return self::appointment_file( $appointment, is_array( $calendar ) ? $calendar : array(), $user_id );
	}

	/**
	 * The file of an appointment already read, or null when it is not the
	 * user's or not confirmed.
	 *
	 * @param array<string, mixed> $appointment Appointment row.
	 * @param array<string, mixed> $calendar    Its calendar row, or empty.
	 * @param int                  $user_id     The requesting user.
	 * @return string|null
	 */
	public static function appointment_file( array $appointment, array $calendar, int $user_id ): ?string {
		if ( $user_id <= 0 || (int) ( $appointment['user_id'] ?? 0 ) !== $user_id || 'confirmed' !== ( $appointment['status'] ?? '' ) ) {
			return null;
		}
		return AppointmentEmailHandler::appointment_ics( $appointment, $calendar, 'REQUEST' );
	}

	/**
	 * An active booking the user takes part in.
	 *
	 * @param int $id      Booking id.
	 * @param int $user_id User.
	 * @return string|null
	 */
	private static function booking( int $id, int $user_id ): ?string {
		// The same list the user's route reads, so who may download a booking
		// is decided where who may see it is.
		return self::booking_file( AudienceQueryService::find_user_bookings( $user_id ), $id );
	}

	/**
	 * The file of one booking among the user's, or null when it is not
	 * among them or is cancelled: every booked day of a range, as the
	 * dashboard's export writes it.
	 *
	 * @param array<int, array<string, mixed>> $bookings The user's bookings.
	 * @param int                              $id       Booking id.
	 * @return string|null
	 */
	public static function booking_file( array $bookings, int $id ): ?string {
		$booking = null;
		foreach ( $bookings as $row ) {
			if ( (int) ( $row['id'] ?? 0 ) === $id ) {
				$booking = $row;
				break;
			}
		}
		if ( null === $booking || 'cancelled' === ( $booking['status'] ?? 'active' ) ) {
			return null;
		}

		$days  = AudienceBookingRules::ics_fields(
			(string) $booking['booking_date'],
			isset( $booking['end_date'] ) ? (string) $booking['end_date'] : null,
			isset( $booking['time_mode'] ) ? (string) $booking['time_mode'] : null,
			isset( $booking['skipped_dates'] ) ? (string) $booking['skipped_dates'] : null
		);
		$place = (string) ( $booking['environment_name'] ?? '' );
		$title = (string) ( $booking['description'] ?? '' );
		$start = (string) ( $booking['start_time'] ?? '' );
		$end   = (string) ( $booking['end_time'] ?? '' );
		if ( ! empty( $booking['is_all_day'] ) || '' === $start ) {
			$start = '00:00:00';
			$end   = '23:59:00';
		}

		return IcsGenerator::generate(
			array(
				'uid'         => 'ffc-booking-' . $id,
				'summary'     => '' !== $title ? $title : $place,
				'description' => implode( "\n", array_filter( array( $place, (string) ( $booking['schedule_name'] ?? '' ), $title ) ) ),
				'location'    => $place,
				'date'        => $days['date'],
				'end_date'    => $days['end_date'],
				'rrule'       => $days['rrule'] ?? '',
				'exdates'     => $days['exdates'] ?? array(),
				'start_time'  => $start,
				'end_time'    => '' !== $end ? $end : $start,
			),
			'PUBLISH'
		);
	}
}
