<?php
/**
 * Appointment Validator
 *
 * Validates appointment booking data against calendar rules:
 * required fields, date/time format, advance booking window,
 * blocked dates, working hours, slot availability, user permissions.
 *
 * Extracted from AppointmentHandler (M7 refactoring).
 *
 * @package FreeFormCertificate\SelfScheduling
 * @since 4.6.8
 * @version 4.6.10 - Added lock-aware validation for concurrent booking safety
 */

declare(strict_types=1);

namespace FreeFormCertificate\SelfScheduling;

use FreeFormCertificate\Scheduling\CalendarSessions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validator for appointment input.
 */
class AppointmentValidator {

	/**
	 * Appointment repository.
	 *
	 * @var \FreeFormCertificate\Repositories\AppointmentRepository
	 */
	private $appointment_repository;
	/**
	 * Blocked date repository.
	 *
	 * @var \FreeFormCertificate\Repositories\BlockedDateRepository
	 */
	private $blocked_date_repository;

	/**
	 * Whether the last validate() diverted a full-slot booking to the waitlist.
	 *
	 * Set during the capacity step (#941 phase 2) when the slot is full but the
	 * calendar offers a waitlist with room. The caller reads it after a
	 * successful validate() to store the appointment as `waitlist`.
	 *
	 * @var bool
	 */
	private $waitlist_requested = false;

	/**
	 * The rules the last validate() let a bypass holder break (#1859).
	 *
	 * Each entry is `array{code: string, message: string}`, in the order the
	 * checks run. The caller logs them once the booking is saved.
	 *
	 * @var list<array{code: string, message: string}>
	 */
	private $override_reasons = array();

	/**
	 * Set by {@see self::override_reasons()}: validate() then evaluates the
	 * rules only — no capacity, identity or contact checks — and never asks
	 * for the confirmation.
	 *
	 * @var bool
	 */
	private $collect_only = false;

	/**
	 * Constructor
	 *
	 * @param \FreeFormCertificate\Repositories\AppointmentRepository $appointment_repository Appointment repository.
	 * @param \FreeFormCertificate\Repositories\BlockedDateRepository $blocked_date_repository Blocked date repository.
	 */
	public function __construct(
		\FreeFormCertificate\Repositories\AppointmentRepository $appointment_repository,
		\FreeFormCertificate\Repositories\BlockedDateRepository $blocked_date_repository
	) {
		$this->appointment_repository  = $appointment_repository;
		$this->blocked_date_repository = $blocked_date_repository;
	}

