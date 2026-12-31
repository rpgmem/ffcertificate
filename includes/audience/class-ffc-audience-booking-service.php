<?php
/**
 * Audience Booking Service
 *
 * Creating, editing, moving and cancelling an audience booking, and the checks
 * they share (#3031): the slot a request names, the calendar's rules on every
 * day, the room's other bookings, the participants the caller may book for,
 * and the weekly series. It moved here from `AudienceRestController`, which now
 * reads the request and answers with what this decides; the rules themselves
 * stay in `AudienceBookingRules`, and the writes in `AudienceBookingWriter`.
 *
 * Every method takes the request parameters as the controller read them, by
 * name, a missing one null, and answers with an `AudienceBookingOutcome`.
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
 * The booking flows behind the audience REST routes.
 *
 * @phpstan-import-type EnvironmentRow from AudienceEnvironmentRepository
 * @phpstan-import-type ScheduleRow from AudienceScheduleRepository
 * @phpstan-import-type BookingRow from AudienceBookingReader
 */
final class AudienceBookingService {

	/**
	 * The most people, or audiences, one booking or conflict check may name (#2691).
	 *
	 * @var int
	 */
	public const MAX_PARTICIPANT_IDS = 500;

	/**
	 * The most spaces one event may take at once (#3348).
	 *
	 * @var int
	 */
	public const MAX_SPACES = 20;

	/**
	 * Create a booking, or a weekly series (#2243).
	 *
	 * Every caller is held to the same rules (#1859): the calendar and the
	 * space must be active; the date must not be in the past or beyond the
	 * advance window, nor a holiday or a day the space is closed; the start
	 * AND the end must fall inside its opening hours; and the slot must be
	 * free. An all-day booking takes the space's opening window for the day.
	 *
	 * A holder of the audience bypass on this calendar may break any of the
	 * rules, and a holder of "Override Conflicts" may book over an occupied
	 * slot — but only by confirming: without `confirm_override` the answer is
	 * a 409 listing every reason and nothing is saved. A confirmed booking is
	 * written to the activity log, and the bookings it overrode are cancelled
	 * and their owners told by e-mail.
	 *
	 * @param array<string, mixed> $params  The request parameters the controller read.
	 * @param int                  $user_id The caller.
	 * @return AudienceBookingOutcome
	 */
	public static function create( array $params, int $user_id ): AudienceBookingOutcome {
		$booking_type       = $params['booking_type'] ?? null;
		$audience_ids_param = $params['audience_ids'] ?? null;
		$audience_ids       = $audience_ids_param ? $audience_ids_param : array();
		$user_ids_param     = $params['user_ids'] ?? null;
		$user_ids           = $user_ids_param ? $user_ids_param : array();

		$slot = self::slot( $params, $user_id );
		if ( $slot instanceof AudienceBookingOutcome ) {
			return $slot;
		}
		$environment    = $slot['environment'];
		$schedule       = $slot['schedule'];
		$environment_id = $slot['environment_id'];
		$schedule_id    = $slot['schedule_id'];
		$booking_date   = $slot['booking_date'];
		$end_date       = $slot['end_date'];
		$is_range       = $slot['is_range'];
		$is_all_day     = $slot['is_all_day'];
		$start_time     = $slot['start_time'];
		$end_time       = $slot['end_time'];
		$time_mode      = $slot['time_mode'];
		$skip_blocked   = $slot['skip_blocked'];
		$description    = $slot['description'];

		// Validate booking type has required data.
		if ( 'audience' === $booking_type && empty( $audience_ids ) ) {
			return AudienceBookingOutcome::refusal( 400, __( 'At least one audience must be selected.', 'ffcertificate' ) );
		}

		if ( 'individual' === $booking_type && empty( $user_ids ) ) {
			return AudienceBookingOutcome::refusal( 400, __( 'At least one user must be selected.', 'ffcertificate' ) );
		}

		// Only the participants the caller may book for (#2243).
		$audience_ids = self::positive_ids( $audience_ids );
		$user_ids     = self::positive_ids( $user_ids );
		$refused      = self::participant_refusal( (string) $booking_type, $audience_ids, $user_ids, $user_id );
		if ( null !== $refused ) {
			return $refused;
		}

		// The other spaces of the same event (#3348): one booking each.
		$spaces = self::space_ids( $environment_id, $params['environment_ids'] ?? null );
		if ( count( $spaces ) > self::MAX_SPACES ) {
			/* translators: %d: the most spaces one event may take. */
			return AudienceBookingOutcome::refusal( 400, sprintf( __( 'An event can take at most %d spaces.', 'ffcertificate' ), self::MAX_SPACES ), 'too_many_spaces' );
		}
		$environments = array( $environment );
		foreach ( array_slice( $spaces, 1 ) as $space_id ) {
			$other = AudienceEnvironmentRepository::get_by_id( $space_id );
			if ( ! $other || (int) $other->schedule_id !== (int) $schedule_id ) {
				return AudienceBookingOutcome::refusal( 400, __( 'Every space of one event must belong to the same calendar.', 'ffcertificate' ), 'spaces_other_calendar' );
			}
			$environments[] = $other;
		}

		// A weekly series repeats this one day (#2243).
		$repeat_until = (string) ( $params['repeat_until'] ?? null );
		if ( '' !== $repeat_until ) {
			if ( $is_range ) {
				return AudienceBookingOutcome::refusal( 400, __( 'A weekly series repeats one day. Choose one day, not several.', 'ffcertificate' ) );
			}
			$series_data = AudienceBookingCertificate::columns( $params, $schedule ) + array(
				'environment_id' => $environment_id,
				'booking_date'   => $booking_date,
				'start_time'     => $start_time,
				'end_time'       => $end_time,
				'is_all_day'     => $is_all_day ? 1 : 0,
				'booking_type'   => $booking_type,
				'description'    => $description,
				'audience_ids'   => $audience_ids,
				'user_ids'       => $user_ids,
			);
			if ( count( $environments ) > 1 ) {
				return AudienceBookingSeries::create_in_spaces( $params, $schedule, $environments, $series_data, $repeat_until );
			}
			return AudienceBookingSeries::create( $params, $schedule, $environment, $series_data, $repeat_until );
		}

		if ( count( $spaces ) > 1 ) {
			return self::create_in_spaces( $spaces, $params, $user_id, (string) $booking_type, $audience_ids, $user_ids );
		}

		$checked = self::check_rules_and_conflicts( $slot, $params, $user_id, 0 );
		if ( $checked instanceof AudienceBookingOutcome ) {
			return $checked;
		}
		$reasons         = $checked['reasons'];
		$override_reason = $checked['override_reason'];
		$booking_data    = self::booking_data( $slot, $checked, (string) $booking_type, $audience_ids, $user_ids, $params );

		/**
		 * Fires before an audience booking is created.
		 *
		 * @since 4.6.4
		 * @param array $booking_data Booking data to be inserted.
		 */
		do_action( 'ffc_before_audience_booking_create', $booking_data );

		// Create the booking.
		$overridden = array();
		$booking_id = AudienceBookingWriter::create( $booking_data, $overridden );

		if ( ! $booking_id ) {
			return AudienceBookingOutcome::refusal( 500, __( 'Failed to create booking.', 'ffcertificate' ) );
		}

		self::announce_overrides( $overridden, (int) $booking_id, $override_reason, $reasons, $slot, $user_id );

		// Trigger notification hook.
		do_action( 'ffc_audience_booking_created', $booking_id );

		return new AudienceBookingOutcome(
			201,
			array(
				'success'    => true,
				'booking_id' => $booking_id,
				'message'    => __( 'Booking created successfully.', 'ffcertificate' ),
			)
		);
	}

