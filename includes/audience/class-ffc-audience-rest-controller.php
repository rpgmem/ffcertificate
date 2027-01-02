<?php
/**
 * Audience REST Controller
 *
 * Handles REST API endpoints for audience booking system.
 *
 * Endpoints:
 * - GET  /ffc/v1/audience/bookings       - Get bookings for date range
 * - POST /ffc/v1/audience/bookings       - Create a new booking
 * - DELETE /ffc/v1/audience/bookings/{id} - Cancel a booking
 *
 * @package FreeFormCertificate\Audience
 * @since 4.5.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Scheduling\ClosedDateKind;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST API controller for audience endpoints.
 *
 * @phpstan-import-type EnvironmentRow from AudienceEnvironmentRepository
 * @phpstan-import-type ScheduleRow from AudienceScheduleRepository
 * @phpstan-import-type BookingRow from AudienceBookingReader
 */
class AudienceRestController {

	use \FreeFormCertificate\Security\ReadRateLimitGuardTrait;

	/**
	 * Namespace for REST routes
	 */
	private const NAMESPACE = 'ffc/v1';

	/**
	 * Resource base
	 */
	private const REST_BASE = 'audience';

	/**
	 * Most days one `GET /bookings` may cover, both ends included (#2243).
	 * The month view shows up to six weeks, so 62 leaves room for both.
	 */
	public const MAX_READ_SPAN_DAYS = 62;

	/**
	 * The most people, or audiences, one booking or conflict check may name (#2691).
	 *
	 * @var int
	 */
	public const MAX_PARTICIPANT_IDS = AudienceBookingService::MAX_PARTICIPANT_IDS;

	/**
	 * Register REST routes
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// Get bookings.
		register_rest_route(
			self::NAMESPACE,
			'/' . self::REST_BASE . '/bookings',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_bookings' ),
				'permission_callback' => array( $this, 'check_read_permission' ),
				'args'                => array(
					'schedule_id'    => array(
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					// The calendars a page lists (#3388), separated by commas.
					'schedule_ids'   => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'environment_id' => array(
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					// One audience and its sub-audiences (#3350).
					'audience_id'    => array(
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'start_date'     => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'end_date'       => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		// Create booking.
		register_rest_route(
			self::NAMESPACE,
			'/' . self::REST_BASE . '/bookings',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_booking' ),
				'permission_callback' => array( $this, 'check_write_permission' ),
				'args'                => array(
					'environment_id'   => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					// More spaces of the same calendar for the same event (#3348):
					// one booking each, tied together; `environment_id` is the first.
					'environment_ids'  => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'integer' ),
						'default' => array(),
					),
					// How such an event counts attendance (#3348).
					'attendance_scope' => array(
						'type'    => 'string',
						'enum'    => array( 'space', 'event' ),
						'default' => 'space',
					),
					'booking_date'     => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'start_time'       => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'end_time'         => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'booking_type'     => array(
						'type'              => 'string',
						'required'          => true,
						'enum'              => array( 'audience', 'individual' ),
						'sanitize_callback' => 'sanitize_text_field',
					),
					'description'      => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_textarea_field',
					),
					'audience_ids'     => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'integer' ),
						'default' => array(),
					),
					'user_ids'         => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'integer' ),
						'default' => array(),
					),
					// A bypass holder's explicit "I agree" to a booking that
					// breaks a rule or overrides a conflict (#1859).
					'confirm_override' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					// Why an override takes days from other bookings, sent to
					// their owners and participants (#2243).
					'override_reason'  => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
					// A weekly series (#2243): the last day it may reach, the
					// dates the booker chose to leave out, and whether this
					// call only lists what each date would meet.
					'repeat_until'     => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'skip_dates'       => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'string' ),
						'default' => array(),
					),
					'preview'          => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		// Cancel booking.
		register_rest_route(
			self::NAMESPACE,
			'/' . self::REST_BASE . '/bookings/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'cancel_booking' ),
				'permission_callback' => array( $this, 'check_cancel_permission' ),
				'args'                => array(
					'id'     => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'reason' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_textarea_field',
					),
					'scope'  => array(
						'type'    => 'string',
						'enum'    => array( 'this', AudienceBookingSeries::SCOPE_FOLLOWING ),
						'default' => 'this',
					),
					// Only this space, or every space of the event (#3348).
					'spaces' => array(
						'type'    => 'string',
						'enum'    => array( 'this', AudienceBookingGroup::SPACES_ALL ),
						'default' => 'this',
					),
				),
			)
		);

		// Edit or move a booking (#2243): the same fields as creating one,
		// except who it is for, which stays as booked.
		register_rest_route(
			self::NAMESPACE,
			'/' . self::REST_BASE . '/bookings/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'update_booking' ),
				'permission_callback' => array( $this, 'check_cancel_permission' ),
				'args'                => array(
					'id'               => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'description'      => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_textarea_field',
					),
					'environment_id'   => array(
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'booking_date'     => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'start_time'       => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'end_time'         => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'confirm_override' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'override_reason'  => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
				),
			)
		);

		// Check conflicts.
		register_rest_route(
			self::NAMESPACE,
			'/' . self::REST_BASE . '/conflicts',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'check_conflicts' ),
				'permission_callback' => array( $this, 'check_conflicts_permission' ),
				'args'                => array(
					'environment_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'booking_date'   => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'start_time'     => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'end_time'       => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'audience_ids'   => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'integer' ),
						'default' => array(),
					),
					'user_ids'       => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'integer' ),
						'default' => array(),
					),
				),
			)
		);
	}

	/**
	 * Check read permission
	 *
	 * Allows non-authenticated users to read bookings for public schedules.
	 *
	 * @since 4.7.0
	 * @return bool
	 */
	public function check_read_permission(): bool {
		// Logged-in users can always read.
		if ( is_user_logged_in() ) {
			return true;
		}

		// Non-logged-in users can read public schedules (read-only calendar view).
		return true;
	}

