<?php
/**
 * Audience Conflict Service
 *
 * What a booking would clash with before it is made (#3031): the room's other
 * bookings, the same audience's bookings that day and the people's, on every
 * day the booking would take. It refuses what the create endpoint would, so
 * the check never passes a booking the next step turns down. It moved here
 * from `AudienceRestController`, which reads the request and answers with what
 * this decides.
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
 * The conflict check behind `GET /audience/conflicts`.
 */
final class AudienceConflictService {

	/**
	 * What a booking would clash with: the room, the audience's other bookings that
	 * day, and the people's (#2243). Refuses what the create endpoint would.
	 *
	 * @param array<string, mixed> $params                The request parameters the controller read.
	 * @param callable             $readable_schedule_ids Returns the calendars the caller may read, or null for all;
	 *                                                    asked only once the request is valid, as before.
	 * @param int                  $user_id               The caller.
	 * @phpstan-param callable(): (array<int>|null) $readable_schedule_ids
	 * @return AudienceBookingOutcome
	 */
	public static function check( array $params, callable $readable_schedule_ids, int $user_id ): AudienceBookingOutcome {
		try {
			$environment_id     = (int) ( $params['environment_id'] ?? null );
			$booking_date       = sanitize_text_field( $params['booking_date'] ?? null );
			$start_time         = sanitize_text_field( $params['start_time'] ?? null );
			$end_time           = sanitize_text_field( $params['end_time'] ?? null );
			$audience_ids_param = ( $params['audience_ids'] ?? null );
			$audience_ids       = array_map( 'intval', (array) ( $audience_ids_param ? $audience_ids_param : array() ) );
			$user_ids_param     = ( $params['user_ids'] ?? null );
			$user_ids           = array_map( 'intval', (array) ( $user_ids_param ? $user_ids_param : array() ) );

			// Only the participants the caller may book for, checked before any
			// lookup, as the create endpoint checks them (#2691).
			$audience_ids = AudienceBookingService::positive_ids( $audience_ids );
			$user_ids     = AudienceBookingService::positive_ids( $user_ids );
			$refused      = AudienceBookingService::participant_refusal( empty( $user_ids ) ? 'audience' : 'individual', $audience_ids, $user_ids, $user_id );
			if ( null !== $refused ) {
				return $refused;
			}

			// Validate required parameters.
			if ( ! $environment_id || ! $booking_date || ! $start_time || ! $end_time ) {
				return new AudienceBookingOutcome(
					400,
					array(
						'success' => false,
						'message' => __( 'Missing required parameters.', 'ffcertificate' ),
					)
				);
			}

			if ( ! \FreeFormCertificate\Core\DateFormatter::is_valid_date( $booking_date ) ) {
				return new AudienceBookingOutcome(
					400,
					array(
						'success' => false,
						'message' => __( 'Invalid date format.', 'ffcertificate' ),
					)
				);
			}

			// A range longer than the cap is refused here, with the message the
			// create endpoint gives, so the check does not pass a booking the
			// next step would refuse (#2243).
			$end_date = sanitize_text_field( (string) ( $params['end_date'] ?? null ) );
			if ( '' !== $end_date
				&& \FreeFormCertificate\Core\DateFormatter::is_valid_date( $end_date )
				&& $end_date > $booking_date
				&& AudienceBookingRules::range_length( $booking_date, $end_date ) > AudienceBookingRules::max_range_days() ) {
				return AudienceBookingOutcome::refusal(
					400,
					/* translators: %d: the most consecutive days one booking may cover. */
					sprintf( __( 'A booking can cover at most %d consecutive days.', 'ffcertificate' ), AudienceBookingRules::max_range_days() ),
					'range_too_long'
				);
			}

			// The environment must exist and belong to a schedule the caller
			// may read; both refusals read the same, so the probe does not
			// tell an environment that exists from one that does not (#1861).
			$environment           = AudienceEnvironmentRepository::get_by_id( $environment_id );
			$readable_schedule_ids = $readable_schedule_ids();
			if ( ! $environment
				|| ( null !== $readable_schedule_ids
					&& ! in_array( (int) $environment->schedule_id, $readable_schedule_ids, true ) ) ) {
				return new AudienceBookingOutcome(
					404,
					array(
						'success' => false,
						'message' => __( 'Environment not found.', 'ffcertificate' ),
					)
				);
			}

			// Whether the caller may book over a hard conflict (#1859): the
			// form then offers the booking, behind the override warning,
			// instead of blocking it.
			$response_data = array(
				'type'              => 'none',
				'bookings'          => array(),
				'affected_users'    => array(),
				'audience_same_day' => array(),
				'can_override'      => AudienceScheduleRepository::user_can_override_conflicts( (int) $environment->schedule_id, $user_id ),
			);

			// Determine if this schedule is isolated (ignores cross-schedule conflicts).
			$scope_schedule_id = null;
			$schedule          = AudienceScheduleRepository::get_by_id( (int) $environment->schedule_id );
			if ( $schedule && ! empty( $schedule->is_isolated ) ) {
				$scope_schedule_id = (int) $schedule->id;
			}

			$conflict_end = self::conflict_end_date( $params, $booking_date );

			// The check refuses what the create endpoint would (#2404).
			if ( $schedule && 0 === (int) ( $schedule->allow_multi_day ?? 1 ) && $conflict_end !== $booking_date ) {
				return AudienceBookingOutcome::refusal( 400, __( 'This calendar takes bookings of one day only.', 'ffcertificate' ), 'single_day_only' );
			}

			$is_hard_conflict = false;

			// The days the booking would take: one for a single day, every
			// booked day of a range with the hours each one takes. The checks
			// below run on each of them, as the create endpoint does.
			$skip_blocked = ! empty( $params['skip_blocked'] );
			$time_mode    = 'span' === ( $params['time_mode'] ?? null ) ? 'span' : 'daily';

			// A whole-day booking is checked with the hours it will take, as
			// the create endpoint stores them, not the 00:00-23:59 the form
			// sends (#2404). A calendar that books whole days makes every
			// booking one.
			if ( ! empty( $params['is_all_day'] ) || ( $schedule && 0 === (int) ( $schedule->allow_time_selection ?? 1 ) ) ) {
				$whole      = AudienceBookingService::whole_day_hours( $environment_id, $booking_date, $conflict_end, $skip_blocked );
				$start_time = $whole['start_time'];
				$end_time   = $whole['end_time'];
				$time_mode  = $conflict_end !== $booking_date ? 'span' : $time_mode;
			}

			$plan = AudienceBookingRules::occurrences(
				$environment_id,
				$booking_date,
				$conflict_end,
				$start_time,
				$end_time,
				$time_mode,
				$skip_blocked
			);

			// 1. Check environment time slot conflicts (hard conflict)
			$env_conflicts = array();
			foreach ( $plan['days'] as $day ) {
				foreach ( AudienceBookingReader::get_conflicts( $environment_id, $day['date'], $day['start_time'], $day['end_time'] ) as $conflict ) {
					$env_conflicts[ (int) $conflict->id ] = $conflict;
				}
			}
			$env_conflicts = array_values( $env_conflicts );
			if ( ! empty( $env_conflicts ) ) {
				$response_data['type']     = 'environment';
				$response_data['message']  = __( 'Time slot already booked for this environment.', 'ffcertificate' );
				$response_data['bookings'] = array_map(
					function ( $b ) {
						return array(
							'id'         => $b->id,
							'start_time' => $b->start_time,
							'end_time'   => $b->end_time,
						);
					},
					$env_conflicts
				);
				$is_hard_conflict          = true;
			}

			$env_ids = array_map( static fn( $conflict ): int => (int) $conflict->id, $env_conflicts );

			// 2. Check same audience group on same day (soft conflict). Run
			// with a room clash too, so a booker who overrides it learns
			// everything in one round (#2243).
			if ( ! empty( $audience_ids ) ) {
				$same_day = array();
				foreach ( $plan['days'] as $day ) {
					foreach ( AudienceBookingReader::get_audience_same_day_bookings( $day['date'], $audience_ids, null, $scope_schedule_id, $readable_schedule_ids ) as $found ) {
						if ( in_array( (int) $found->id, $env_ids, true ) ) {
							continue;
						}
						$same_day[ (int) $found->id . '-' . (string) ( $found->audience_name ?? '' ) ] = $found;
					}
				}
				$same_day = array_values( $same_day );
				if ( ! empty( $same_day ) ) {
					$response_data['audience_same_day'] = array_map(
						function ( $b ) {
							return array(
								'id'            => (int) $b->id,
								'start_time'    => $b->start_time,
								'end_time'      => $b->end_time,
								'description'   => $b->description ?? '',
								'audience_name' => $b->audience_name,
							);
						},
						$same_day
					);
				}
			}

			// 3. Check user conflicts — members with overlapping bookings (soft
			// conflict), with or without a room clash (#2243).
			$user_conflicts = array(
				'bookings'       => array(),
				'affected_users' => array(),
			);
			foreach ( $plan['days'] as $day ) {
				$found = AudienceBookingReader::get_user_conflicts(
					$day['date'],
					$day['start_time'],
					$day['end_time'],
					$audience_ids,
					$user_ids,
					null,
					$scope_schedule_id,
					$readable_schedule_ids
				);
				foreach ( $found['bookings'] as $booking ) {
					// A booking already reported as the room's clash is not
					// reported a second time as the people's.
					if ( ! in_array( (int) $booking->id, $env_ids, true ) ) {
						$user_conflicts['bookings'][ (int) $booking->id ] = $booking;
					}
				}
				$user_conflicts['affected_users'] = array_merge( $user_conflicts['affected_users'], $found['affected_users'] );
			}
			$user_conflicts['bookings']       = array_values( $user_conflicts['bookings'] );
			$user_conflicts['affected_users'] = array_values( array_unique( $user_conflicts['affected_users'] ) );

			if ( ! empty( $user_conflicts['bookings'] ) ) {
				$response_data['affected_count'] = count( $user_conflicts['affected_users'] );
				// The people who clash, by name (#2243), so the booker knows
				// whom to ask rather than only how many. Only to a caller who
				// may book people by name; anyone else learns how many (#2691).
				if ( AudienceBookingRules::can_book_individuals() ) {
					$names                           = self::affected_names( $user_conflicts['affected_users'] );
					$response_data['affected_names'] = $names['names'];
					$response_data['affected_more']  = $names['more'];
					$response_data['affected_users'] = $user_conflicts['affected_users'];
				}
				$user_bookings = array_map(
					function ( $b ) {
						return array(
							'id'          => $b->id,
							'start_time'  => $b->start_time,
							'end_time'    => $b->end_time,
							'description' => $b->description,
						);
					},
					$user_conflicts['bookings']
				);
				if ( $is_hard_conflict ) {
					$response_data['user_bookings'] = $user_bookings;
				} else {
					$response_data['type']     = 'user';
					$response_data['bookings'] = $user_bookings;
				}
			}

			// Audience same-day is also a soft conflict.
			if ( 'none' === $response_data['type'] && ! empty( $response_data['audience_same_day'] ) ) {
				$response_data['type'] = 'audience_same_day';
			}

			return new AudienceBookingOutcome(
				200,
				array(
					'success'   => true,
					'conflicts' => $response_data,
				)
			);
		} catch ( \Exception $e ) {
			return new AudienceBookingOutcome(
				500,
				array(
					'success' => false,
					'message' => __( 'Error checking conflicts.', 'ffcertificate' ),
				)
			);
		}
	}