	/**
	 * Validate appointment booking
	 *
	 * @param array<string, mixed> $data Appointment data.
	 * @param array<string, mixed> $calendar Calendar configuration.
	 * @param bool                 $use_lock Use FOR UPDATE locks on capacity queries (requires active transaction).
	 * @return true|\WP_Error
	 */
	public function validate( array $data, array $calendar, bool $use_lock = false ) {
		$calendar_post_id         = isset( $calendar['post_id'] ) ? (int) $calendar['post_id'] : null;
		$has_bypass               = \FreeFormCertificate\Repositories\CalendarRepository::userHasSchedulingBypass( null, $calendar_post_id );
		$is_custom                = 'custom' === ( $calendar['schedule_type'] ?? 'regular' );
		$this->waitlist_requested = false;
		$this->override_reasons   = array();

		// A rule a bypass holder may break (#1859). Without the bypass the
		// first one refuses the booking, as before; with it, each is collected
		// and the booking goes through only once the holder confirms them all.
		$reasons = array();
		$rule    = static function ( \WP_Error $error ) use ( $has_bypass, &$reasons ): ?\WP_Error {
			if ( ! $has_bypass ) {
				return $error;
			}
			$reasons[] = array(
				'code'    => (string) $error->get_error_code(),
				'message' => $error->get_error_message(),
			);
			return null;
		};

		// 1. Validate required fields.
		if ( empty( $data['appointment_date'] ) || empty( $data['start_time'] ) ) {
			return new \WP_Error( 'missing_fields', __( 'Date and time are required.', 'ffcertificate' ) );
		}

		// 2. Validate date format.
		if ( ! \FreeFormCertificate\Core\DateFormatter::is_valid_date( $data['appointment_date'] ) ) {
			return new \WP_Error( 'invalid_date', __( 'Invalid date format.', 'ffcertificate' ) );
		}

		// 3. Validate time format.
		if ( ! \FreeFormCertificate\Core\DateFormatter::is_valid_time( $data['start_time'] ) ) {
			return new \WP_Error( 'invalid_time', __( 'Invalid time format.', 'ffcertificate' ) );
		}

		// Capacity is counted per exact start_time, so 09:00:07 must be the
		// 09:00 slot, never a fresh one (#2244).
		$data['start_time'] = SlotGrid::normalize( (string) $data['start_time'] ) ?? $data['start_time'];

		// 4. Check if date is in the past (bypass allowed)
		$now                   = time();
		$appointment_timestamp = self::wall_clock_to_timestamp( $data['appointment_date'], $data['start_time'] );

		if ( $appointment_timestamp < $now ) {
			$refused = $rule( new \WP_Error( 'past_date', __( 'Cannot book appointments in the past.', 'ffcertificate' ) ) );
			if ( $refused ) {
				return $refused;
			}
		}

		// 5. Validate advance booking window (minimum) - bypass confirms.
		if ( $calendar['advance_booking_min'] > 0 ) {
			$min_advance = $now + ( $calendar['advance_booking_min'] * 3600 );
			if ( $appointment_timestamp < $min_advance ) {
				$refused = $rule(
					new \WP_Error(
						'too_soon',
						sprintf(
							/* translators: %d: minimum number of hours for advance booking */
							__( 'Appointments must be booked at least %d hours in advance.', 'ffcertificate' ),
							$calendar['advance_booking_min']
						)
					)
				);
				if ( $refused ) {
					return $refused;
				}
			}
		}

		// 6. Validate advance booking window (maximum) - bypass confirms. Not
		// applied in custom mode (#941): the bookable dates are explicit by construction.
		if ( ! $is_custom && $calendar['advance_booking_max'] > 0 ) {
			$max_advance = $now + ( $calendar['advance_booking_max'] * 86400 );
			if ( $appointment_timestamp > $max_advance ) {
				$refused = $rule(
					new \WP_Error(
						'too_far',
						sprintf(
							/* translators: %d: maximum number of days for advance booking */
							__( 'Appointments cannot be booked more than %d days in advance.', 'ffcertificate' ),
							$calendar['advance_booking_max']
						)
					)
				);
				if ( $refused ) {
					return $refused;
				}
			}
		}

		// 7. Check global holidays and blocked dates (bypass confirms).
		if ( \FreeFormCertificate\Scheduling\DateBlockingService::is_global_holiday( $data['appointment_date'] ) ) {
			$refused = $rule( new \WP_Error( 'date_blocked', __( 'This date is a holiday.', 'ffcertificate' ) ) );
			if ( $refused ) {
				return $refused;
			}
		} elseif ( $this->blocked_date_repository->isDateBlocked( $data['calendar_id'], $data['appointment_date'], $data['start_time'], isset( $data['end_time'] ) ? (string) $data['end_time'] : null ) ) {
			$refused = $rule( new \WP_Error( 'date_blocked', __( 'This date/time is not available.', 'ffcertificate' ) ) );
			if ( $refused ) {
				return $refused;
			}
		}

		// 8. Resolve the slot capacity per mode. Custom (#941): the (date, start)
		// must match a defined block, and that block's capacity applies; working
		// hours don't. Regular: the working-hours gate + the calendar-wide cap.
		if ( $is_custom ) {
			$block = \FreeFormCertificate\SelfScheduling\CustomSlots::find(
				$calendar['custom_slots'] ?? '',
				$data['appointment_date'],
				$data['start_time']
			);
			if ( null === $block ) {
				return new \WP_Error( 'invalid_slot', __( 'The selected time block is not available.', 'ffcertificate' ) );
			}
			$slot_capacity = (int) $block['capacity'];
		} else {
			if ( ! $this->is_within_working_hours( $data['appointment_date'], $data['start_time'], $calendar ) ) {
				$refused = $rule( new \WP_Error( 'outside_hours', __( 'Selected time is outside working hours.', 'ffcertificate' ) ) );
				if ( $refused ) {
					return $refused;
				}
			} elseif ( null === SlotGrid::find( $calendar, (string) $data['appointment_date'], (string) $data['start_time'], $has_bypass ) ) {
				// Inside the hours but not a slot the listing offers: a start
				// between two slots, or one whose slot would end after
				// closing (#2244). Refused for everyone, since each such start
				// would otherwise count its own capacity.
				return new \WP_Error( 'invalid_slot', __( 'The selected time is not one of this calendar\'s slots.', 'ffcertificate' ) );
			}
			$slot_capacity = (int) $calendar['max_appointments_per_slot'];
		}

		// 8a. The session (#2405): on a calendar with sessions a booking names
		// one of them, and every count below reads that session alone.
		$session = CalendarSessions::scope( $calendar, $data['session_id'] ?? null );
		if ( 0 === $session ) {
			return new \WP_Error( 'invalid_session', __( 'Choose one of this calendar\'s sessions.', 'ffcertificate' ) );
		}

		// 8a'. One person, one place on a slot (#2689): a second active booking
		// for the same slot and session by the same person is refused on any
		// calendar, inside the transaction that holds the slot's rows. No
		// bypass lifts it: two places for one person is a mistake, not a rule.
		if ( $this->already_on_slot( $data, $session, $use_lock ) ) {
			return new \WP_Error( 'already_on_slot', __( 'You already have an appointment at this time.', 'ffcertificate' ) );
		}

		// 8b. Per-user block cap (#941 phase 3) — custom mode only. Counts the
		// user's active + waitlisted bookings in this calendar; bypass confirms.
		if ( $is_custom ) {
			$block_cap = (int) ( $calendar['max_blocks_per_user'] ?? 0 );
			if ( $block_cap > 0 ) {
				$identifier = $this->resolve_user_identifier( $data );
				if ( null !== $identifier && $this->count_user_blocks( $identifier, (int) $data['calendar_id'] ) >= $block_cap ) {
					$refused = $rule(
						new \WP_Error(
							'block_limit',
							sprintf(
								/* translators: %d: maximum number of bookings */
								_n(
									'You have reached the maximum of %d booking for this calendar.',
									'You have reached the maximum of %d bookings for this calendar.',
									$block_cap,
									'ffcertificate'
								),
								$block_cap
							)
						)
					);
					if ( $refused ) {
						return $refused;
					}
				}
			}
		}

		// 9. Check slot/block capacity. Enforced for everyone EXCEPT holders of the
		// dedicated overbook capability (#941) — the one manual override. Never
		// part of the bypass, and not part of a rules-only read (#1859).
		if ( ! $this->collect_only && ! current_user_can( 'ffc_bypass_appointment_capacity' ) ) {
			$is_available = $this->appointment_repository->isSlotAvailable(
				$data['calendar_id'],
				$data['appointment_date'],
				$data['start_time'],
				$slot_capacity,
				$use_lock,
				$session
			);

			if ( ! $is_available ) {
				// Slot full. If the calendar offers a waitlist with room, divert
				// this booking to the queue instead of rejecting it (#941 phase 2).
				if ( $this->can_join_waitlist( $calendar, $data, $use_lock, $session ) ) {
					$this->waitlist_requested = true;
				} else {
					return new \WP_Error( 'slot_full', __( 'This time slot is fully booked.', 'ffcertificate' ) );
				}
			}
		}

		// 10. Check daily limit — bypass confirms. Not applied in custom mode (#941):
		// per-block capacity is the control, not a per-date total.
		if ( ! $is_custom && $calendar['slots_per_day'] > 0 ) {
			$daily_count = $this->get_daily_appointment_count( $data['calendar_id'], $data['appointment_date'], $use_lock, $session );
			if ( $daily_count >= $calendar['slots_per_day'] ) {
				$refused = $rule( new \WP_Error( 'daily_limit', __( 'Daily booking limit reached for this date.', 'ffcertificate' ) ) );
				if ( $refused ) {
					return $refused;
				}
			}
		}

		// 11. Check minimum interval between bookings — bypass confirms.
		if ( ! empty( $calendar['minimum_interval_between_bookings'] ) && $calendar['minimum_interval_between_bookings'] > 0 ) {
			$user_identifier = $this->resolve_user_identifier( $data );

			if ( null !== $user_identifier ) {
				$interval_hours = (int) $calendar['minimum_interval_between_bookings'];
				$interval_check = $this->check_booking_interval( $user_identifier, (int) $data['calendar_id'], $interval_hours, (string) $data['appointment_date'], (string) $data['start_time'] );

				if ( is_wp_error( $interval_check ) ) {
					$refused = $rule( $interval_check );
					if ( $refused ) {
						return $refused;
					}
				}
			}
		}

		// Business hours restriction for booking — bypass confirms.
		if ( ! empty( $calendar['restrict_booking_to_hours'] ) ) {
			$working_hours = $calendar['working_hours'] ?? array();
			if ( ! empty( $working_hours ) ) {
				$now          = current_time( 'mysql' );
				$now_ts_raw   = strtotime( $now );
				$now_ts       = $now_ts_raw ? $now_ts_raw : time();
				$current_date = gmdate( 'Y-m-d', $now_ts );
				$current_time = gmdate( 'H:i', $now_ts );

				$is_working_day  = \FreeFormCertificate\Scheduling\WorkingHoursService::is_working_day( $current_date, $working_hours );
				$is_within_hours = \FreeFormCertificate\Scheduling\WorkingHoursService::is_within_working_hours( $current_date, $current_time, $working_hours );

				if ( ! $is_working_day || ! $is_within_hours ) {
					$refused = $rule( new \WP_Error( 'outside_business_hours', __( 'Booking is available only during business hours.', 'ffcertificate' ) ) );
					if ( $refused ) {
						return $refused;
					}
				}
			}
		}

		$this->override_reasons = $reasons;

		// A rules-only read stops here: the identity and contact checks below
		// belong to the booking itself.
		if ( $this->collect_only ) {
			return true;
		}

		// 12. Validate user permissions (capability AND calendar config). A
		// member of staff booking on a person's behalf (#2161) is held to the
		// staff capability, not to "book own": the booking is not theirs.
		$on_behalf = ! empty( $data['booked_by'] );
		if ( $on_behalf && ! $has_bypass ) {
			if ( ! \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_appointments' ) ) {
				return new \WP_Error(
					'capability_denied',
					__( 'You do not have permission to book appointments.', 'ffcertificate' )
				);
			}
		} elseif ( is_user_logged_in() && ! $has_bypass ) {
			if ( ! current_user_can( 'ffc_book_own_appointments' ) ) {
				return new \WP_Error(
					'capability_denied',
					__( 'You do not have permission to book appointments.', 'ffcertificate' )
				);
			}
		}

		// Calendar-specific scheduling visibility check.
		$scheduling_visibility = $calendar['scheduling_visibility'] ?? 'public';
		if ( 'private' === $scheduling_visibility && ! is_user_logged_in() && ! $has_bypass ) {
			return new \WP_Error( 'login_required', __( 'You must be logged in to book this calendar.', 'ffcertificate' ) );
		}

		// 13. Validate email (if not logged in)
		if ( ! is_user_logged_in() && empty( $data['email'] ) ) {
			return new \WP_Error( 'email_required', __( 'Email address is required.', 'ffcertificate' ) );
		}

		// 14. Validate CPF/RF.
		if ( empty( $data['cpf_rf'] ) ) {
			return new \WP_Error( 'cpf_rf_required', __( 'CPF/RF is required.', 'ffcertificate' ) );
		}

		$cpf_rf_clean = \FreeFormCertificate\Core\DataSanitizer::normalize_cpf_rf( (string) $data['cpf_rf'] );
		if ( strlen( $cpf_rf_clean ) === 7 ) {
			if ( ! preg_match( '/^\d{7}$/', $cpf_rf_clean ) ) {
				return new \WP_Error( 'invalid_rf', __( 'Invalid RF format.', 'ffcertificate' ) );
			}
		} elseif ( strlen( $cpf_rf_clean ) === 11 ) {
			if ( ! \FreeFormCertificate\Core\DocumentFormatter::validate_cpf( $cpf_rf_clean ) ) {
				return new \WP_Error( 'invalid_cpf', __( 'Invalid CPF.', 'ffcertificate' ) );
			}
		} else {
			return new \WP_Error( 'invalid_cpf_rf', __( 'CPF/RF must be 7 digits (RF) or 11 digits (CPF).', 'ffcertificate' ) );
		}

		// A bypass holder breaking a rule confirms it explicitly (#1859).
		// Without the flag nothing is saved, and the answer lists every reason.
		if ( ! empty( $reasons ) && empty( $data['confirm_override'] ) ) {
			return self::confirmation_required( $reasons );
		}

		return true;
	}