	/**
	 * The spaces a new booking names (#3348): the one the form sent first,
	 * then the others it ticked, each once.
	 *
	 * @param int   $environment_id The first space.
	 * @param mixed $others         The `environment_ids` the request sent.
	 * @return list<int>
	 */
	private static function space_ids( int $environment_id, $others ): array {
		return array_values( array_unique( array_merge( array( $environment_id ), self::positive_ids( is_array( $others ) ? $others : array() ) ) ) );
	}

	/**
	 * What the writer stores for one space's booking, the days it overrides
	 * included.
	 *
	 * @param array<string, mixed> $slot         What {@see self::slot()} returned.
	 * @param array<string, mixed> $checked      What {@see self::check_rules_and_conflicts()} returned.
	 * @param string               $booking_type `audience` or `individual`.
	 * @param array<int>           $audience_ids The audiences.
	 * @param array<int>           $user_ids     The people.
	 * @param array<string, mixed> $params       The request parameters, for the certificate the dialog changed.
	 * @return array<string, mixed>
	 */
	private static function booking_data( array $slot, array $checked, string $booking_type, array $audience_ids, array $user_ids, array $params ): array {
		$booking_data = AudienceBookingCertificate::columns( $params, $slot['schedule'] ) + array(
			'environment_id' => $slot['environment_id'],
			'booking_date'   => $slot['booking_date'],
			'start_time'     => $slot['start_time'],
			'end_time'       => $slot['end_time'],
			'is_all_day'     => $slot['is_all_day'] ? 1 : 0,
			'booking_type'   => $booking_type,
			'description'    => $slot['description'],
			'audience_ids'   => $audience_ids,
			'user_ids'       => $user_ids,
			'end_date'       => $slot['end_date'],
			'time_mode'      => $slot['time_mode'],
			'skip_blocked'   => $slot['skip_blocked'],
		);

		// The bookings this one overrides give way to it on the days that
		// clash. The writer takes those days in the transaction that inserts
		// this one: doing it after the insert left the insert to find them
		// still active and refuse.
		if ( ! empty( $checked['conflicts'] ) ) {
			$booking_data['override_ids']  = array_map( static fn( $conflict ): int => (int) $conflict->id, $checked['conflicts'] );
			$booking_data['override_note'] = $checked['override_reason'];
		}

		return $booking_data;
	}

	/**
	 * Book one event in several spaces of a calendar (#3348): one booking
	 * per space, all or none, tied by the first one's id.
	 *
	 * Every space passes the checks a single booking passes. A refusal names
	 * its space; the confirmations a bypass holder is asked for are gathered
	 * from every space into one answer, so one "book anyway" covers them all.
	 *
	 * @param array<int>           $space_ids    The spaces, the first one first.
	 * @param array<string, mixed> $params       The request parameters the controller read.
	 * @param int                  $user_id      The caller.
	 * @param string               $booking_type `audience` or `individual`.
	 * @param array<int>           $audience_ids The audiences.
	 * @param array<int>           $user_ids     The people.
	 * @return AudienceBookingOutcome
	 */
	private static function create_in_spaces( array $space_ids, array $params, int $user_id, string $booking_type, array $audience_ids, array $user_ids ): AudienceBookingOutcome {
		$plans   = array();
		$pending = null;
		foreach ( $space_ids as $space_id ) {
			$space_params = array_merge( $params, array( 'environment_id' => $space_id ) );
			$slot         = self::slot( $space_params, $user_id );
			if ( $slot instanceof AudienceBookingOutcome ) {
				return $slot;
			}
			$name    = (string) $slot['environment']->name;
			$checked = self::check_rules_and_conflicts( $slot, $space_params, $user_id, 0 );
			if ( $checked instanceof AudienceBookingOutcome ) {
				if ( 409 === $checked->status ) {
					$pending = self::gather_confirmation( $pending, $checked, $name );
					continue;
				}
				return self::in_space( $checked, $name );
			}
			$plans[] = array(
				'slot'    => $slot,
				'checked' => $checked,
			);
		}
		if ( null !== $pending ) {
			return $pending;
		}

		\FreeFormCertificate\Core\DatabaseTransaction::begin();
		$created = array();
		foreach ( $plans as $plan ) {
			$booking_data = self::booking_data( $plan['slot'], $plan['checked'], $booking_type, $audience_ids, $user_ids, $params );

			/** This action is documented in AudienceBookingService::create(). */
			do_action( 'ffc_before_audience_booking_create', $booking_data );

			$overridden = array();
			$booking_id = AudienceBookingWriter::create( $booking_data, $overridden );
			if ( ! $booking_id ) {
				\FreeFormCertificate\Core\DatabaseTransaction::rollback();
				return self::in_space( AudienceBookingOutcome::refusal( 500, __( 'Failed to create booking.', 'ffcertificate' ) ), (string) $plan['slot']['environment']->name );
			}
			$created[] = array(
				'id'         => (int) $booking_id,
				'plan'       => $plan,
				'overridden' => $overridden,
			);
		}
		if ( ! \FreeFormCertificate\Core\DatabaseTransaction::commit() ) {
			return AudienceBookingOutcome::refusal( 500, __( 'Failed to create booking.', 'ffcertificate' ) );
		}

		$ids = array_column( $created, 'id' );
		AudienceBookingWriter::assign_group( $ids, self::attendance_scope( $params ) );

		foreach ( $created as $booking ) {
			self::announce_overrides( $booking['overridden'], $booking['id'], $booking['plan']['checked']['override_reason'], $booking['plan']['checked']['reasons'], $booking['plan']['slot'], $user_id );
			/** This action is documented in AudienceBookingService::create(). */
			do_action( 'ffc_audience_booking_created', $booking['id'] );
		}

		return new AudienceBookingOutcome(
			201,
			array(
				'success'     => true,
				'booking_id'  => $ids[0],
				'booking_ids' => $ids,
				'message'     => sprintf(
					/* translators: %d: how many spaces the event was booked in. */
					_n( 'Booking created in %d space.', 'Booking created in %d spaces.', count( $ids ), 'ffcertificate' ),
					count( $ids )
				),
			)
		);
	}

