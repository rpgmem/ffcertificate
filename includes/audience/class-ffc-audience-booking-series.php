<?php
/**
 * AudienceBookingSeries
 *
 * Cancelling a weekly series from one of its dates on (#2243). Shared by
 * the participant's cancel request and the bookings list, so both take the
 * same dates and announce them the same way: one e-mail for the series.
 *
 * @package FreeFormCertificate\Audience
 * @since   6.43.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The "this date and the following ones" half of a series cancel.
 *
 * @phpstan-import-type BookingRow from AudienceBookingReader
 * @phpstan-import-type EnvironmentRow from AudienceEnvironmentRepository
 * @phpstan-import-type ScheduleRow from AudienceScheduleRepository
 */
class AudienceBookingSeries {

	/**
	 * The cancel scope that takes the date and every later one of its series.
	 */
	public const SCOPE_FOLLOWING = 'following';

	/**
	 * Cancel a booking's date and every later active date of its series.
	 *
	 * Each date goes through the same conditional cancel as a single
	 * booking, so a date another request cancelled meanwhile is skipped.
	 * The cancellation hook fires once per date for other listeners, with a
	 * context naming the dates and the first one cancelled, which is the
	 * one that sends the series e-mail.
	 *
	 * @param object $booking The booking the request named.
	 * @phpstan-param BookingRow $booking
	 * @param string $reason  The cancellation reason.
	 * @return list<int> The ids this call cancelled, first date first; empty
	 *                   for a booking outside a series.
	 */
	public static function cancel_following( object $booking, string $reason ): array {
		$cancelled = self::cancel_from( $booking, $reason );
		if ( array() === $cancelled ) {
			return array();
		}

		$context = array(
			'series_lead'  => (int) array_key_first( $cancelled ),
			'series_ids'   => array_keys( $cancelled ),
			'series_dates' => array_values( $cancelled ),
		);
		foreach ( array_keys( $cancelled ) as $booking_id ) {
			/** This action is documented in includes/audience/class-ffc-audience-rest-controller.php */
			do_action( 'ffc_audience_booking_cancelled', $booking_id, $reason, $context );
		}

		return array_keys( $cancelled );
	}

	/**
	 * Cancel a booking's date and every later active date of its series,
	 * without announcing them: the caller fires the hook, so an event in
	 * several spaces can announce every space's dates as one (#3348).
	 *
	 * @param object $booking The booking the request named.
	 * @phpstan-param BookingRow $booking
	 * @param string $reason  The cancellation reason.
	 * @return array<int, string> Each id this call cancelled => its date, first date first.
	 */
	public static function cancel_from( object $booking, string $reason ): array {
		$series_id = (int) ( $booking->series_id ?? 0 );
		if ( $series_id <= 0 ) {
			return array();
		}

		$from      = (string) $booking->booking_date;
		$cancelled = array();
		foreach ( AudienceBookingReader::get_series( $series_id ) as $occurrence ) {
			if ( (string) $occurrence->booking_date < $from ) {
				continue;
			}
			if ( AudienceBookingWriter::cancel( (int) $occurrence->id, $reason ) ) {
				$cancelled[ (int) $occurrence->id ] = (string) $occurrence->booking_date;
			}
		}

		return $cancelled;
	}