	/**
	 * The rules a bypass holder would break with this booking (#1859).
	 *
	 * The read the booking form makes before it submits: it lets the warning
	 * open, and the countdown run, before the captcha is spent on the real
	 * submission. Empty for anyone without the bypass on this calendar —
	 * they are refused by validate() instead — and for data too incomplete
	 * to judge.
	 *
	 * @param array<string, mixed> $data     Appointment data (date, time, user).
	 * @param array<string, mixed> $calendar Calendar configuration.
	 * @return list<array{code: string, message: string}>
	 */
	public function override_reasons( array $data, array $calendar ): array {
		$calendar_post_id = isset( $calendar['post_id'] ) ? (int) $calendar['post_id'] : null;
		if ( ! \FreeFormCertificate\Repositories\CalendarRepository::userHasSchedulingBypass( null, $calendar_post_id ) ) {
			return array();
		}

		$this->collect_only = true;
		try {
			$result = $this->validate( $data, $calendar );
		} finally {
			$this->collect_only = false;
		}

		return true === $result ? $this->override_reasons : array();
	}

	/**
	 * The rules the last validate() let a bypass holder break.
	 *
	 * @return list<array{code: string, message: string}>
	 */
	public function get_override_reasons(): array {
		return $this->override_reasons;
	}

	/**
	 * The refusal a bypass holder gets before confirming (#1859).
	 *
	 * @param list<array{code: string, message: string}> $reasons Every rule broken.
	 * @return \WP_Error
	 */
	public static function confirmation_required( array $reasons ): \WP_Error {
		return new \WP_Error(
			'override_confirmation_required',
			__( 'This booking breaks the calendar rules. Confirm to book anyway.', 'ffcertificate' ),
			array(
				'status'  => 409,
				'reasons' => $reasons,
			)
		);
	}