	/**
	 * How an event in several spaces counts attendance (#3348): one list for
	 * the whole event when the request asks for it, one per space otherwise.
	 *
	 * @param array<string, mixed> $params The request parameters the controller read.
	 * @return string {@see AudienceEventAttendance::SCOPE_SPACE} or {@see AudienceEventAttendance::SCOPE_EVENT}.
	 */
	public static function attendance_scope( array $params ): string {
		return AudienceEventAttendance::SCOPE_EVENT === ( $params['attendance_scope'] ?? null ) ? AudienceEventAttendance::SCOPE_EVENT : AudienceEventAttendance::SCOPE_SPACE;
	}

	/**
	 * A refusal about one space of an event, its message led by the space's
	 * name (#3348).
	 *
	 * @param AudienceBookingOutcome $outcome The space's refusal.
	 * @param string                 $name    The space.
	 * @return AudienceBookingOutcome
	 */
	public static function in_space( AudienceBookingOutcome $outcome, string $name ): AudienceBookingOutcome {
		$body = $outcome->body;
		if ( isset( $body['message'] ) && is_string( $body['message'] ) ) {
			$body['message'] = self::space_message( $name, $body['message'] );
		}
		return new AudienceBookingOutcome( $outcome->status, $body );
	}

	/**
	 * A message about one space of an event, led by the space's name (#3348).
	 *
	 * @param string $name    The space.
	 * @param string $message What went wrong there.
	 * @return string
	 */
	public static function space_message( string $name, string $message ): string {
		/* translators: 1: a space's name, 2: what went wrong there. */
		return sprintf( __( '%1$s: %2$s', 'ffcertificate' ), $name, $message );
	}

	/**
	 * Add one space's request for confirmation to the ones gathered so far
	 * (#3348): every reason named with its space, the conflicts and the dates
	 * that collide added up.
	 *
	 * @param AudienceBookingOutcome|null $gathered The confirmation so far.
	 * @param AudienceBookingOutcome      $outcome  This space's.
	 * @param string                      $name     This space.
	 * @return AudienceBookingOutcome
	 */
	private static function gather_confirmation( ?AudienceBookingOutcome $gathered, AudienceBookingOutcome $outcome, string $name ): AudienceBookingOutcome {
		$body            = $outcome->body;
		$body['reasons'] = array_map(
			static function ( $reason ) use ( $name ): array {
				$reason            = (array) $reason;
				$reason['message'] = self::space_message( $name, (string) ( $reason['message'] ?? '' ) );
				return $reason;
			},
			is_array( $body['reasons'] ?? null ) ? $body['reasons'] : array()
		);
		if ( null === $gathered ) {
			return new AudienceBookingOutcome( $outcome->status, $body );
		}

		$merged = $gathered->body;
		foreach ( array( 'reasons', 'conflicts' ) as $key ) {
			$merged[ $key ] = array_merge( is_array( $merged[ $key ] ?? null ) ? $merged[ $key ] : array(), is_array( $body[ $key ] ?? null ) ? $body[ $key ] : array() );
		}
		$merged['colliding_dates'] = array_values( array_unique( array_merge( (array) ( $merged['colliding_dates'] ?? array() ), (array) ( $body['colliding_dates'] ?? array() ) ) ) );
		$merged['reason_required'] = $merged['reason_required'] ?? $body['reason_required'] ?? null;
		return new AudienceBookingOutcome( $gathered->status, $merged );
	}