	/**
	 * Create a weekly series, or list what each of its dates would meet
	 * (#2243).
	 *
	 * Every occurrence is an ordinary booking: the calendar's rules and the
	 * room's conflicts are checked on each date, the way a single booking is
	 * checked. A date that meets any of them is listed with the reasons and
	 * left out, never overridden; the override stays a decision about one
	 * booking. The same call serves the preview and the creation, so what
	 * the booker was shown is what is booked: a date that went wrong between
	 * the two answers again with the fresh list instead of being booked.
	 *
	 * The occurrences are tied by `series_id`. Each fires the usual
	 * `ffc_audience_booking_created`, and the e-mail is sent once,
	 * for the first, listing every date.
	 *
	 * @param array<string,mixed> $params       The request parameters the controller read.
	 * @param object              $schedule     The calendar.
	 * @param object              $environment  The space.
	 * @param array<string,mixed> $booking_data The fields every occurrence shares, with the first date.
	 * @param string              $repeat_until Last day the series may reach (Y-m-d).
	 * @phpstan-param ScheduleRow $schedule
	 * @phpstan-param EnvironmentRow $environment
	 * @return AudienceBookingOutcome
	 */
	public static function create( array $params, object $schedule, object $environment, array $booking_data, string $repeat_until ): AudienceBookingOutcome {
		$first_date = (string) $booking_data['booking_date'];

		$refused = self::refuse_span( $first_date, $repeat_until );
		if ( null !== $refused ) {
			return $refused;
		}

		$occurrences = self::occurrences( $params, $schedule, $environment, $booking_data, $repeat_until );

		$listed   = array_map(
			static function ( array $occurrence ): array {
				return array(
					'date'     => $occurrence['date'],
					'label'    => \FreeFormCertificate\Core\DateFormatter::format_wallclock_date( $occurrence['date'] ),
					'problems' => $occurrence['problems'],
				);
			},
			$occurrences
		);
		$bookable = array_values( array_filter( $occurrences, static fn( array $o ): bool => empty( $o['problems'] ) ) );

		if ( ! empty( $params['preview'] ) ) {
			return new AudienceBookingOutcome(
				200,
				array(
					'success'     => true,
					'preview'     => true,
					'occurrences' => $listed,
					'bookable'    => count( $bookable ),
				)
			);
		}

		// A date with a problem the booker did not agree to leave out:
		// something changed since the preview.
		foreach ( $occurrences as $occurrence ) {
			if ( ! empty( $occurrence['problems'] ) && ! $occurrence['skipped'] ) {
				return new AudienceBookingOutcome(
					409,
					array(
						'success'     => false,
						'code'        => 'series_changed',
						'message'     => __( 'Some dates changed since the check. Review the list and confirm again.', 'ffcertificate' ),
						'occurrences' => $listed,
						'bookable'    => count( $bookable ),
					)
				);
			}
		}

		$to_book = array_values( array_filter( $bookable, static fn( array $o ): bool => ! $o['skipped'] ) );
		if ( empty( $to_book ) ) {
			return AudienceBookingOutcome::refusal( 400, __( 'No date of the series can be booked.', 'ffcertificate' ), 'series_empty' );
		}

		$created = array();
		$failed  = array();
		foreach ( $to_book as $occurrence ) {
			$data = array_merge(
				$booking_data,
				array(
					'booking_date' => $occurrence['date'],
					'start_time'   => $occurrence['start_time'],
					'end_time'     => $occurrence['end_time'],
					'end_date'     => $occurrence['date'],
					'time_mode'    => 'daily',
					'skip_blocked' => false,
				)
			);

			/** This action is documented in AudienceBookingService::create(). */
			do_action( 'ffc_before_audience_booking_create', $data );

			$booking_id = AudienceBookingWriter::create( $data );
			if ( $booking_id ) {
				$created[] = (int) $booking_id;
			} else {
				$failed[] = $occurrence['date'];
			}
		}

		if ( empty( $created ) ) {
			return AudienceBookingOutcome::refusal( 500, __( 'Failed to create booking.', 'ffcertificate' ) );
		}

		if ( count( $created ) > 1 ) {
			AudienceBookingWriter::assign_series( $created );
		}

		foreach ( $created as $booking_id ) {
			/** This action is documented in AudienceBookingService::create(). */
			do_action( 'ffc_audience_booking_created', $booking_id );
		}

		$message = sprintf(
			/* translators: %d: how many weekly bookings were created. */
			_n( '%d weekly booking created.', '%d weekly bookings created.', count( $created ), 'ffcertificate' ),
			count( $created )
		);
		if ( ! empty( $failed ) ) {
			$message .= ' ' . sprintf(
				/* translators: %s: the dates that could not be booked, comma-separated. */
				__( 'These dates could not be booked: %s.', 'ffcertificate' ),
				implode( ', ', array_map( array( \FreeFormCertificate\Core\DateFormatter::class, 'format_wallclock_date' ), $failed ) )
			);
		}

		return new AudienceBookingOutcome(
			201,
			array(
				'success'      => true,
				'booking_id'   => $created[0],
				'booking_ids'  => $created,
				'failed_dates' => $failed,
				'message'      => $message,
			)
		);
	}

