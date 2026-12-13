<?php
/**
 * AudienceBookingTokens
 *
 * The certificate tokens of the booking a submission came from (#3240):
 * `{{event_environment}}`, `{{event_calendar}}` and `{{event_audiences}}`.
 * They are read from the stored booking each time the certificate is drawn,
 * through the `ffc_certificate_data` filter the PDF generator applies, so the
 * generator names no audience class. A submission with no booking, or whose
 * booking is gone, prints the three empty rather than as literal tags.
 *
 * @package FreeFormCertificate\Audience
 * @since   7.5.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fills the booking tokens of a certificate.
 */
final class AudienceBookingTokens {

	/**
	 * Token of the booking's environment (the room or place).
	 */
	public const ENVIRONMENT = 'event_environment';

	/**
	 * Token of the calendar the environment belongs to.
	 */
	public const CALENDAR = 'event_calendar';

	/**
	 * Token of the audiences the booking was made for.
	 */
	public const AUDIENCES = 'event_audiences';

	/**
	 * What separates the audiences in `{{event_audiences}}`.
	 */
	public const SEPARATOR = ', ';

	/**
	 * Hook the certificate data. The default priority: the values come from
	 * the stored booking and a later filter may still adjust them.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'ffc_certificate_data', array( self::class, 'filter' ), 10, 3 );
	}

	/**
	 * Add the booking tokens to a certificate's data.
	 *
	 * @param mixed $data          Template data.
	 * @param mixed $submission_id Submission id (unused).
	 * @param mixed $submission    Raw submission row, an array from the generator.
	 * @return mixed The data with the three tokens, or what was given when it is not an array.
	 */
	public static function filter( $data, $submission_id = 0, $submission = array() ) {
		unset( $submission_id );
		if ( ! is_array( $data ) ) {
			return $data;
		}
		$booking_id = is_array( $submission ) && isset( $submission['audience_booking_id'] ) ? (int) $submission['audience_booking_id'] : 0;
		return array_merge( $data, self::for_booking( $booking_id ) );
	}

	/**
	 * The three tokens of a booking, empty for none or a booking gone.
	 *
	 * @param int $booking_id Booking id, or 0.
	 * @return array<string, string>
	 */
	public static function for_booking( int $booking_id ): array {
		$booking  = $booking_id > 0 ? AudienceBookingReader::get_by_id( $booking_id ) : null;
		$schedule = null;
		if ( null !== $booking && isset( $booking->schedule_id ) && (int) $booking->schedule_id > 0 ) {
			$schedule = AudienceScheduleRepository::get_by_id( (int) $booking->schedule_id );
		}
		return self::values( $booking, $schedule );
	}

	/**
	 * The three tokens from a booking row and its calendar.
	 *
	 * @param object|null $booking  The booking as `AudienceBookingReader::get_by_id()` reads it, or null.
	 * @param object|null $schedule Its calendar, or null.
	 * @return array<string, string>
	 */
	public static function values( ?object $booking, ?object $schedule ): array {
		$values = array(
			self::ENVIRONMENT => '',
			self::CALENDAR    => '',
			self::AUDIENCES   => '',
		);
		if ( null === $booking ) {
			return $values;
		}
		$values[ self::ENVIRONMENT ] = isset( $booking->environment_name ) ? (string) $booking->environment_name : '';
		$values[ self::CALENDAR ]    = null !== $schedule && isset( $schedule->name ) ? (string) $schedule->name : '';

		$names = array();
		if ( isset( $booking->audiences ) && is_array( $booking->audiences ) ) {
			foreach ( $booking->audiences as $audience ) {
				if ( is_object( $audience ) && isset( $audience->name ) && '' !== (string) $audience->name ) {
					$names[] = (string) $audience->name;
				}
			}
		}
		$values[ self::AUDIENCES ] = implode( self::SEPARATOR, $names );

		return $values;
	}
}