	/**
	 * Edit or move a booking (#2243).
	 *
	 * The booking keeps its id, so its participants, attendance and
	 * invitations stay with it, and its participants receive one "changed"
	 * e-mail. A request without a date changes the description only. A
	 * request with one moves the booking within its own calendar, through the
	 * same checks a new booking passes: the rules, and the room's other
	 * bookings, which a bypass holder may override with a reason. A booking
	 * whose first day has come keeps its date, hours and space, so the
	 * attendance taken stays true to where and when it happened.
	 *
	 * Who may edit is who may cancel: the owner, or a holder of the
	 * calendar's bypass where the calendar allows it.
	 *
	 * @param int                  $booking_id The booking.
	 * @param array<string, mixed> $params     The request parameters the controller read.
	 * @param int                  $user_id    The caller.
	 * @return AudienceBookingOutcome
	 */
	public static function update( int $booking_id, array $params, int $user_id ): AudienceBookingOutcome {
		$booking = AudienceBookingReader::get_by_id( $booking_id );
		if ( ! $booking ) {
			return AudienceBookingOutcome::refusal( 404, __( 'Booking not found.', 'ffcertificate' ) );
		}
		if ( 'active' !== $booking->status ) {
			return AudienceBookingOutcome::refusal( 400, __( 'Only an active booking can be changed.', 'ffcertificate' ) );
		}

		$before = array(
			'environment_id' => (int) $booking->environment_id,
			'booking_date'   => (string) $booking->booking_date,
			'end_date'       => isset( $booking->end_date ) ? (string) $booking->end_date : null,
			'time_mode'      => isset( $booking->time_mode ) ? (string) $booking->time_mode : null,
			'start_time'     => (string) $booking->start_time,
			'end_time'       => (string) $booking->end_time,
			'description'    => (string) $booking->description,
		);

		// Without a date the request changes the description only.
		if ( '' === (string) ( $params['booking_date'] ?? null ) ) {
			$description = (string) ( $params['description'] ?? null );
			$length      = mb_strlen( $description );
			if ( $length < 15 || $length > 300 ) {
				return AudienceBookingOutcome::refusal( 400, __( 'Description must be between 15 and 300 characters.', 'ffcertificate' ) );
			}
			if ( $description === $before['description'] ) {
				return new AudienceBookingOutcome(
					200,
					array(
						'success' => true,
						'changed' => false,
						'message' => __( 'Nothing changed.', 'ffcertificate' ),
					)
				);
			}
			if ( ! AudienceBookingWriter::update( $booking_id, array( 'description' => $description ) ) ) {
				return AudienceBookingOutcome::refusal( 500, __( 'Failed to change booking.', 'ffcertificate' ) );
			}
			self::announce_change( $booking_id, $before );
			return self::changed_response();
		}

		// A booking whose first day has come keeps its date, hours and space.
		if ( $before['booking_date'] <= AudienceBookingRules::today() ) {
			return AudienceBookingOutcome::refusal( 400, __( 'This booking has started: only its description can change.', 'ffcertificate' ), 'booking_started' );
		}

		$slot = self::slot( $params, $user_id );
		if ( $slot instanceof AudienceBookingOutcome ) {
			return $slot;
		}

		// A booking moves within its own calendar.
		$current = AudienceEnvironmentRepository::get_by_id( $before['environment_id'] );
		if ( ! $current || (int) $current->schedule_id !== $slot['schedule_id'] ) {
			return AudienceBookingOutcome::refusal( 400, __( 'A booking can only move to a space of its own calendar.', 'ffcertificate' ) );
		}

		$checked = self::check_rules_and_conflicts( $slot, $params, $user_id, $booking_id );
		if ( $checked instanceof AudienceBookingOutcome ) {
			return $checked;
		}

		$data = array(
			'environment_id' => $slot['environment_id'],
			'booking_date'   => $slot['booking_date'],
			'end_date'       => $slot['end_date'],
			'start_time'     => $slot['start_time'],
			'end_time'       => $slot['end_time'],
			'is_all_day'     => $slot['is_all_day'] ? 1 : 0,
			'time_mode'      => $slot['time_mode'],
			'skip_blocked'   => $slot['skip_blocked'],
			'description'    => $slot['description'],
		);
		if ( ! empty( $checked['conflicts'] ) ) {
			$data['override_ids']  = array_map( static fn( $conflict ): int => (int) $conflict->id, $checked['conflicts'] );
			$data['override_note'] = $checked['override_reason'];
		}

		$overridden = array();
		if ( ! AudienceBookingWriter::move( $booking_id, $data, $overridden ) ) {
			if ( AudienceBookingReader::is_cancelled( $booking_id ) ) {
				return AudienceBookingOutcome::refusal( 400, __( 'Only an active booking can be changed.', 'ffcertificate' ) );
			}
			return AudienceBookingOutcome::refusal( 500, __( 'Failed to change booking.', 'ffcertificate' ) );
		}

		self::announce_overrides( $overridden, $booking_id, $checked['override_reason'], $checked['reasons'], $slot, $user_id );
		self::announce_change( $booking_id, $before );

		return self::changed_response();
	}