	/**
	 * Why a series cannot run from its first date to its last, if it cannot.
	 *
	 * @param string $first_date   The first date (Y-m-d).
	 * @param string $repeat_until The last day the series may reach (Y-m-d).
	 * @return AudienceBookingOutcome|null
	 */
	private static function refuse_span( string $first_date, string $repeat_until ): ?AudienceBookingOutcome {
		if ( ! \FreeFormCertificate\Core\DateFormatter::is_valid_date( $repeat_until ) || $repeat_until <= $first_date ) {
			return AudienceBookingOutcome::refusal( 400, __( 'Repeat until must be a valid date after the first one.', 'ffcertificate' ) );
		}
		if ( AudienceBookingRules::weekly_count( $first_date, $repeat_until ) > AudienceBookingRules::SERIES_MAX_WEEKS ) {
			/* translators: %d: the most weeks a series may repeat. */
			return AudienceBookingOutcome::refusal( 400, sprintf( __( 'A weekly series can repeat for at most %d weeks.', 'ffcertificate' ), AudienceBookingRules::SERIES_MAX_WEEKS ), 'series_too_long' );
		}
		return null;
	}

	/**
	 * Every date of a series in one space, with what stands in its way.
	 *
	 * @param array<string, mixed> $params       The request parameters the controller read.
	 * @param object               $schedule     The calendar.
	 * @param object               $environment  The space.
	 * @param array<string, mixed> $booking_data The first booking's fields.
	 * @param string               $repeat_until The last day the series may reach.
	 * @phpstan-param ScheduleRow $schedule
	 * @phpstan-param EnvironmentRow $environment
	 * @return list<array{date: string, start_time: string, end_time: string, problems: list<array{code: string, message: string}>, skipped: bool}>
	 */
	private static function occurrences( array $params, object $schedule, object $environment, array $booking_data, string $repeat_until ): array {
		$environment_id = (int) $environment->id;
		$is_all_day     = ! empty( $booking_data['is_all_day'] );
		$skip_dates     = array_values( array_filter( array_map( 'strval', (array) ( $params['skip_dates'] ?? null ) ), array( \FreeFormCertificate\Core\DateFormatter::class, 'is_valid_date' ) ) );

		$occurrences = array();
		foreach ( AudienceBookingRules::weekly_dates( (string) $booking_data['booking_date'], $repeat_until ) as $date ) {
			$start_time = (string) $booking_data['start_time'];
			$end_time   = (string) $booking_data['end_time'];
			if ( $is_all_day ) {
				$window     = AudienceBookingRules::all_day_window( $environment_id, $date );
				$start_time = $window['start'];
				$end_time   = $window['end'];
			}

			$problems = AudienceBookingRules::violations( $schedule, $environment, $date, $start_time, $end_time );
			if ( ! empty( AudienceBookingReader::get_conflicts( $environment_id, $date, $start_time, $end_time ) ) ) {
				$problems[] = AudienceBookingRules::reason( AudienceBookingRules::CONFLICT );
			}

			$occurrences[] = array(
				'date'       => $date,
				'start_time' => $start_time,
				'end_time'   => $end_time,
				'problems'   => $problems,
				'skipped'    => in_array( $date, $skip_dates, true ),
			);
		}
		return $occurrences;
	}

