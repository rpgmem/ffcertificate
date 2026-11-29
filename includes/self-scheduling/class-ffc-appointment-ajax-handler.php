<?php
/**
 * Appointment AJAX Handler
 *
 * Handles all AJAX endpoints for the appointment booking frontend:
 *   - Book appointment
 *   - Get available slots
 *   - Cancel appointment
 *   - Get monthly booking counts
 *
 * Extracted from AppointmentHandler (M7 refactoring).
 *
 * @package FreeFormCertificate\SelfScheduling
 * @since 4.6.8
 */

declare(strict_types=1);

namespace FreeFormCertificate\SelfScheduling;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handler for appointment ajax operations.
 */
class AppointmentAjaxHandler {

	// The public read limit the REST calendar endpoints use (#2244): the
	// booking form's slot and month reads count against the same pool.
	use \FreeFormCertificate\Security\ReadRateLimitGuardTrait;

	use \FreeFormCertificate\Core\AjaxTrait;

	/**
	 * Handler.
	 *
	 * @var AppointmentHandler
	 */
	private AppointmentHandler $handler;

	/**
	 * Constructor - registers AJAX hooks
	 *
	 * @param AppointmentHandler $handler Appointment business logic handler.
	 */
	public function __construct( AppointmentHandler $handler ) {
		$this->handler = $handler;

		add_action( 'wp_ajax_ffc_book_appointment', array( $this, 'ajax_book_appointment' ) );
		add_action( 'wp_ajax_nopriv_ffc_book_appointment', array( $this, 'ajax_book_appointment' ) );
		add_action( 'wp_ajax_ffc_get_available_slots', array( $this, 'ajax_get_available_slots' ) );
		add_action( 'wp_ajax_nopriv_ffc_get_available_slots', array( $this, 'ajax_get_available_slots' ) );
		add_action( 'wp_ajax_ffc_cancel_appointment', array( $this, 'ajax_cancel_appointment' ) );
		add_action( 'wp_ajax_nopriv_ffc_cancel_appointment', array( $this, 'ajax_cancel_appointment' ) );
		add_action( 'wp_ajax_ffc_get_month_bookings', array( $this, 'ajax_get_month_bookings' ) );
		add_action( 'wp_ajax_nopriv_ffc_get_month_bookings', array( $this, 'ajax_get_month_bookings' ) );
		// Logged-in only: the bypass it reports on needs an account (#1859).
		add_action( 'wp_ajax_ffc_check_booking_override', array( $this, 'ajax_check_booking_override' ) );
	}

	/**
	 * AJAX: the rules a booking would break, for a bypass holder (#1859).
	 *
	 * The booking form asks before it submits, so the warning opens — and its
	 * countdown runs — before the captcha is spent on the submission itself.
	 * It answers an empty list to anyone without the bypass on the calendar.
	 *
	 * @return void
	 */
	public function ajax_check_booking_override(): void {
		check_ajax_referer( 'ffc_self_scheduling_nonce', 'nonce' );

		$calendar_id = $this->get_post_int( 'calendar_id' );
		$date        = $this->get_post_param( 'date' );
		$time        = $this->get_post_param( 'time' );

		if ( ! $calendar_id || ! $date || ! $time ) {
			wp_send_json_error( array( 'message' => __( 'Invalid parameters.', 'ffcertificate' ) ) );
		}

		$reasons = $this->handler->get_override_reasons( $calendar_id, $date, $time, $this->get_post_int( 'session_id' ) );
		if ( is_wp_error( $reasons ) ) {
			wp_send_json_error( array( 'message' => $reasons->get_error_message() ) );
		}

		wp_send_json_success( array( 'reasons' => $reasons ) );
	}

	/**
	 * AJAX: Book appointment
	 */
	public function ajax_book_appointment(): void {
		// Set once the appointment row is committed; read by the catch below.
		$booked = null;

		try {
			check_ajax_referer( 'ffc_self_scheduling_nonce', 'nonce' );

			if ( ! class_exists( '\FreeFormCertificate\Core\Utils' ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'System error: Utils class not loaded.', 'ffcertificate' ),
					)
				);
			}