	/**
	 * Cancel a booking, or a date of a weekly series and every later one.
	 *
	 * @param array<string, mixed> $params The request parameters the controller read.
	 * @return AudienceBookingOutcome
	 */
	public static function cancel( array $params ): AudienceBookingOutcome {
		$booking_id = ( $params['id'] ?? null );
		$reason     = ( $params['reason'] ?? null );

		// Validate reason.
		if ( ! is_string( $reason ) || mb_strlen( trim( $reason ) ) < AudienceBookingRules::CANCEL_REASON_MIN ) {
			return new AudienceBookingOutcome(
				400,
				array(
					'success' => false,
					'message' => sprintf(
						/* translators: %d: fewest characters */
						__( 'Write a cancellation reason of at least %d characters.', 'ffcertificate' ),
						AudienceBookingRules::CANCEL_REASON_MIN
					),
				)
			);
		}

		$booking = AudienceBookingReader::get_by_id( $booking_id );
		if ( ! $booking ) {
			return new AudienceBookingOutcome(
				404,
				array(
					'success' => false,
					'message' => __( 'Booking not found.', 'ffcertificate' ),
				)
			);
		}

		if ( 'cancelled' === $booking->status ) {
			return new AudienceBookingOutcome(
				400,
				array(
					'success' => false,
					'message' => __( 'Booking is already cancelled.', 'ffcertificate' ),
				)
			);
		}

		// Every space of an event goes at once, told in one e-mail (#3348).
		$following = AudienceBookingSeries::SCOPE_FOLLOWING === ( $params['scope'] ?? null ) && (int) ( $booking->series_id ?? 0 ) > 0;
		if ( AudienceBookingGroup::wants_all( $booking, $params['spaces'] ?? null ) ) {
			$cancelled = AudienceBookingGroup::cancel( $booking, $reason, $following );
			if ( array() === $cancelled ) {
				return AudienceBookingOutcome::refusal( 400, __( 'Booking is already cancelled.', 'ffcertificate' ) );
			}

			return new AudienceBookingOutcome(
				200,
				array(
					'success'   => true,
					'cancelled' => $cancelled,
					'message'   => sprintf(
						/* translators: %d: how many bookings of the event were cancelled, across its spaces. */
						_n( '%d booking of the event cancelled.', '%d bookings of the event cancelled.', count( $cancelled ), 'ffcertificate' ),
						count( $cancelled )
					),
				)
			);
		}
		if ( AudienceBookingGroup::holds_the_list( $booking ) ) {
			return AudienceBookingOutcome::refusal( 400, AudienceBookingGroup::holds_the_list_message() );
		}

		// A date of a weekly series may take every later date with it, and
		// the series is told in one e-mail (#2243).
		if ( $following ) {
			$cancelled = AudienceBookingSeries::cancel_following( $booking, $reason );
			if ( array() === $cancelled ) {
				return new AudienceBookingOutcome(
					400,
					array(
						'success' => false,
						'message' => __( 'Booking is already cancelled.', 'ffcertificate' ),
					)
				);
			}

			return new AudienceBookingOutcome(
				200,
				array(
					'success'   => true,
					'cancelled' => $cancelled,
					'message'   => sprintf(
						/* translators: %d: how many dates of the series were cancelled. */
						_n( '%d date of the series cancelled.', '%d dates of the series cancelled.', count( $cancelled ), 'ffcertificate' ),
						count( $cancelled )
					),
				)
			);
		}

		// Cancel the booking. A request that lost the race to another one
		// changes nothing and is told so, without a second e-mail (#2243).
		$result = AudienceBookingWriter::cancel( $booking_id, $reason );

		if ( ! $result && AudienceBookingReader::is_cancelled( (int) $booking_id ) ) {
			return new AudienceBookingOutcome(
				400,
				array(
					'success' => false,
					'message' => __( 'Booking is already cancelled.', 'ffcertificate' ),
				)
			);
		}

		if ( ! $result ) {
			return new AudienceBookingOutcome(
				500,
				array(
					'success' => false,
					'message' => __( 'Failed to cancel booking.', 'ffcertificate' ),
				)
			);
		}

		/**
		 * Fires after an audience booking is cancelled.
		 *
		 * @param int                  $booking_id The cancelled booking.
		 * @param string               $reason     The cancellation reason.
		 * @param array<string, mixed> $context    Empty for one booking; for dates of a weekly
		 *                                         series cancelled together, `series_lead` (the
		 *                                         first id), `series_ids` and `series_dates`; for
		 *                                         every space of an event (#3348), `group_lead`
		 *                                         (the booking that announces it), `group_spaces`
		 *                                         and `series_ids` (that space's dates).
		 */
		do_action( 'ffc_audience_booking_cancelled', $booking_id, $reason, array() );

		return new AudienceBookingOutcome(
			200,
			array(
				'success' => true,
				'message' => __( 'Booking cancelled successfully.', 'ffcertificate' ),
			)
		);
	}