	/**
	 * The last day the conflict check covers: the range's end date when the
	 * request names a valid range the create endpoint would accept, the
	 * start date otherwise. A malformed or oversized range is checked as
	 * its first day, and the create endpoint refuses it with the reason.
	 *
	 * @param array<string, mixed> $params       The request parameters the controller read.
	 * @param string               $booking_date Start date (Y-m-d).
	 * @return string
	 */
	private static function conflict_end_date( array $params, string $booking_date ): string {
		$end_date = sanitize_text_field( (string) ( $params['end_date'] ?? null ) );

		if ( '' === $end_date
			|| ! \FreeFormCertificate\Core\DateFormatter::is_valid_date( $booking_date )
			|| ! \FreeFormCertificate\Core\DateFormatter::is_valid_date( $end_date )
			|| $end_date <= $booking_date
			|| AudienceBookingRules::range_length( $booking_date, $end_date ) > AudienceBookingRules::max_range_days() ) {
			return $booking_date;
		}

		return $end_date;
	}

	/**
	 * Display names of the people a booking would clash for (#2243): the
	 * first ten in name order, and how many more there are. One query.
	 *
	 * @param int[] $user_ids User IDs.
	 * @return array{names: list<string>, more: int}
	 */
	private static function affected_names( array $user_ids ): array {
		$limit = 10;
		if ( empty( $user_ids ) ) {
			return array(
				'names' => array(),
				'more'  => 0,
			);
		}

		$users = get_users(
			array(
				'include' => $user_ids,
				'orderby' => 'display_name',
				'number'  => $limit,
				'fields'  => array( 'display_name' ),
			)
		);
		$names = array();
		foreach ( $users as $user ) {
			$names[] = (string) $user->display_name;
		}

		return array(
			'names' => $names,
			'more'  => max( 0, count( $user_ids ) - count( $names ) ),
		);
	}
}