			$security_check = \FreeFormCertificate\Core\SecurityService::validate_security_fields( $_POST, \FreeFormCertificate\Core\Captcha\CaptchaContext::BOOKING );
			if ( true !== $security_check ) {
				wp_send_json_error(
					\FreeFormCertificate\Core\SecurityService::with_fresh_challenge(
						array( 'message' => $security_check ),
						\FreeFormCertificate\Core\Captcha\CaptchaContext::BOOKING
					)
				);
			}

			// The submission IP limit the REST booking route already applies
			// (#2244): the captcha alone did not throttle a solver farm. A check
			// that never records never trips (#1861).
			$ip         = \FreeFormCertificate\Core\RequestInput::get_user_ip();
			$rate_check = \FreeFormCertificate\Security\RateLimiter::check_ip_limit( $ip );
			if ( ! $rate_check['allowed'] ) {
				wp_send_json_error(
					\FreeFormCertificate\Core\SecurityService::with_fresh_challenge(
						array( 'message' => $rate_check['message'] ),
						\FreeFormCertificate\Core\Captcha\CaptchaContext::BOOKING
					),
					429
				);
			}
			\FreeFormCertificate\Security\RateLimiter::record_attempt( 'ip', $ip );

			$calendar_id = $this->get_post_int( 'calendar_id' );
			$date        = $this->get_post_param( 'date' );
			$time        = $this->get_post_param( 'time' );

			if ( ! $calendar_id || ! $date || ! $time ) {
				wp_send_json_error(
					\FreeFormCertificate\Core\SecurityService::with_fresh_challenge(
						array(
							'message' => __( 'Missing required fields.', 'ffcertificate' ),
						),
						\FreeFormCertificate\Core\Captcha\CaptchaContext::BOOKING
					)
				);
			}