	/**
	 * Create a weekly series in several spaces of one calendar (#3348).
	 *
	 * A date is booked in every space or in none: what stands in its way in
	 * any space is listed with the space's name and leaves the date out of
	 * the whole event. The bookings are written in one transaction; each
	 * space's dates are tied as a series, and each date's spaces as an event.
	 *
	 * @param array<string, mixed> $params       The request parameters the controller read.
	 * @param object               $schedule     The calendar.
	 * @param array<object>        $environments The spaces, the first one first.
	 * @param array<string, mixed> $booking_data The first booking's fields.
	 * @param string               $repeat_until The last day the series may reach.
	 * @phpstan-param ScheduleRow $schedule
	 * @phpstan-param list<EnvironmentRow> $environments
	 * @return AudienceBookingOutcome
	 */
	public static function create_in_spaces( array $params, object $schedule, array $environments, array $booking_data, string $repeat_until ): AudienceBookingOutcome {
		$first_date = (string) $booking_data['booking_date'];
		$refused    = self::refuse_span( $first_date, $repeat_until );
		if ( null !== $refused ) {
			return $refused;
		}

		// Each space's dates, and each date's problems in every space.
		$per_space = array();
		$dates     = array();
		foreach ( $environments as $environment ) {
			$occurrences = self::occurrences( $params, $schedule, $environment, $booking_data, $repeat_until );
			$per_space[] = array(
				'environment' => $environment,
				'occurrences' => $occurrences,
			);
			foreach ( $occurrences as $occurrence ) {
				$date = $occurrence['date'];
				if ( ! isset( $dates[ $date ] ) ) {
					$dates[ $date ] = array(
						'problems' => array(),
						'skipped'  => $occurrence['skipped'],
					);
				}
				foreach ( $occurrence['problems'] as $problem ) {
					$problem['message']           = AudienceBookingService::space_message( (string) $environment->name, $problem['message'] );
					$dates[ $date ]['problems'][] = $problem;
				}
			}
		}

		$listed   = array();
		$bookable = 0;
		foreach ( $dates as $date => $day ) {
			$listed[] = array(
				'date'     => (string) $date,
				'label'    => \FreeFormCertificate\Core\DateFormatter::format_wallclock_date( (string) $date ),
				'problems' => $day['problems'],
			);
			if ( empty( $day['problems'] ) ) {
				++$bookable;
			}
		}

		if ( ! empty( $params['preview'] ) ) {
			return new AudienceBookingOutcome(
				200,
				array(
					'success'     => true,
					'preview'     => true,
					'occurrences' => $listed,
					'bookable'    => $bookable,
				)
			);
		}

		// A date with a problem the booker did not agree to leave out:
		// something changed since the preview.
		foreach ( $dates as $day ) {
			if ( ! empty( $day['problems'] ) && ! $day['skipped'] ) {
				return new AudienceBookingOutcome(
					409,
					array(
						'success'     => false,
						'code'        => 'series_changed',
						'message'     => __( 'Some dates changed since the check. Review the list and confirm again.', 'ffcertificate' ),
						'occurrences' => $listed,
						'bookable'    => $bookable,
					)
				);
			}
		}

		$to_book = array_keys( array_filter( $dates, static fn( array $day ): bool => empty( $day['problems'] ) && ! $day['skipped'] ) );
		if ( empty( $to_book ) ) {
			return AudienceBookingOutcome::refusal( 400, __( 'No date of the series can be booked.', 'ffcertificate' ), 'series_empty' );
		}

		\FreeFormCertificate\Core\DatabaseTransaction::begin();
		$by_space = array();
		$by_date  = array();
		foreach ( $per_space as $space ) {
			$environment = $space['environment'];
			foreach ( $space['occurrences'] as $occurrence ) {
				if ( ! in_array( $occurrence['date'], $to_book, true ) ) {
					continue;
				}
				$data = array_merge(
					$booking_data,
					array(
						'environment_id' => (int) $environment->id,
						'booking_date'   => $occurrence['date'],
						'start_time'     => $occurrence['start_time'],
						'end_time'       => $occurrence['end_time'],
						'end_date'       => $occurrence['date'],
						'time_mode'      => 'daily',
						'skip_blocked'   => false,
					)
				);

				/** This action is documented in AudienceBookingService::create(). */
				do_action( 'ffc_before_audience_booking_create', $data );

				$booking_id = AudienceBookingWriter::create( $data );
				if ( ! $booking_id ) {
					\FreeFormCertificate\Core\DatabaseTransaction::rollback();
					return AudienceBookingService::in_space( AudienceBookingOutcome::refusal( 500, __( 'Failed to create booking.', 'ffcertificate' ) ), (string) $environment->name );
				}
				$by_space[ (int) $environment->id ][] = (int) $booking_id;
				$by_date[ $occurrence['date'] ][]     = (int) $booking_id;
			}
		}
		if ( ! \FreeFormCertificate\Core\DatabaseTransaction::commit() ) {
			return AudienceBookingOutcome::refusal( 500, __( 'Failed to create booking.', 'ffcertificate' ) );
		}

		foreach ( $by_space as $ids ) {
			AudienceBookingWriter::assign_series( $ids );
		}
		foreach ( $by_date as $ids ) {
			AudienceBookingWriter::assign_group( $ids, AudienceBookingService::attendance_scope( $params ) );
		}

		$created = array_merge( ...array_values( $by_space ) );
		foreach ( $created as $booking_id ) {
			/** This action is documented in AudienceBookingService::create(). */
			do_action( 'ffc_audience_booking_created', $booking_id );
		}

		return new AudienceBookingOutcome(
			201,
			array(
				'success'     => true,
				'booking_id'  => $created[0],
				'booking_ids' => $created,
				'message'     => sprintf(
					/* translators: 1: how many weekly bookings were created, 2: in how many spaces. */
					__( '%1$d weekly bookings created in %2$d spaces.', 'ffcertificate' ),
					count( $created ),
					count( $by_space )
				),
			)
		);
	}
}