	/**
	 * Permission callback for the conflict probe (#1861).
	 *
	 * Only the booking form calls it, so it asks what booking asks (#2691):
	 * a logged-in account alone could otherwise probe who is booked on a
	 * given day.
	 *
	 * @since 6.40.0
	 * @return bool
	 */
	public function check_conflicts_permission(): bool {
		return $this->check_write_permission();
	}

	/**
	 * Check write permission
	 *
	 * @return bool
	 */
	public function check_write_permission(): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		// Admin or audience-bypass users can always write (#1859).
		if ( AudienceScheduleRepository::user_has_bypass_capability() ) {
			return true;
		}

		// Check if user has booking permission on at least one schedule.
		// Detailed per-schedule permission is verified inside create_booking().
		return current_user_can( 'ffc_view_own_audience_bookings' );
	}

	/**
	 * Check cancel permission
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool
	 */
	public function check_cancel_permission( \WP_REST_Request $request ): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		$booking_id = $request->get_param( 'id' );
		$booking    = AudienceBookingReader::get_by_id( is_numeric( $booking_id ) ? (int) $booking_id : 0 );

		if ( ! $booking ) {
			return false;
		}

		// Creator can cancel their own booking.
		if ( get_current_user_id() === (int) $booking->created_by ) {
			return true;
		}

		$environment = AudienceEnvironmentRepository::get_by_id( (int) $booking->environment_id );
		if ( ! $environment ) {
			return false;
		}

		// The audience bypass cancels anyone's booking only where the
		// calendar's switch lets it, as it does for creating (#2243); with the
		// switch off its holder needs the cancel-others permission like
		// everyone else, which administrators keep.
		$schedule_id = (int) $environment->schedule_id;
		return AudienceScheduleRepository::user_has_bypass( $schedule_id )
			|| AudienceScheduleRepository::user_can_cancel_others( $schedule_id, get_current_user_id() );
	}

	/**
	 * Resolve the set of schedule IDs the current caller may read.
	 *
	 * The read endpoints have a public `permission_callback`, so this is the
	 * authorization boundary that keeps private-schedule booking data out of
	 * unauthorized responses — mirroring the visibility gate the shortcode
	 * (`AudienceShortcode::render()`) already enforces:
	 *   - admin / audience-bypass users: unrestricted (returns null).
	 *   - logged-in users: public schedules + any they have permission on.
	 *   - anonymous users: active public schedules only.
	 *
	 * @return int[]|null Allowlist of schedule IDs, or null when unrestricted.
	 */
	private function readable_schedule_ids(): ?array {
		if ( AudienceScheduleRepository::user_has_bypass_capability() ) {
			return null;
		}

		if ( is_user_logged_in() ) {
			$schedules = AudienceScheduleRepository::get_by_user_access( get_current_user_id() );
		} else {
			$schedules = AudienceScheduleRepository::get_all(
				array(
					'status'     => 'active',
					'visibility' => 'public',
				)
			);
		}

		$ids = array();
		foreach ( $schedules as $schedule ) {
			$ids[] = (int) $schedule->id;
		}

		return $ids;
	}

	/**
	 * The active environments the month read describes (#1859).
	 *
	 * One environment when the request names it, the active environments of
	 * the schedule when it names a schedule, and otherwise those of every
	 * active schedule the caller may read. An environment or schedule the
	 * caller may not read yields none.
	 *
	 * @param int $schedule_id    Schedule ID (0 for none).
	 * @param int $environment_id Environment ID (0 for none).
	 * @return list<EnvironmentRow>
	 */
	private function environments_in_scope( int $schedule_id, int $environment_id ): array {
		$readable = $this->readable_schedule_ids();

		if ( $environment_id > 0 ) {
			$environment = AudienceEnvironmentRepository::get_by_id( $environment_id );
			if ( ! $environment || 'active' !== ( $environment->status ?? 'active' ) ) {
				return array();
			}
			if ( null !== $readable && ! in_array( (int) $environment->schedule_id, $readable, true ) ) {
				return array();
			}
			return array( $environment );
		}

		if ( $schedule_id > 0 ) {
			$schedule_ids = array( $schedule_id );
		} elseif ( null !== $readable ) {
			$schedule_ids = $readable;
		} else {
			$schedule_ids = array();
			foreach ( AudienceScheduleRepository::get_all( array( 'status' => 'active' ) ) as $schedule ) {
				$schedule_ids[] = (int) $schedule->id;
			}
		}

		$environments = array();
		foreach ( $schedule_ids as $id ) {
			if ( null !== $readable && ! in_array( (int) $id, $readable, true ) ) {
				continue;
			}
			foreach ( AudienceEnvironmentRepository::get_by_schedule( (int) $id, 'active' ) as $environment ) {
				$environments[] = $environment;
			}
		}

		return $environments;
	}

	/**
	 * Get bookings
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function get_bookings( \WP_REST_Request $request ): \WP_REST_Response {
		$start_date     = (string) $request->get_param( 'start_date' );
		$end_date       = (string) $request->get_param( 'end_date' );
		$schedule_id    = $request->get_param( 'schedule_id' );
		$environment_id = $request->get_param( 'environment_id' );

		// The month read is the one a script would loop over to copy the
		// calendar, so it takes the read rate limit, for logged-in callers
		// too, counted by account (#2243). The span cap below bounds one
		// request; this bounds how many.
		$blocked = $this->guard_read( 'audience_bookings', true );
		if ( null !== $blocked ) {
			$data = $blocked->get_error_data();
			$wait = is_array( $data ) && is_array( $data['headers'] ?? null ) ? (int) ( $data['headers']['Retry-After'] ?? 60 ) : 60;
			return new \WP_REST_Response(
				AudienceBookingOutcome::refusal( 429, $blocked->get_error_message(), 'rate_limit_exceeded' )->body,
				429,
				array( 'Retry-After' => (string) max( 1, $wait ) )
			);
		}

		// The read is public, so its span is bounded (#2243): the month view
		// asks for at most six weeks, and anything wider is refused rather
		// than read.
		if ( ! \FreeFormCertificate\Core\DateFormatter::is_valid_date( $start_date )
			|| ! \FreeFormCertificate\Core\DateFormatter::is_valid_date( $end_date )
			|| $end_date < $start_date ) {
			return self::respond( AudienceBookingOutcome::refusal( 400, __( 'Invalid date range.', 'ffcertificate' ) ) );
		}
		if ( AudienceBookingRules::range_length( $start_date, $end_date ) > self::MAX_READ_SPAN_DAYS ) {
			/* translators: %d: the most days one calendar read may cover. */
			return self::respond( AudienceBookingOutcome::refusal( 400, sprintf( __( 'A calendar read can cover at most %d days.', 'ffcertificate' ), self::MAX_READ_SPAN_DAYS ) ) );
		}

		// Build query args. The calendars the caller may read are filtered
		// in the query, so a private calendar's rows are never fetched.
		$args = array(
			'start_date'   => $start_date,
			'end_date'     => $end_date,
			'status'       => null, // Get all statuses.
			'schedule_ids' => $this->readable_schedule_ids(),
		);

		if ( $schedule_id ) {
			$args['schedule_id'] = $schedule_id;
		}

		// A page that lists its calendars reads only those (#3388), and
		// still only those the caller may read.
		$listed = AudienceShortcode::schedule_ids( $request->get_param( 'schedule_ids' ) );
		if ( array() !== $listed ) {
			$args['schedule_ids'] = null === $args['schedule_ids'] ? $listed : array_values( array_intersect( $args['schedule_ids'], $listed ) );
		}

		if ( $environment_id ) {
			$args['environment_id'] = $environment_id;
		}

		// An audience keeps the bookings made for it or for any audience
		// under it (#3350); a booking for named people is made for none. The
		// names a booking is for are in the unfiltered read already, so the
		// filter shows nothing the calendar would not.
		$audience_id = (int) $request->get_param( 'audience_id' );
		if ( $audience_id > 0 ) {
			$args['audience_ids'] = AudienceReader::with_descendants( array( $audience_id ) );
		}

		$bookings = AudienceBookingReader::get_all( $args );

		// Every booking's audiences, in one query.
		$audiences_by_booking = AudienceBookingReader::get_audiences_for_bookings(
			array_map( static fn( $booking ): int => (int) $booking->id, $bookings )
		);

		// The spaces of each event a booking belongs to (#3348).
		$groups = AudienceBookingReader::get_groups( array_map( static fn( $booking ): int => (int) ( $booking->group_id ?? 0 ), $bookings ) );

		// Get user info for each booking.
		$user_id      = get_current_user_id();
		$is_logged_in = is_user_logged_in();
		// Whether the caller cancels others' bookings, per calendar, by the
		// rule the cancel route applies: the bypass where the calendar's
		// switch allows it (#2243), or the cancel-others permission (#2691).
		$cancels_others = array();
		$has_bypass     = static function ( $booking ) use ( &$cancels_others, $user_id ): bool {
			$schedule_id = (int) ( $booking->schedule_id ?? 0 );
			if ( ! isset( $cancels_others[ $schedule_id ] ) ) {
				$cancels_others[ $schedule_id ] = $user_id > 0
					&& ( AudienceScheduleRepository::user_has_bypass( $schedule_id ) || AudienceScheduleRepository::user_can_cancel_others( $schedule_id, $user_id ) );
			}
			return $cancels_others[ $schedule_id ];
		};

		// Transform bookings for response.
		$bookings_data = array_map(
			function ( $booking ) use ( $user_id, $is_logged_in, $has_bypass, $audiences_by_booking, $groups ) {
				$audiences = $audiences_by_booking[ (int) $booking->id ] ?? array();
				$group     = $groups[ (int) ( $booking->group_id ?? 0 ) ] ?? array();
				$spaces    = count( $group ) > 1 ? $group : array();

				// Non-logged-in users get public data (no personal details like created_by).
				if ( ! $is_logged_in ) {
					return array(
						'id'               => $booking->id,
						'environment_id'   => $booking->environment_id,
						'environment_name' => $booking->environment_name ?? '',
						'group_spaces'     => $spaces,
						'booking_date'     => $booking->booking_date,
						'end_date'         => $booking->end_date ?? null,
						'time_mode'        => $booking->time_mode ?? null,
						'days'             => AudienceBookingRules::booked_days( (string) $booking->booking_date, $booking->end_date ?? null, $booking->skipped_dates ?? null ),
						'day_times'        => (object) AudienceBookingRules::day_times_map( $booking ),
						'date_label'       => AudienceBookingRules::date_label( (string) $booking->booking_date, $booking->end_date ?? null, static fn( string $date ): string => \FreeFormCertificate\Core\DateFormatter::format_wallclock_date( $date ) ),
						'start_time'       => $booking->start_time,
						'end_time'         => $booking->end_time,
						'is_all_day'       => $booking->is_all_day ?? 0,
						'booking_type'     => $booking->booking_type,
						'description'      => $booking->description,
						'status'           => $booking->status,
						'can_cancel'       => false,
						'audiences'        => array_map(
							function ( $a ) {
								return array(
									'id'    => $a->id,
									'name'  => $a->name,
									'color' => $a->color,
								);
							},
							$audiences
						),
					);
				}

				return array(
					'id'               => $booking->id,
					'environment_id'   => $booking->environment_id,
					'environment_name' => $booking->environment_name ?? '',
					'group_spaces'     => $spaces,
					'booking_date'     => $booking->booking_date,
					'end_date'         => $booking->end_date ?? null,
					'time_mode'        => $booking->time_mode ?? null,
					'days'             => AudienceBookingRules::booked_days( (string) $booking->booking_date, $booking->end_date ?? null, $booking->skipped_dates ?? null ),
					'day_times'        => (object) AudienceBookingRules::day_times_map( $booking ),
					'date_label'       => AudienceBookingRules::date_label( (string) $booking->booking_date, $booking->end_date ?? null, static fn( string $date ): string => \FreeFormCertificate\Core\DateFormatter::format_wallclock_date( $date ) ),
					'start_time'       => $booking->start_time,
					'end_time'         => $booking->end_time,
					'is_all_day'       => $booking->is_all_day ?? 0,
					'booking_type'     => $booking->booking_type,
					'description'      => $booking->description,
					'status'           => $booking->status,
					'created_by'       => (int) $booking->created_by,
					'series_id'        => (int) ( $booking->series_id ?? 0 ),
					'can_cancel'       => $has_bypass( $booking ) || (int) $booking->created_by === $user_id,
					'audiences'        => array_map(
						function ( $a ) {
							return array(
								'id'    => $a->id,
								'name'  => $a->name,
								'color' => $a->color,
							);
						},
						$audiences
					),
				);
			},
			$bookings
		);

		// Get schedule-specific holidays for the date range.
		$holidays = array();
		if ( $schedule_id ) {
			$holidays = AudienceEnvironmentRepository::get_holidays( (int) $schedule_id, $start_date, $end_date );
		}

		// Merge global holidays into the response.
		$global_holidays    = \FreeFormCertificate\Scheduling\DateBlockingService::get_global_holidays( $start_date, $end_date );
		$holidays_formatted = array_map(
			function ( $h ) {
				return array(
					'holiday_date' => $h->holiday_date,
					'description'  => $h->description,
					'kind'         => ClosedDateKind::normalize( $h->kind ?? null ),
				);
			},
			$holidays
		);

		// What each closed date is (#2202), for the cell's label. A date
		// closed as a holiday anywhere in scope reads as a holiday.
		$holiday_kinds = array();
		$note_kind     = static function ( string $date, $kind ) use ( &$holiday_kinds ): void {
			$kind = ClosedDateKind::normalize( $kind );
			if ( ! isset( $holiday_kinds[ $date ] ) || ClosedDateKind::HOLIDAY === $kind ) {
				$holiday_kinds[ $date ] = $kind;
			}
		};

		foreach ( $global_holidays as $gh ) {
			$holidays_formatted[] = array(
				'holiday_date' => $gh['date'],
				'description'  => $gh['description'] ?? __( 'Holiday', 'ffcertificate' ),
				'kind'         => ClosedDateKind::normalize( $gh['kind'] ?? null ),
			);
			$note_kind( (string) $gh['date'], $gh['kind'] ?? null );
		}

		// Which spaces are open on which days (#1859). Without an environment
		// the calendar shows every space in scope, so a weekday renders closed
		// only when every one of them is closed on it, and the client reads the
		// per-space pattern to list the spaces open on a chosen date.
		$scope_environments = $this->environments_in_scope( $schedule_id ? (int) $schedule_id : 0, $environment_id ? (int) $environment_id : 0 );
		$availability       = AudienceBookingRules::availability( $scope_environments );
		$closed_weekdays    = AudienceBookingRules::shared_closed_weekdays( $availability );

		// Each schedule's own closed dates, keyed by schedule, so a holiday of
		// one calendar closes its spaces and no other's.
		$schedule_holidays = array();
		foreach ( array_unique( array_column( $availability, 'schedule_id' ) ) as $scope_schedule_id ) {
			$dates = array();
			foreach ( AudienceEnvironmentRepository::get_holidays( (int) $scope_schedule_id, $start_date, $end_date ) as $h ) {
				$dates[] = $h->holiday_date;
				$note_kind( (string) $h->holiday_date, $h->kind ?? null );
			}
			$schedule_holidays[ (string) $scope_schedule_id ] = $dates;
		}

		return new \WP_REST_Response(
			array(
				'success'           => true,
				'bookings'          => $bookings_data,
				'holidays'          => $holidays_formatted,
				'closed_weekdays'   => $closed_weekdays,
				'environments'      => $availability,
				'schedule_holidays' => $schedule_holidays,
				'global_holidays'   => array_column( $global_holidays, 'date' ),
				'holiday_kinds'     => (object) $holiday_kinds,
			),
			200
		);
	}

	/**
	 * The request parameters the booking endpoints read, by name.
	 *
	 * Read one by one with `get_param()`, so a missing one is null, as each
	 * endpoint read it before the logic moved to the services (#3031).
	 */
	private const PARAMS = array( 'id', 'booking_type', 'audience_ids', 'user_ids', 'repeat_until', 'preview', 'skip_dates', 'confirm_override', 'override_reason', 'environment_id', 'environment_ids', 'attendance_scope', 'booking_date', 'end_date', 'is_all_day', 'start_time', 'end_time', 'time_mode', 'skip_blocked', 'description', 'reason', 'scope', 'spaces', AudienceBookingCertificate::PARAM_SIGNERS, AudienceBookingCertificate::PARAM_EVALUATION, AudienceBookingCertificate::PARAM_DAYS, AudienceBookingCertificate::PARAM_TEMPLATE );

	/**
	 * Create booking
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function create_booking( \WP_REST_Request $request ): \WP_REST_Response {
		return self::respond( AudienceBookingService::create( self::params( $request ), get_current_user_id() ) );
	}

	/**
	 * Edit or move a booking (#2243); see {@see AudienceBookingService::update()}.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function update_booking( \WP_REST_Request $request ): \WP_REST_Response {
		return self::respond( AudienceBookingService::update( (int) $request->get_param( 'id' ), self::params( $request ), get_current_user_id() ) );
	}

	/**
	 * Cancel booking
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function cancel_booking( \WP_REST_Request $request ): \WP_REST_Response {
		return self::respond( AudienceBookingService::cancel( self::params( $request ) ) );
	}

	/**
	 * Check conflicts
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function check_conflicts( \WP_REST_Request $request ): \WP_REST_Response {
		return self::respond(
			AudienceConflictService::check(
				self::params( $request ),
				fn(): ?array => $this->readable_schedule_ids(),
				get_current_user_id()
			)
		);
	}

	/**
	 * The parameters the services read, from a request.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return array<string, mixed>
	 */
	private static function params( \WP_REST_Request $request ): array {
		$params = array();
		foreach ( self::PARAMS as $name ) {
			$params[ $name ] = $request->get_param( $name );
		}
		return $params;
	}

	/**
	 * The REST answer of a service's outcome: its body, under its status.
	 *
	 * @param AudienceBookingOutcome $outcome What the service decided.
	 * @return \WP_REST_Response
	 */
	private static function respond( AudienceBookingOutcome $outcome ): \WP_REST_Response {
		return new \WP_REST_Response( $outcome->body, $outcome->status );
	}
}