			$appointment_data = array(
				'calendar_id'      => $calendar_id,
				'appointment_date' => $date,
				'start_time'       => $time,
				// The session chosen on a calendar that has them (#2405).
				'session_id'       => $this->get_post_int( 'session_id' ),
				'name'             => $this->get_post_param( 'name' ),
				'email'            => isset( $_POST['email'] ) ? \FreeFormCertificate\Core\DataSanitizer::normalize_email( sanitize_email( wp_unslash( $_POST['email'] ) ) ) : '',
				'cpf_rf'           => $this->get_post_param( 'cpf_rf' ),
				'user_notes'       => isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '',
				'custom_data'      => $this->get_post_array( 'custom_data' ),
				'consent_given'    => isset( $_POST['consent'] ) ? 1 : 0,
				'consent_text'     => isset( $_POST['consent_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['consent_text'] ) ) : '',
				'user_ip'          => \FreeFormCertificate\Core\RequestInput::get_user_ip(),
				'user_agent'       => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
				// A bypass holder's "I agree" to booking outside the rules (#1859).
				'confirm_override' => '1' === $this->get_post_param( 'confirm_override' ),
			);

			if ( is_user_logged_in() ) {
				$appointment_data['user_id'] = get_current_user_id();
			}

			$result = $this->handler->process_appointment( $appointment_data );

			// From here the booking is committed. The catch at the bottom reads
			// this to know it must not report a failure for it.
			if ( ! is_wp_error( $result ) ) {
				$booked = $result;
			}

			if ( is_wp_error( $result ) ) {
				wp_send_json_error(
					\FreeFormCertificate\Core\SecurityService::with_fresh_challenge(
						array(
							'code'    => $result->get_error_code(),
							'message' => $result->get_error_message(),
							// Every rule a bypass holder must confirm (#1859).
							'reasons' => self::error_reasons( $result ),
						),
						\FreeFormCertificate\Core\Captcha\CaptchaContext::BOOKING
					)
				);
			}

			// Generate receipt PDF data for auto-download (only for confirmed appointments).
			$pdf_data          = null;
			$appointment       = null;
			$calendar          = null;
			$requires_approval = $result['requires_approval'] ?? false;
			// A waitlisted booking (#941 phase 2) is queued, not an active spot:
			// no receipt PDF and no "confirmed" messaging.
			$is_waitlist = ! empty( $result['waitlisted'] );
			$is_active   = ! $requires_approval && ! $is_waitlist;
			try {
				$appointment = $this->handler->get_appointment_repository()->findById( $result['appointment_id'] );
				$calendar    = $this->handler->get_calendar_repository()->findById( $calendar_id );
				if ( $appointment && $calendar && $is_active ) {
					$pdf_generator = new \FreeFormCertificate\Generators\PdfGenerator();
					$pdf_data      = $pdf_generator->generate_appointment_pdf_data( $appointment, $calendar );
				}
			} catch ( \Throwable $e ) {
				if ( class_exists( '\FreeFormCertificate\Core\Utils' ) ) {
					\FreeFormCertificate\Core\Debug::log_self_scheduling(
						'Appointment PDF generation error',
						array(
							'message' => $e->getMessage(),
							'file'    => $e->getFile(),
							'line'    => $e->getLine(),
						)
					);
				}
			}

			// Determine if a confirmation email was actually sent. A waitlisted
			// booking sends its own "you're on the waitlist" email under the same
			// send_user_confirmation toggle (#941 phase 2).
			$email_sent = false;
			if ( $is_active || $is_waitlist ) {
				if ( ! \FreeFormCertificate\Settings\SettingsReader::emails_disabled() && $calendar ) {
					$email_config = json_decode( $calendar['email_config'] ?? '{}', true );
					$email_sent   = ! empty( $email_config['send_user_confirmation'] );
				}
			}

			if ( $is_waitlist ) {
				$message = __( 'You have been added to the waitlist. We will notify you if a spot opens up.', 'ffcertificate' );
			} elseif ( $requires_approval ) {
				$message = __( 'Appointment booked successfully! Awaiting admin approval.', 'ffcertificate' );
			} else {
				$message = __( 'Appointment booked successfully!', 'ffcertificate' );
			}

			$response = array(
				'message'            => $message,
				'appointment_id'     => $result['appointment_id'],
				'confirmation_token' => $result['confirmation_token'] ?? null,
				'validation_code'    => $appointment && ! empty( $appointment['validation_code'] )
					? \FreeFormCertificate\Core\DocumentFormatter::format_auth_code( $appointment['validation_code'], \FreeFormCertificate\Core\DocumentFormatter::PREFIX_APPOINTMENT )
					: null,
				'receipt_url'        => $is_active ? ( $result['receipt_url'] ?? '' ) : '',
				'requires_approval'  => $requires_approval,
				'waitlisted'         => $is_waitlist,
				'email_sent'         => $email_sent,
			);

			if ( $pdf_data ) {
				$response['pdf_data'] = $pdf_data;
			}

			wp_send_json_success( $response );
		} catch ( \Throwable $e ) {
			// `\Throwable`, not `\Exception`: a TypeError or a call on null is an
			// `\Error`, which the narrower catch let escape as an uncaught fatal —
			// a 500 with no JSON body, which the client can only render as its
			// generic "an error occurred" while the booking sits in the database.
			\FreeFormCertificate\Core\Debug::log_self_scheduling(
				'Appointment AJAX error',
				array(
					'booked'  => null !== $booked ? ( $booked['appointment_id'] ?? 'yes' ) : 'no',
					'message' => $e->getMessage(),
					'file'    => $e->getFile(),
					'line'    => $e->getLine(),
				)
			);

			// The booking committed before this threw. Reporting failure would
			// send the visitor to book again — duplicating the appointment or
			// colliding with the duplicate guard — so answer with what is true:
			// it worked, and the parts that did not are flagged rather than
			// silently claimed.
			if ( null !== $booked ) {
				wp_send_json_success(
					array(
						'message'            => __( 'Appointment booked successfully!', 'ffcertificate' ),
						'appointment_id'     => $booked['appointment_id'],
						'confirmation_token' => $booked['confirmation_token'] ?? null,
						'validation_code'    => null,
						'receipt_url'        => $booked['receipt_url'] ?? '',
						'requires_approval'  => $booked['requires_approval'] ?? false,
						'waitlisted'         => ! empty( $booked['waitlisted'] ),
						'email_sent'         => false,
						'degraded'           => true,
					)
				);
			}

			// Nothing was committed: a real failure, and retrying is the right
			// advice — so this is the one path that still hands back a challenge.
			wp_send_json_error(
				\FreeFormCertificate\Core\SecurityService::with_fresh_challenge(
					array(
						'code'    => 'ffc_internal_error',
						'message' => __( 'An unexpected error occurred. Please try again.', 'ffcertificate' ),
					),
					\FreeFormCertificate\Core\Captcha\CaptchaContext::BOOKING
				)
			);
		}
	}