	/**
	 * Whether the last validate() diverted the booking to the waitlist (#941 phase 2).
	 *
	 * Only meaningful after validate() returned `true`. When true, the caller
	 * stores the appointment with status `waitlist` instead of pending/confirmed.
	 *
	 * @return bool
	 */
	public function is_waitlist_requested(): bool {
		return $this->waitlist_requested;
	}

	/**
	 * Whether a full slot can accept another waitlist entry (#941 phase 2).
	 *
	 * True when the calendar has the waitlist enabled and the queue for this
	 * exact (date, start) slot is below `waitlist_capacity` (0 = unlimited).
	 *
	 * @param array<string, mixed> $calendar Calendar configuration.
	 * @param array<string, mixed> $data Appointment data.
	 * @param bool                 $use_lock Use FOR UPDATE on the queue count.
	 * @param int|null             $session  The session counted alone (#2405), or null.
	 * @return bool
	 */
	private function can_join_waitlist( array $calendar, array $data, bool $use_lock, ?int $session = null ): bool {
		if ( empty( $calendar['waitlist_enabled'] ) ) {
			return false;
		}

		$capacity = (int) ( $calendar['waitlist_capacity'] ?? 0 );
		if ( $capacity <= 0 ) {
			return true; // Unlimited queue.
		}

		$waiting = $this->appointment_repository->countWaitlisted(
			(int) $data['calendar_id'],
			(string) $data['appointment_date'],
			(string) $data['start_time'],
			$use_lock,
			$session
		);

		return $waiting < $capacity;
	}

