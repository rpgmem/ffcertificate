<?php
/**
 * AudienceBookingTokens
 *
 * The certificate tokens of the booking a submission came from (#3240):
 * `{{event_title}}` (#3357), `{{event_environment}}`, `{{event_calendar}}`
 * and `{{event_audiences}}`.
 * They are read from the stored booking each time the certificate is drawn,
 * through the `ffc_certificate_data` filter the PDF generator applies, so the
 * generator names no audience class. A submission with no booking, or whose
 * booking is gone, prints them empty rather than as literal tags.
 *
 * The same booking also gives the certificate its time and dates (#3241):
 * `{{schedule}}` prints the booking's hours, `{{schedule_total}}` the hours
 * of the days the person was present, and `{{schedule:date}}` /
 * `{{schedule:dates}}` the booking's days. Those replace what the form says
 * only when a booking is found, so a certificate with none renders as before.
 *
 * `{{schedule:list}}` (#3359) prints the days the person attended with their
 * hours, the days that share hours grouped. A weekly series is certified
 * once, from its first date, so every token reads the dates of the series
 * that stand: the hours add up across them, and the dates run from the first
 * to the last.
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
	 * Token of the event's title: the booking's description (#3357).
	 */
	public const TITLE = 'event_title';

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
	 * Token of the attended days with their hours (#3359).
	 */
	public const DAY_LIST = 'schedule:list';

	/**
	 * What separates two groups of days in `{{schedule:list}}`.
	 */
	public const GROUP_SEPARATOR = '; ';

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
	 * @return mixed The data with the event tokens, or what was given when it is not an array.
	 */
	public static function filter( $data, $submission_id = 0, $submission = array() ) {
		unset( $submission_id );
		if ( ! is_array( $data ) ) {
			return $data;
		}
		$booking_id = is_array( $submission ) && isset( $submission['audience_booking_id'] ) ? (int) $submission['audience_booking_id'] : 0;
		$user_id    = is_array( $submission ) && isset( $submission['user_id'] ) ? (int) $submission['user_id'] : 0;
		$booking    = $booking_id > 0 ? AudienceBookingReader::get_by_id( $booking_id ) : null;
		$schedule   = null;
		if ( null !== $booking && isset( $booking->schedule_id ) && (int) $booking->schedule_id > 0 ) {
			$schedule = AudienceScheduleRepository::get_by_id( (int) $booking->schedule_id );
		}

		$data = array_merge( $data, self::values( $booking, $schedule ) );
		if ( null === $booking ) {
			return $data;
		}

		// The dates the certificate counts: a weekly series' dates that
		// stand (#3359), or the booking itself.
		$dates = AudienceSeriesCertificate::occurrences( $booking );
		if ( array() === $dates ) {
			$dates = array( $booking );
		}
		$recorded = false;
		foreach ( $dates as $date ) {
			if ( array() !== AudienceAttendanceReader::days_by_user( AudienceEventAttendance::list_of( $date ) ) ) {
				$recorded = true;
				break;
			}
		}

		$booked   = array();
		$attended = array();
		foreach ( $dates as $date ) {
			$days   = AudienceAttendanceRule::counted_days( $date );
			$booked = array_merge( $booked, $days );
			// A series nobody was ever recorded at counts every booked day.
			$present = ! $recorded ? $days : self::days_attended( AudienceEventAttendance::list_of( $date ), $user_id, $days );
			foreach ( $present as $day ) {
				$attended[] = array(
					'booking' => $date,
					'day'     => $day,
				);
			}
		}
		sort( $booked );

		return array_merge( $data, self::schedule_values( $booking, $booked, $attended ) );
	}

	/**
	 * The booked days a person was recorded present on, from one list.
	 *
	 * @param int      $booking_id The booking whose list is read.
	 * @param int      $user_id    The submission's account, 0 for none.
	 * @param string[] $booked     The counted days (Y-m-d).
	 * @phpstan-param list<string> $booked
	 * @return list<string> Y-m-d.
	 */
	private static function days_attended( int $booking_id, int $user_id, array $booked ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		return array_values( array_intersect( $booked, AudienceAttendanceReader::days_present( $booking_id, $user_id ) ) );
	}

	/**
	 * The schedule and event-date values of a booking.
	 *
	 * `{{schedule}}` is the booking's hours; for a range whose hours span the
	 * days it runs from the first day's start to the last day's end.
	 * `{{schedule_total}}` sums each attended day's own hours, so a skipped
	 * day or a day missed adds nothing, and is empty when none was attended.
	 * `{{schedule:list}}` names those days with their hours.
	 *
	 * @param object            $booking  Booking row.
	 * @param string[]          $booked   The counted days (Y-m-d), skipped days left out, first first.
	 * @param array<int, mixed> $attended The days to count the workload on, each with the booking whose hours it has.
	 * @phpstan-param list<string> $booked
	 * @phpstan-param list<array{booking: object, day: string}> $attended
	 * @return array<string, string>
	 */
	public static function schedule_values( object $booking, array $booked, array $attended ): array {
		$minutes = 0;
		$groups  = array();
		foreach ( $attended as $slot ) {
			$hours    = AudienceBookingRules::stored_day_times( $slot['booking'], $slot['day'] );
			$minutes += \FreeFormCertificate\Core\DateFormatter::range_minutes( $hours['start_time'], $hours['end_time'] );
			$range    = ! empty( $slot['booking']->is_all_day ) ? '' : \FreeFormCertificate\Core\DateFormatter::format_schedule( $hours['start_time'], $hours['end_time'] );

			$groups[ $range ][ $slot['day'] ] = true;
		}

		$first = $booked[0] ?? (string) ( $booking->booking_date ?? '' );
		$last  = array() !== $booked ? $booked[ count( $booked ) - 1 ] : '';

		return array(
			'schedule'                                    => \FreeFormCertificate\Core\DateFormatter::format_schedule( (string) ( $booking->start_time ?? '' ), (string) ( $booking->end_time ?? '' ) ),
			'schedule_total'                              => \FreeFormCertificate\Core\DateFormatter::format_duration( $minutes ),
			self::DAY_LIST                                => self::day_list( $groups ),
			\FreeFormCertificate\Core\EventDate::DATA_START => $first,
			\FreeFormCertificate\Core\EventDate::DATA_END => $last > $first ? $last : '',
		);
	}

	/**
	 * The attended days, grouped by their hours: each group's days in date
	 * order, then the hours, as in "03/03/2027, 10/03/2027 and 17/03/2027,
	 * 14h–16h"; an all-day group has no hours. Groups follow their first day.
	 *
	 * @param array<string, array<string, true>> $groups Hours => days (Y-m-d).
	 * @return string
	 */
	private static function day_list( array $groups ): string {
		$parts = array();
		foreach ( $groups as $range => $days ) {
			$days = array_keys( $days );
			sort( $days );
			$names             = array_map( static fn( string $day ): string => \FreeFormCertificate\Core\DateFormatter::format_wallclock_date( $day, 'pdf' ), $days );
			$text              = wp_sprintf( '%l', $names );
			$parts[ $days[0] ] = '' === (string) $range ? $text : $text . ', ' . $range;
		}
		ksort( $parts );
		return implode( self::GROUP_SEPARATOR, $parts );
	}

	/**
	 * The event tokens from a booking row and its calendar.
	 *
	 * @param object|null $booking  The booking as `AudienceBookingReader::get_by_id()` reads it, or null.
	 * @param object|null $schedule Its calendar, or null.
	 * @return array<string, string>
	 */
	public static function values( ?object $booking, ?object $schedule ): array {
		$values = array(
			self::TITLE       => '',
			self::ENVIRONMENT => '',
			self::CALENDAR    => '',
			self::AUDIENCES   => '',
		);
		if ( null === $booking ) {
			return $values;
		}
		$values[ self::TITLE ]       = isset( $booking->description ) ? (string) $booking->description : '';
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