	/**
	 * Read and check the when, where and text of a booking request: the space
	 * and its calendar, the caller's permission to book there, the dates, the
	 * hours and the description (#2243). Shared by creating and editing a
	 * booking, so both refuse the same things the same way.
	 *
	 * @param array<string, mixed> $params  The request parameters the controller read.
	 * @param int                  $user_id The caller.
	 * @return array{environment: EnvironmentRow, schedule: ScheduleRow, environment_id: int, schedule_id: int, booking_date: string, end_date: string, is_range: bool, is_all_day: bool, start_time: string, end_time: string, time_mode: string, skip_blocked: bool, description: string}|AudienceBookingOutcome
	 */
	private static function slot( array $params, int $user_id ) {
		$environment_id = (int) ( $params['environment_id'] ?? null );
		$booking_date   = (string) ( $params['booking_date'] ?? null );
		$is_all_day     = ! empty( $params['is_all_day'] );
		$start_time     = (string) ( $params['start_time'] ?? null );
		$end_time       = (string) ( $params['end_time'] ?? null );
		$description    = (string) ( $params['description'] ?? null );
		$end_date       = (string) ( $params['end_date'] ?? null );
		$time_mode      = (string) ( $params['time_mode'] ?? null );
		$time_mode      = '' === $time_mode ? 'daily' : $time_mode;
		$skip_blocked   = ! empty( $params['skip_blocked'] );

		// Validate environment exists.
		$environment = AudienceEnvironmentRepository::get_by_id( $environment_id );
		if ( ! $environment ) {
			return AudienceBookingOutcome::refusal( 400, __( 'Invalid environment.', 'ffcertificate' ) );
		}

		$schedule_id = (int) $environment->schedule_id;

		// Check user permission on this schedule. Holding the audience bypass
		// capability is a permission to book even where the calendar's toggle
		// keeps the rules on.
		if ( ! AudienceScheduleRepository::user_has_bypass_capability() && ! AudienceScheduleRepository::user_can_book( $schedule_id, $user_id ) ) {
			return AudienceBookingOutcome::refusal( 403, __( 'You do not have permission to book on this calendar.', 'ffcertificate' ) );
		}

		// An inactive calendar or space refuses every caller (#1859).
		$schedule = AudienceScheduleRepository::get_by_id( $schedule_id );
		if ( ! $schedule || 'active' !== ( $schedule->status ?? 'active' ) || 'active' !== ( $environment->status ?? 'active' ) ) {
			return AudienceBookingOutcome::refusal( 400, __( 'This calendar is not accepting bookings.', 'ffcertificate' ), 'inactive' );
		}

		if ( ! \FreeFormCertificate\Core\DateFormatter::is_valid_date( $booking_date ) ) {
			return AudienceBookingOutcome::refusal( 400, __( 'Invalid date format.', 'ffcertificate' ) );
		}

		// The booking shape the calendar accepts (#2404). No bypass lifts it:
		// it is what the calendar is for, not a rule a booking may break.
		if ( 0 === (int) ( $schedule->allow_time_selection ?? 1 ) ) {
			$is_all_day = true;
		}

		// A range covers every day from the start date to the end date, both included.
		$is_range = '' !== $end_date && $end_date !== $booking_date;
		if ( $is_range ) {
			if ( 0 === (int) ( $schedule->allow_multi_day ?? 1 ) ) {
				return AudienceBookingOutcome::refusal( 400, __( 'This calendar takes bookings of one day only.', 'ffcertificate' ), 'single_day_only' );
			}

			if ( ! \FreeFormCertificate\Core\DateFormatter::is_valid_date( $end_date ) || $end_date < $booking_date ) {
				return AudienceBookingOutcome::refusal( 400, __( 'The end date must be a valid date on or after the start date.', 'ffcertificate' ) );
			}

			if ( AudienceBookingRules::range_length( $booking_date, $end_date ) > AudienceBookingRules::max_range_days() ) {
				/* translators: %d: the most consecutive days one booking may cover. */
				return AudienceBookingOutcome::refusal( 400, sprintf( __( 'A booking can cover at most %d consecutive days.', 'ffcertificate' ), AudienceBookingRules::max_range_days() ) );
			}
		} else {
			$end_date = $booking_date;
		}

		if ( ! in_array( $time_mode, array( 'daily', 'span' ), true ) ) {
			return AudienceBookingOutcome::refusal( 400, __( 'Invalid time mode.', 'ffcertificate' ) );
		}

		// Skipping blocked days only means something for a range.
		$skip_blocked = $is_range && $skip_blocked;

		// All day is the space's opening window for that day. A whole-day
		// range is a span from the first day's opening to the last day's
		// closing, so each day it covers takes its own window (#2404).
		if ( $is_all_day ) {
			$whole      = self::whole_day_hours( $environment_id, $booking_date, $end_date, $skip_blocked );
			$start_time = $whole['start_time'];
			$end_time   = $whole['end_time'];
			$time_mode  = $is_range ? 'span' : $time_mode;
		}

		// A time the space's working hours did not supply is checked here, or
		// a value such as "9" would be stored and compared as text (#2691).
		if ( ! \FreeFormCertificate\Core\DateFormatter::is_valid_time( $start_time ) || ! \FreeFormCertificate\Core\DateFormatter::is_valid_time( $end_time ) ) {
			return AudienceBookingOutcome::refusal( 400, __( 'Invalid time format.', 'ffcertificate' ) );
		}

		// Validate time range. A span runs from one day to another, so its start may come after its end.
		$is_span = $is_range && 'span' === $time_mode;
		if ( ! $is_span && $start_time >= $end_time ) {
			return AudienceBookingOutcome::refusal( 400, __( 'End time must be after start time.', 'ffcertificate' ) );
		}

		// Validate description length.
		$desc_length = mb_strlen( $description );
		if ( $desc_length < 15 || $desc_length > 300 ) {
			return AudienceBookingOutcome::refusal( 400, __( 'Description must be between 15 and 300 characters.', 'ffcertificate' ) );
		}

		return array(
			'environment'    => $environment,
			'schedule'       => $schedule,
			'environment_id' => $environment_id,
			'schedule_id'    => $schedule_id,
			'booking_date'   => $booking_date,
			'end_date'       => $end_date,
			'is_range'       => $is_range,
			'is_all_day'     => $is_all_day,
			'start_time'     => $start_time,
			'end_time'       => $end_time,
			'time_mode'      => $time_mode,
			'skip_blocked'   => $skip_blocked,
			'description'    => $description,
		);
	}

	/**
	 * The hours a whole-day booking takes (#2404): the space's opening window
	 * for one day, and for a range a span from the opening of the first day
	 * it books to the closing of the last, so each day it covers takes its
	 * own window. A skipped first or last day lends nothing to the ends.
	 * Shared by the booking and its conflict check, so both read the same.
	 *
	 * @param int    $environment_id Environment ID.
	 * @param string $booking_date   First date (Y-m-d).
	 * @param string $end_date       Last date (Y-m-d), the first for one day.
	 * @param bool   $skip_blocked   Whether a range leaves blocked days out.
	 * @return array{start_time: string, end_time: string}
	 */
	public static function whole_day_hours( int $environment_id, string $booking_date, string $end_date, bool $skip_blocked ): array {
		$window = AudienceBookingRules::all_day_window( $environment_id, $booking_date );
		$hours  = array(
			'start_time' => $window['start'],
			'end_time'   => $window['end'],
		);
		if ( $end_date === $booking_date || '' === $end_date ) {
			return $hours;
		}

		$booked = AudienceBookingRules::occurrences( $environment_id, $booking_date, $end_date, $hours['start_time'], $hours['end_time'], 'span', $skip_blocked )['days'];
		if ( ! empty( $booked ) ) {
			$hours['start_time'] = AudienceBookingRules::all_day_window( $environment_id, $booked[0]['date'] )['start'];
			$hours['end_time']   = AudienceBookingRules::all_day_window( $environment_id, $booked[ count( $booked ) - 1 ]['date'] )['end'];
		}
		return $hours;
	}