	/**
	 * Answer 429 and stop when the caller is over the public read limit.
	 *
	 * @return void
	 */
	private function send_read_limit_error(): void {
		$blocked = $this->guard_read( 'calendar_slots' );
		if ( null !== $blocked ) {
			wp_send_json_error( array( 'message' => $blocked->get_error_message() ), 429 );
		}
	}

	/**
	 * AJAX: Get available slots for a date
	 */
	public function ajax_get_available_slots(): void {
		check_ajax_referer( 'ffc_self_scheduling_nonce', 'nonce' );
		$this->send_read_limit_error();

		$calendar_id = $this->get_post_int( 'calendar_id' );
		$date        = $this->get_post_param( 'date' );

		if ( ! $calendar_id || ! $date ) {
			wp_send_json_error(
				array(
					'message' => __( 'Invalid parameters.', 'ffcertificate' ),
				)
			);
		}

		// On a calendar with sessions the visitor chooses one first (#2405):
		// a read without a session lists the sessions, with their free places.
		$session_id = $this->get_post_int( 'session_id' );
		if ( 0 === $session_id ) {
			$sessions = $this->handler->day_sessions( $calendar_id, $date );
			if ( is_wp_error( $sessions ) ) {
				wp_send_json_error( array( 'message' => $sessions->get_error_message() ) );
			}
			if ( array() !== $sessions ) {
				wp_send_json_success(
					array(
						'sessions' => $sessions,
						'date'     => $date,
					)
				);
			}
		}

		$slots = $this->handler->get_available_slots( $calendar_id, $date, $session_id );

		if ( is_wp_error( $slots ) ) {
			wp_send_json_error(
				array(
					'message' => $slots->get_error_message(),
				)
			);
		}

		wp_send_json_success(
			array(
				'slots' => $slots,
				'date'  => $date,
			)
		);
	}

	/**
	 * AJAX: Cancel appointment
	 */
	public function ajax_cancel_appointment(): void {
		try {
			check_ajax_referer( 'ffc_self_scheduling_nonce', 'nonce' );

			$appointment_id = $this->get_post_int( 'appointment_id' );
			$token          = $this->get_post_param( 'token' );
			$reason         = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';

			if ( ! $appointment_id ) {
				wp_send_json_error(
					array(
						'message' => __( 'Invalid appointment ID.', 'ffcertificate' ),
					)
				);
			}

			$result = $this->handler->cancel_appointment( $appointment_id, $token, $reason );

			if ( is_wp_error( $result ) ) {
				wp_send_json_error(
					array(
						'code'    => $result->get_error_code(),
						'message' => $result->get_error_message(),
					)
				);
			}

			wp_send_json_success(
				array(
					'message' => __( 'Appointment cancelled successfully.', 'ffcertificate' ),
				)
			);

		} catch ( \Throwable $e ) {
			if ( class_exists( '\FreeFormCertificate\Core\Utils' ) ) {
				\FreeFormCertificate\Core\Debug::log_self_scheduling(
					'Cancellation AJAX error',
					array(
						'message' => $e->getMessage(),
					)
				);
			}
			wp_send_json_error(
				array(
					'code'    => 'ffc_internal_error',
					'message' => __( 'An unexpected error occurred.', 'ffcertificate' ),
				)
			);
		}
	}