	/**
	 * Resolve the booking user's identifier for the per-user checks: the
	 * block cap and the minimum interval.
	 *
	 * Prefers the WP user id, then the CPF/RF, then the e-mail. The document
	 * comes before the address because a visitor can type a new address at
	 * will, and keying on it let a second address reset both limits (#2689).
	 *
	 * @param array<string, mixed> $data Appointment data.
	 * @return int|string|null
	 */
	private function resolve_user_identifier( array $data ) {
		if ( ! empty( $data['user_id'] ) ) {
			return (int) $data['user_id'];
		}
		if ( ! empty( $data['cpf_rf'] ) && is_string( $data['cpf_rf'] ) ) {
			return $data['cpf_rf'];
		}
		if ( ! empty( $data['email'] ) && is_string( $data['email'] ) ) {
			return $data['email'];
		}
		return null;
	}

	/**
	 * Whether the person already holds an active place on the requested
	 * slot (#2689): pending, confirmed or on the waitlist, same start time and
	 * session.
	 *
	 * The person is the account when the booking has one, else the CPF/RF,
	 * else the e-mail, compared by their stored hashes. With `$use_lock` the
	 * read takes the same row locks as the capacity count, so two requests
	 * from one person cannot both pass.
	 *
	 * @param array<string, mixed> $data     Appointment data.
	 * @param int|null             $session  Session the booking names, or null.
	 * @param bool                 $use_lock Use FOR UPDATE (requires an active transaction).
	 * @return bool
	 */
	private function already_on_slot( array $data, ?int $session, bool $use_lock ): bool {
		$user_id  = (int) ( $data['user_id'] ?? 0 );
		$doc_hash = null;
		if ( ! empty( $data['cpf_rf'] ) && is_string( $data['cpf_rf'] ) ) {
			$doc_hash = \FreeFormCertificate\Core\SensitiveFieldRegistry::hash_identifier( 'cpf', \FreeFormCertificate\Core\DataSanitizer::normalize_cpf_rf( $data['cpf_rf'] ) );
		}
		$email_hash = null;
		if ( 0 === $user_id && null === $doc_hash && ! empty( $data['email'] ) && is_string( $data['email'] ) ) {
			$email_hash = \FreeFormCertificate\Core\SensitiveFieldRegistry::hash_identifier( 'email', $data['email'] );
		}
		if ( 0 === $user_id && null === $doc_hash && null === $email_hash ) {
			return false;
		}

		$start = substr( (string) $data['start_time'], 0, 5 );
		$rows  = $this->appointment_repository->getAppointmentsByDate( (int) $data['calendar_id'], (string) $data['appointment_date'], array( 'pending', 'confirmed', 'waitlist' ), $use_lock );
		foreach ( $rows as $row ) {
			if ( substr( (string) ( $row['start_time'] ?? '' ), 0, 5 ) !== $start ) {
				continue;
			}
			if ( null !== $session && (int) ( $row['session_id'] ?? 0 ) !== $session ) {
				continue;
			}
			if ( $user_id > 0 && (int) ( $row['user_id'] ?? 0 ) === $user_id ) {
				return true;
			}
			if ( null !== $doc_hash && in_array( $doc_hash, array( $row['cpf_hash'] ?? null, $row['rf_hash'] ?? null ), true ) ) {
				return true;
			}
			if ( null !== $email_hash && ( $row['email_hash'] ?? null ) === $email_hash ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Count a user's active (+ waitlisted) bookings in a calendar (#941 phase 3).
	 *
	 * Used to enforce the per-user block cap. `cancelled`/`completed`/`no_show`
	 * rows don't count; `waitlist` does (queuing counts toward the cap). Only
	 * a slot that has not started counts (#2689): a past one holds nobody's
	 * place, and a waitlist row the close-out has not reached yet, or never
	 * will when it is switched off, would otherwise bar the person for good.
	 *
	 * @param int|string $user_identifier User id, email, or CPF/RF.
	 * @param int        $calendar_id Calendar ID.
	 * @return int
	 */
	private function count_user_blocks( $user_identifier, int $calendar_id ): int {
		if ( is_int( $user_identifier ) ) {
			$appointments = $this->appointment_repository->findByUserId( $user_identifier );
		} elseif ( filter_var( $user_identifier, FILTER_VALIDATE_EMAIL ) ) {
			$appointments = $this->appointment_repository->findByEmail( $user_identifier );
		} else {
			$appointments = $this->appointment_repository->findByCpfRf( $user_identifier );
		}

		$count = 0;
		foreach ( $appointments as $appointment ) {
			if ( (int) $appointment['calendar_id'] !== $calendar_id ) {
				continue;
			}
			if ( ! in_array( $appointment['status'], array( 'pending', 'confirmed', 'waitlist' ), true ) ) {
				continue;
			}
			if ( self::wall_clock_to_timestamp( (string) ( $appointment['appointment_date'] ?? '' ), (string) ( $appointment['start_time'] ?? '00:00' ) ) < time() ) {
				continue;
			}
			++$count;
		}
		return $count;
	}

	/**
	 * Check minimum interval between bookings for a user (#2244).
	 *
	 * The requested slot is compared with the person's appointment on the
	 * calendar nearest to it in time that is not cancelled: a new booking
	 * less than the interval before or after it is refused. A cancelled appointment does not count, so cancelling and
	 * booking again (a reschedule) is never held up by the one cancelled.
	 * Without a requested slot the check compares with now, as before.
	 *
	 * @param mixed  $user_identifier User ID, email, or CPF/RF.
	 * @param int    $calendar_id     Calendar ID.
	 * @param int    $interval_hours  Minimum hours between bookings.
	 * @param string $date            Requested date (Y-m-d), or '' for now.
	 * @param string $start_time      Requested start time.
	 * @return true|\WP_Error
	 */
	public function check_booking_interval( $user_identifier, int $calendar_id, int $interval_hours, string $date = '', string $start_time = '' ) {
		$requested = '' !== $date ? self::wall_clock_to_timestamp( $date, '' !== $start_time ? $start_time : '00:00' ) : time();

		if ( is_int( $user_identifier ) ) {
			$appointments = $this->appointment_repository->findByUserId( $user_identifier );
		} elseif ( filter_var( $user_identifier, FILTER_VALIDATE_EMAIL ) ) {
			$appointments = $this->appointment_repository->findByEmail( $user_identifier );
		} else {
			$appointments = $this->appointment_repository->findByCpfRf( $user_identifier );
		}

		// The booking nearest in time decides (#2689): the one booked most
		// recently can sit far from the requested slot while another sits
		// right beside it.
		$nearest    = null;
		$nearest_ts = 0;
		foreach ( $appointments as $appointment ) {
			if ( 'cancelled' === $appointment['status'] || (int) $appointment['calendar_id'] !== $calendar_id ) {
				continue;
			}
			$ts  = self::wall_clock_to_timestamp( (string) $appointment['appointment_date'], (string) $appointment['start_time'] );
			$gap = abs( $requested - $ts );
			if ( null === $nearest || $gap < $nearest ) {
				$nearest    = $gap;
				$nearest_ts = $ts;
			}
		}
		if ( null === $nearest || $nearest >= $interval_hours * 3600 ) {
			return true;
		}

		return new \WP_Error(
			'booking_too_soon',
			sprintf(
				/* translators: %1$s: date and time of the person's nearest appointment, %2$d: number of hours */
				__( 'You have an appointment on this calendar on %1$s. A new one must be at least %2$d hours before or after it.', 'ffcertificate' ),
				\FreeFormCertificate\Core\DateFormatter::format_datetime( $nearest_ts ),
				$interval_hours
			)
		);
	}

	/**
	 * Check if time is within working hours
	 *
	 * @param string               $date Date.
	 * @param string               $time Time.
	 * @param array<string, mixed> $calendar Calendar.
	 * @return bool
	 */
	public function is_within_working_hours( string $date, string $time, array $calendar ): bool {
		return \FreeFormCertificate\Scheduling\WorkingHoursService::is_within_working_hours(
			$date,
			$time,
			$calendar['working_hours'] ?? ''
		);
	}

	/**
	 * Get daily appointment count
	 *
	 * @param int      $calendar_id Calendar ID.
	 * @param string   $date Date.
	 * @param bool     $use_lock Use FOR UPDATE lock (requires active transaction).
	 * @param int|null $session The session counted alone (#2405), or null.
	 * @return int
	 */
	public function get_daily_appointment_count( int $calendar_id, string $date, bool $use_lock = false, ?int $session = null ): int {
		$appointments = $this->appointment_repository->getAppointmentsByDate( $calendar_id, $date, array( 'confirmed', 'pending' ), $use_lock );
		if ( null !== $session ) {
			// A session's daily cap counts its own bookings (#2405).
			$appointments = array_filter( $appointments, static fn( array $row ): bool => (int) ( $row['session_id'] ?? 0 ) === $session );
		}
		return count( $appointments );
	}

	/**
	 * Combine a wall-clock `Y-m-d` date and `H:i(:s)` time in the site timezone
	 * and return the Unix timestamp — for comparing an appointment moment
	 * against `time()` (a computation, not a display, so it stays out of the
	 * DateFormatter display path).
	 *
	 * @param string $date Wall-clock date (`Y-m-d`).
	 * @param string $time Wall-clock time (`H:i` or `H:i:s`).
	 * @return int Unix timestamp.
	 */
	private static function wall_clock_to_timestamp( string $date, string $time ): int {
		return ( new \DateTimeImmutable( $date . ' ' . $time, wp_timezone() ) )->getTimestamp();
	}
}