	/**
	 * Check a booking's days against the calendar's rules and the room's other
	 * bookings (#2243). A caller without the bypass is refused on the first
	 * broken rule; one who may override is asked to confirm, and an override
	 * that takes days from other bookings needs a reason. Shared by creating
	 * and moving a booking; a moved booking never clashes with itself.
	 *
	 * @param array<string, mixed> $slot       What {@see self::slot()} returned.
	 * @param array<string, mixed> $params     The request parameters the controller read.
	 * @param int                  $user_id    The caller.
	 * @param int                  $exclude_id The booking being moved; 0 on create.
	 * @phpstan-param array{environment: EnvironmentRow, schedule: ScheduleRow, environment_id: int, schedule_id: int, booking_date: string, end_date: string, is_range: bool, is_all_day: bool, start_time: string, end_time: string, time_mode: string, skip_blocked: bool, description: string} $slot
	 * @return array{reasons: list<array{code: string, message: string}>, conflicts: list<BookingRow>, override_reason: string}|AudienceBookingOutcome
	 */
	private static function check_rules_and_conflicts( array $slot, array $params, int $user_id, int $exclude_id ) {
		$schedule         = $slot['schedule'];
		$environment      = $slot['environment'];
		$schedule_id      = $slot['schedule_id'];
		$environment_id   = $slot['environment_id'];
		$confirm_override = ! empty( $params['confirm_override'] );
		$override_reason  = trim( (string) ( $params['override_reason'] ?? null ) );

		$has_bypass = AudienceScheduleRepository::user_has_bypass( $schedule_id, $user_id );

		// The days this booking takes, after any skipped blocked days.
		$plan = AudienceBookingRules::occurrences( $environment_id, $slot['booking_date'], $slot['end_date'], $slot['start_time'], $slot['end_time'], $slot['time_mode'], $slot['skip_blocked'] );
		if ( empty( $plan['days'] ) ) {
			return AudienceBookingOutcome::refusal( 400, __( 'Every day of the range is blocked.', 'ffcertificate' ) );
		}

		// The rules, checked on every day. A caller without the bypass is refused on the first one.
		$reasons = array();
		foreach ( $plan['days'] as $day ) {
			foreach ( AudienceBookingRules::violations( $schedule, $environment, $day['date'], $day['start_time'], $day['end_time'] ) as $reason ) {
				$reasons[ $reason['code'] ] = $reason;
			}
		}
		$reasons = array_values( $reasons );
		if ( ! empty( $reasons ) && ! $has_bypass ) {
			return AudienceBookingOutcome::refusal( 400, $reasons[0]['message'], $reasons[0]['code'], $reasons );
		}

		// Time slot conflicts (environment double-booking), checked on every day.
		$conflicts       = array();
		$colliding_dates = array();
		foreach ( $plan['days'] as $day ) {
			$found = AudienceBookingReader::get_conflicts( $environment_id, $day['date'], $day['start_time'], $day['end_time'], $exclude_id > 0 ? $exclude_id : null );
			if ( ! empty( $found ) ) {
				$colliding_dates[] = $day['date'];
				foreach ( $found as $conflict ) {
					$conflicts[ (int) $conflict->id ] = $conflict;
				}
			}
		}
		$conflicts = array_values( $conflicts );
		if ( ! empty( $conflicts ) ) {
			if ( ! AudienceScheduleRepository::user_can_override_conflicts( $schedule_id, $user_id ) ) {
				$refused = AudienceBookingOutcome::refusal( 400, __( 'This time slot is already booked for this environment.', 'ffcertificate' ), AudienceBookingRules::CONFLICT );
				$refused = $refused->with( 'colliding_dates', $colliding_dates );
				return $refused;
			}
			// Overriding takes only the days that clash (#2243): the other
			// booking keeps its other days, attendance and invitations.
			$conflict_reason            = AudienceBookingRules::reason( AudienceBookingRules::CONFLICT );
			$conflict_reason['message'] = __( 'This time slot is already booked for this environment. Confirming cancels that booking on the days that clash; its other days stay booked.', 'ffcertificate' );
			$reasons[]                  = $conflict_reason;
		}

		// Breaking a rule or a conflict needs an explicit confirmation.
		if ( ! empty( $reasons ) && ! $confirm_override ) {
			return new AudienceBookingOutcome(
				409,
				array(
					'success'         => false,
					'code'            => 'override_confirmation_required',
					'message'         => __( 'This booking breaks the calendar rules. Confirm to book anyway.', 'ffcertificate' ),
					'reasons'         => $reasons,
					'colliding_dates' => $colliding_dates,
					'reason_required' => empty( $conflicts ) ? null : array(
						'min' => AudienceBookingRules::OVERRIDE_REASON_MIN,
						'max' => AudienceBookingRules::OVERRIDE_REASON_MAX,
					),
					'conflicts'       => array_map(
						static function ( $b ) {
							return array(
								'id'          => (int) $b->id,
								'start_time'  => $b->start_time,
								'end_time'    => $b->end_time,
								'description' => $b->description ?? '',
							);
						},
						$conflicts
					),
				)
			);
		}

		// The people who lose days are told why, in the operator's words (#2243).
		if ( ! empty( $conflicts ) ) {
			$reason_length = mb_strlen( $override_reason );
			if ( $reason_length < AudienceBookingRules::OVERRIDE_REASON_MIN || $reason_length > AudienceBookingRules::OVERRIDE_REASON_MAX ) {
				return AudienceBookingOutcome::refusal(
					400,
					/* translators: 1: fewest characters, 2: most characters. */
					sprintf( __( 'Write why the other booking gives way, between %1$d and %2$d characters. It is sent to the people who lose those days.', 'ffcertificate' ), AudienceBookingRules::OVERRIDE_REASON_MIN, AudienceBookingRules::OVERRIDE_REASON_MAX ),
					'override_reason_required'
				);
			}
		}

		return array(
			'reasons'         => $reasons,
			'conflicts'       => $conflicts,
			'override_reason' => $override_reason,
		);
	}