	/**
	 * AJAX: Get monthly booking counts
	 */
	public function ajax_get_month_bookings(): void {
		try {
			check_ajax_referer( 'ffc_self_scheduling_nonce', 'nonce' );
			$this->send_read_limit_error();

			$calendar_id = $this->get_post_int( 'calendar_id' );
			$year_raw    = $this->get_post_int( 'year' );
			$year        = $year_raw ? $year_raw : (int) gmdate( 'Y' );
			$month_raw   = $this->get_post_int( 'month' );
			$month       = $month_raw ? $month_raw : (int) gmdate( 'n' );

			if ( ! $calendar_id ) {
				wp_send_json_error( array( 'message' => __( 'Invalid calendar.', 'ffcertificate' ) ) );
			}

			// A private calendar's month is not the anonymous visitor's to read (#1861).
			$calendar = $this->handler->get_calendar_repository()->findById( $calendar_id );
			if ( is_array( $calendar ) && $this->handler->is_hidden_from_visitor( $calendar ) ) {
				wp_send_json_error( array( 'message' => AppointmentHandler::hidden_calendar_error()->get_error_message() ) );
			}

			$start_date = sprintf( '%04d-%02d-01', $year, $month );
			$start_ts   = strtotime( $start_date );
			$end_date   = gmdate( 'Y-m-t', $start_ts ? $start_ts : time() );

			$appointment_repo = $this->handler->get_appointment_repository();
			$blocked_repo     = $this->handler->get_blocked_date_repository();

			$counts = $appointment_repo->getBookingCountsByDateRange( $calendar_id, $start_date, $end_date );

			// Get holidays for the month (global + calendar-specific blocked dates).
			$holidays = array();
			// The optional holidays among them (#2202); every other date reads
			// as a holiday, a calendar's own blocked dates included.
			$holiday_kinds = array();

			$global_holidays = \FreeFormCertificate\Scheduling\DateBlockingService::get_global_holidays( $start_date, $end_date );
			foreach ( $global_holidays as $gh ) {
				$holidays[ $gh['date'] ] = $gh['description'] ? $gh['description'] : __( 'Holiday', 'ffcertificate' );
				if ( \FreeFormCertificate\Scheduling\ClosedDateKind::OPTIONAL === \FreeFormCertificate\Scheduling\ClosedDateKind::normalize( $gh['kind'] ?? null ) ) {
					$holiday_kinds[ $gh['date'] ] = \FreeFormCertificate\Scheduling\ClosedDateKind::OPTIONAL;
				}
			}

			$blocked = $blocked_repo->getBlockedDatesInRange( $calendar_id, $start_date, $end_date );
			foreach ( $blocked as $block ) {
				if ( isset( $block['block_type'] ) && 'full_day' === $block['block_type'] ) {
					$block_start = $block['start_date'];
					$block_end   = $block['end_date'] ?? $block['start_date'];
					$current     = $block_start;
					while ( $current <= $block_end ) {
						if ( ! isset( $holidays[ $current ] ) ) {
							$holidays[ $current ] = $block['reason'] ? $block['reason'] : __( 'Closed', 'ffcertificate' );
						}
						$next_ts = strtotime( $current . ' +1 day' );
						$current = gmdate( 'Y-m-d', $next_ts ? $next_ts : time() );
					}
				}
			}

			$response = array(
				'counts'        => $counts,
				'holidays'      => $holidays,
				'holiday_kinds' => (object) $holiday_kinds,
			);

			// The free-slots panel, only for a calendar that shows it (#2405).
			if ( is_array( $calendar ) && ! empty( $calendar['show_event_list'] ) ) {
				$panel             = $this->handler->month_panel( $calendar, $calendar_id, $start_date, $end_date );
				$response['panel'] = array(
					'days' => (object) $panel['days'],
					'mine' => $panel['mine'],
				);
			}

			wp_send_json_success( $response );

		} catch ( \Throwable $e ) {
			if ( class_exists( '\FreeFormCertificate\Core\Utils' ) ) {
				\FreeFormCertificate\Core\Debug::log_self_scheduling(
					'Admin appointments AJAX error',
					array(
						'message' => $e->getMessage(),
					)
				);
			}
			wp_send_json_error(
				array(
					'code'    => 'ffc_internal_error',
					'message' => __( 'An unexpected error occurred.', 'ffcertificate' ),
				)
			);
		}
	}

	/**
	 * The reasons an override refusal carries, or an empty list (#1859).
	 *
	 * @param \WP_Error $error The refusal.
	 * @return list<array{code: string, message: string}>
	 */
	private static function error_reasons( \WP_Error $error ): array {
		$data = $error->get_error_data();
		return is_array( $data ) && isset( $data['reasons'] ) && is_array( $data['reasons'] ) ? array_values( $data['reasons'] ) : array();
	}
}