	/**
	 * Tell the other listeners which bookings gave way to a confirmed
	 * override, and write the override to the activity log (#1859, #2243).
	 * Shared by creating and moving a booking.
	 *
	 * @param array<int, list<string>> $overridden      Each booking that gave way and the days it lost; empty when cancelled whole.
	 * @param int                      $booking_id      The booking that took the slot.
	 * @param string                   $override_reason The operator's reason.
	 * @param array<int, mixed>        $reasons         The rules broken and conflicts overridden.
	 * @param array<string, mixed>     $slot            What {@see self::slot()} returned.
	 * @param int                      $user_id         The caller.
	 * @phpstan-param list<array{code: string, message: string}> $reasons
	 * @return void
	 */
	private static function announce_overrides( array $overridden, int $booking_id, string $override_reason, array $reasons, array $slot, int $user_id ): void {
		$cancelled_ids = array();
		$trimmed       = array();
		foreach ( $overridden as $overridden_id => $lost_days ) {
			if ( empty( $lost_days ) ) {
				$cancelled_ids[] = (int) $overridden_id;
			} else {
				$trimmed[ (int) $overridden_id ] = $lost_days;
			}

			/**
			 * Fires when a booking gives way to a confirmed override (#1859):
			 * cancelled whole, or only on the days that clashed (#2243).
			 *
			 * @since 6.40.0
			 * @param int      $overridden_id The booking that gave way.
			 * @param int      $booking_id    The booking that took the slot.
			 * @param string   $reason        The operator's reason.
			 * @param string[] $lost_days     The days it lost (Y-m-d); empty when it was cancelled whole.
			 */
			do_action( 'ffc_audience_booking_overridden', (int) $overridden_id, (int) $booking_id, $override_reason, $lost_days );
		}

		if ( ! empty( $reasons ) ) {
			\FreeFormCertificate\Core\ActivityLog::log(
				'audience_booking_override',
				\FreeFormCertificate\Core\ActivityLog::LEVEL_WARNING,
				array(
					'booking_id'         => (int) $booking_id,
					'schedule_id'        => $slot['schedule_id'],
					'environment_id'     => $slot['environment_id'],
					'booking_date'       => $slot['booking_date'],
					'start_time'         => $slot['start_time'],
					'end_time'           => $slot['end_time'],
					'reasons'            => array_column( $reasons, 'code' ),
					'cancelled_bookings' => $cancelled_ids,
					'trimmed_bookings'   => $trimmed,
					'override_reason'    => $override_reason,
					'confirmed_at'       => time(),
				),
				$user_id
			);
		}
	}

	/**
	 * The distinct positive integers of a request's id list.
	 *
	 * @param mixed $ids The raw parameter.
	 * @return list<int>
	 */
	public static function positive_ids( $ids ): array {
		if ( ! is_array( $ids ) ) {
			return array();
		}

		$out = array();
		foreach ( $ids as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$out[ (int) $id ] = (int) $id;
			}
		}

		return array_values( $out );
	}

	/**
	 * Why the caller may not book these participants, or null when it may (#2243).
	 *
	 * The calendar only offers a booker their own audiences, but the route
	 * took any ids, so a caller who could book anywhere could reach every
	 * member of any audience: the e-mail, the dashboard, the check-in and the
	 * post-event invite. Whoever may book any audience
	 * ({@see AudienceBookingRules::can_book_any_audience()}: the bypass or the
	 * right to manage audiences) books any of them, and people by name;
	 * everyone else books the audiences they belong to, or one of those
	 * audiences' ancestors, as the calendar offers them. Every id must exist.
	 *
	 * @param string     $booking_type `audience` or `individual`.
	 * @param array<int> $audience_ids Requested audiences.
	 * @param array<int> $user_ids     Requested people.
	 * @param int        $user_id      The caller.
	 * @return AudienceBookingOutcome|null
	 */
	public static function participant_refusal( string $booking_type, array $audience_ids, array $user_ids, int $user_id ): ?AudienceBookingOutcome {
		// Each id below costs a lookup, so a request names a bounded number (#2691).
		if ( count( $user_ids ) > self::MAX_PARTICIPANT_IDS || count( $audience_ids ) > self::MAX_PARTICIPANT_IDS ) {
			/* translators: %d: the most people or audiences one booking may name. */
			return AudienceBookingOutcome::refusal( 400, sprintf( __( 'A booking can name at most %d people or audiences.', 'ffcertificate' ), self::MAX_PARTICIPANT_IDS ), 'too_many_participants' );
		}

		$privileged = AudienceBookingRules::can_book_any_audience();

		if ( 'individual' === $booking_type && ! AudienceBookingRules::can_book_individuals() ) {
			return AudienceBookingOutcome::refusal( 403, __( 'You do not have permission to book for individual users.', 'ffcertificate' ) );
		}

		foreach ( $user_ids as $id ) {
			if ( ! get_userdata( $id ) ) {
				return AudienceBookingOutcome::refusal( 400, __( 'One of the selected users does not exist.', 'ffcertificate' ) );
			}
		}

		$own_ids = null;
		foreach ( $audience_ids as $id ) {
			if ( null === AudienceReader::get_by_id( $id ) ) {
				return AudienceBookingOutcome::refusal( 400, __( 'One of the selected audiences does not exist.', 'ffcertificate' ) );
			}
			if ( $privileged ) {
				continue;
			}
			if ( null === $own_ids ) {
				$own_ids = array_map( static fn( $audience ): int => (int) $audience->id, AudienceReader::get_user_audiences( $user_id, true ) );
			}
			if ( ! in_array( $id, $own_ids, true ) ) {
				return AudienceBookingOutcome::refusal( 403, __( 'You can only book for audiences you belong to.', 'ffcertificate' ) );
			}
		}

		return null;
	}

	/**
	 * Tell the listeners a booking changed (#2243).
	 *
	 * @param int                  $booking_id The booking.
	 * @param array<string, mixed> $before     Its date, hours, space and description before the change.
	 * @return void
	 */
	private static function announce_change( int $booking_id, array $before ): void {
		/**
		 * Fires after an audience booking is edited or moved (#2243).
		 *
		 * @since 6.43.0
		 * @param int                  $booking_id The booking, under the same id.
		 * @param array<string, mixed> $before     `environment_id`, `booking_date`, `end_date`, `time_mode`, `start_time`, `end_time` and `description` before the change.
		 */
		do_action( 'ffc_audience_booking_changed', $booking_id, $before );
	}

	/**
	 * The answer to a change that was saved.
	 *
	 * @return AudienceBookingOutcome
	 */
	private static function changed_response(): AudienceBookingOutcome {
		return new AudienceBookingOutcome(
			200,
			array(
				'success' => true,
				'changed' => true,
				'message' => __( 'Booking changed. Its participants will be told.', 'ffcertificate' ),
			)
		);
	}
}
