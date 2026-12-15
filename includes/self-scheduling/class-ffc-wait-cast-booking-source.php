<?php
/**
 * WaitCast booking source
 *
 * Offers personal-calendar appointments to WaitCast (rpgmem/waitcast#56), so
 * the QR on a booking's receipt, read at a WaitCast issuer, gives a service
 * ticket under the booked name, and finishing that ticket at a desk marks the
 * appointment attended (#3179).
 *
 * The same source lets a person book a future day at a WaitCast issuer
 * (rpgmem/waitcast#305, #3204). It is a compatibility layer only, carrying
 * data in WaitCast's shape: `terms`, `days`, `slots` and `book` call the
 * booking form's own path, {@see AppointmentHandler}, and nothing else, so
 * the calendar's rules, approval, e-mails and receipt are the site's, and
 * no table, option or second booking path exists for the issuer.
 *
 * WaitCast is optional and this plugin never requires it: the source joins
 * WaitCast's own action, which fires only when WaitCast is active and asks for
 * its sources. The contract is WaitCast's `docs/bookings.md`.
 *
 * @package FreeFormCertificate\SelfScheduling
 * @since   7.2.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\SelfScheduling;

use FreeFormCertificate\Repositories\AppointmentRepository;
use FreeFormCertificate\Repositories\CalendarRepository;
use FreeFormCertificate\Scheduling\CalendarSessions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The `ffc` booking source of WaitCast.
 */
class WaitCastBookingSource {

	/**
	 * WaitCast's action, fired once per request with its registry and the
	 * contract's version.
	 */
	public const ACTION = 'waitcast_register_booking_sources';

	/**
	 * The contract version this source speaks.
	 */
	public const API_VERSION = 1;

	/**
	 * The id WaitCast stores in a service's link and a ticket's reference.
	 */
	public const SOURCE_ID = 'ffc';

	/**
	 * A receipt's QR (`…/valid/#token=<64 hex>`) or the bare confirmation
	 * token. The 32-character certificate token is not an appointment's.
	 */
	private const TOKEN_PATTERN = '/(?:^|#token=)([a-f0-9]{64})$/i';

	/**
	 * A slot id as this source writes it: the start `H:i`, and the session
	 * after a dot on a calendar that has sessions (#2405).
	 */
	private const SLOT_PATTERN = '/^((?:[01]\d|2[0-3]):[0-5]\d)(?:\.([1-9]\d*))?$/';

	/**
	 * Appointment repository, built on first use.
	 *
	 * @var AppointmentRepository|null
	 */
	private $appointments;

	/**
	 * Calendar repository, built on first use.
	 *
	 * @var CalendarRepository|null
	 */
	private $calendars;

	/**
	 * The booking form's handler, built on first use.
	 *
	 * @var AppointmentHandler|null
	 */
	private $handler;

	/**
	 * Constructor.
	 *
	 * @param AppointmentRepository|null $appointments Appointment repository.
	 * @param CalendarRepository|null    $calendars    Calendar repository.
	 * @param AppointmentHandler|null    $handler      The booking form's handler.
	 */
	public function __construct( ?AppointmentRepository $appointments = null, ?CalendarRepository $calendars = null, ?AppointmentHandler $handler = null ) {
		$this->appointments = $appointments;
		$this->calendars    = $calendars;
		$this->handler      = $handler;
	}

	/**
	 * Join WaitCast's action at the default priority: WaitCast reads its
	 * sources only after the action has run, so no order between sources
	 * matters, and the action never fires without WaitCast.
	 */
	public function register(): void {
		add_action( self::ACTION, array( $this, 'add' ), 10, 2 );
	}

	/**
	 * Register on WaitCast's registry, for the contract version this source
	 * speaks only.
	 *
	 * @param mixed $sources WaitCast's registry.
	 * @param mixed $api     The contract's version.
	 */
	public function add( $sources, $api = 0 ): void {
		if ( self::API_VERSION !== $api || ! is_object( $sources ) || ! method_exists( $sources, 'add' ) ) {
			return;
		}
		$sources->add(
			self::SOURCE_ID,
			array(
				'label'     => __( 'Personal Calendars', 'ffcertificate' ),
				'calendars' => array( $this, 'calendars' ),
				'resolve'   => array( $this, 'resolve' ),
				'attended'  => array( $this, 'attended' ),
				'absent'    => array( $this, 'absent' ),
				'terms'     => array( $this, 'terms' ),
				'days'      => array( $this, 'days' ),
				'slots'     => array( $this, 'slots' ),
				'book'      => array( $this, 'book' ),
			)
		);
	}

	/**
	 * The active personal calendars, id => title.
	 *
	 * @return array<int, string>
	 */
	public function calendars(): array {
		$list = array();
		foreach ( $this->calendar_repository()->getActiveCalendars() as $calendar ) {
			$id    = \FreeFormCertificate\Core\ArrayValue::int( $calendar, 'id' );
			$title = \FreeFormCertificate\Core\ArrayValue::string( $calendar, 'title' );
			if ( $id > 0 && '' !== $title ) {
				$list[ $id ] = $title;
			}
		}
		return $list;
	}

	/**
	 * The appointment a scanned text names: null when the text is not an
	 * appointment's token, a refusal the issuer shows when the appointment
	 * cannot give a ticket, or the booking.
	 *
	 * @param string $scanned The text read from the code.
	 * @param int    $now     The moment, Unix UTC seconds (unused: WaitCast checks the day).
	 * @return array{ref: string, name: string, calendar: string, day: string, user?: int}|\WP_Error|null
	 */
	public function resolve( string $scanned, int $now = 0 ) {
		unset( $now );
		if ( 1 !== preg_match( self::TOKEN_PATTERN, trim( $scanned ), $match ) ) {
			return null;
		}
		$appointment = $this->appointment_repository()->findByConfirmationToken( strtolower( $match[1] ) );
		if ( null === $appointment ) {
			return new \WP_Error( 'ffc_booking_not_found', __( 'This booking was not found.', 'ffcertificate' ) );
		}

		$status = \FreeFormCertificate\Core\ArrayValue::string( $appointment, 'status' );
		if ( 'confirmed' !== $status ) {
			return new \WP_Error( 'ffc_booking_' . ( '' === $status ? 'unknown' : $status ), self::refusal( $status ) );
		}

		$user_id = \FreeFormCertificate\Core\ArrayValue::int( $appointment, 'user_id' );
		$name    = trim( \FreeFormCertificate\Core\ArrayValue::string( $appointment, 'name' ) );
		if ( '' === $name ) {
			$user = get_userdata( $user_id );
			$name = $user instanceof \WP_User ? trim( (string) $user->display_name ) : '';
		}
		if ( '' === $name ) {
			return new \WP_Error( 'ffc_booking_no_name', __( 'This booking has no name. Take a ticket without it.', 'ffcertificate' ) );
		}

		$booking = array(
			'ref'      => (string) \FreeFormCertificate\Core\ArrayValue::int( $appointment, 'id' ),
			'name'     => $name,
			'calendar' => (string) \FreeFormCertificate\Core\ArrayValue::int( $appointment, 'calendar_id' ),
			'day'      => \FreeFormCertificate\Core\ArrayValue::string( $appointment, 'appointment_date' ),
		);
		// The account the appointment belongs to, so WaitCast can send its push notices to it (#3183).
		if ( $user_id > 0 ) {
			$booking['user'] = $user_id;
		}
		return $booking;
	}

	/**
	 * Mark the appointment attended once the WaitCast ticket born from it is
	 * finished. It takes the bookings screen's own path: the date rule of
	 * {@see AppointmentAdminActions::can_mark()} and the conditional write
	 * from `confirmed`, so a cancelled, already marked or future appointment
	 * is left alone.
	 *
	 * @param string $ref The appointment id.
	 */
	public function attended( string $ref ): void {
		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $ref ) ) {
			return;
		}
		$id          = (int) $ref;
		$appointment = $this->appointment_repository()->findById( $id );
		if ( ! is_array( $appointment ) || ! AppointmentAdminActions::can_mark( $appointment, 'attended', time() ) ) {
			return;
		}
		$this->appointment_repository()->markCompleted( $id );
	}

	/**
	 * Mark the appointment a no-show once WaitCast closes a day on which its
	 * tickets ended absent or unattended and none was finished (#3278). It
	 * takes the bookings screen's own path: the started-slot rule of
	 * {@see AppointmentAdminActions::can_mark()} and the conditional write
	 * from `confirmed`, so a cancelled, already marked or future appointment
	 * is left alone, and the close-out no longer presumes it attended.
	 *
	 * @param string $ref The appointment id.
	 */
	public function absent( string $ref ): void {
		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $ref ) ) {
			return;
		}
		$id          = (int) $ref;
		$appointment = $this->appointment_repository()->findById( $id );
		if ( ! is_array( $appointment ) || ! AppointmentAdminActions::can_mark( $appointment, 'no_show', time() ) ) {
			return;
		}
		$this->appointment_repository()->markNoShow( $id );
	}

	/**
	 * What a person agrees to before booking this calendar at an issuer, and
	 * whether the booking waits for approval. Null when an issuer cannot book
	 * it: an inactive calendar, or one that shows or books only to a signed-in
	 * person, since an issuer has no account.
	 *
	 * @param string $calendar The calendar id.
	 * @return array{consent: string, approval: bool}|null
	 */
	public function terms( string $calendar ): ?array {
		$row = $this->bookable( $calendar );
		if ( null === $row ) {
			return null;
		}
		return array(
			// The booking form's own sentence, with the policy named as plain text.
			'consent'  => sprintf(
				/* translators: %s: "Privacy Policy", linked to the site's privacy page when it has one */
				__( 'I agree to the collection and processing of my personal data in accordance with the %s (LGPD).', 'ffcertificate' ),
				__( 'Privacy Policy', 'ffcertificate' )
			),
			'approval' => ! empty( $row['requires_approval'] ),
		);
	}

	/**
	 * The days between two dates that still have a free place, day => free
	 * places, read as the calendar's free-slots panel reads them (from today
	 * on and inside the advance window).
	 *
	 * @param string $calendar The calendar id.
	 * @param string $from     First day, `Y-m-d`.
	 * @param string $to       Last day, `Y-m-d`.
	 * @return array<string, int>
	 */
	public function days( string $calendar, string $from, string $to ): array {
		$row = $this->bookable( $calendar );
		if ( null === $row || ! self::is_day( $from ) || ! self::is_day( $to ) || $from > $to ) {
			return array();
		}
		$days = array();
		foreach ( $this->handler()->month_panel( $row, (int) $calendar, $from, $to )['days'] as $day => $counts ) {
			if ( $counts['free'] > 0 ) {
				$days[ (string) $day ] = $counts['free'];
			}
		}
		return $days;
	}

	/**
	 * A day's times with a free place, each session's apart on a calendar
	 * that has sessions. A time only its waiting list could take is left out:
	 * an issuer offers a place, never a queue for one.
	 *
	 * @param string $calendar The calendar id.
	 * @param string $day      The day, `Y-m-d`.
	 * @return list<array{id: string, start: string, end: string, free: int, label?: string}>
	 */
	public function slots( string $calendar, string $day ): array {
		$row = $this->bookable( $calendar );
		if ( null === $row || ! self::is_day( $day ) ) {
			return array();
		}
		$sessions = CalendarSessions::of_calendar( $row );
		$scopes   = CalendarSessions::in_use( $sessions )
			? CalendarSessions::active( $sessions )
			: array( null );

		$out = array();
		foreach ( $scopes as $session ) {
			$slots = $this->handler()->get_available_slots( (int) $calendar, $day, null === $session ? null : $session['id'] );
			if ( ! is_array( $slots ) ) {
				continue;
			}
			foreach ( $slots as $slot ) {
				$slot = self::slot( $row, $slot, $session );
				if ( null !== $slot ) {
					$out[] = $slot;
				}
			}
		}
		return $out;
	}

	/**
	 * Book a time through the booking form's path. The issuer has no account,
	 * so the person's name, e-mail and CPF or RF are what the booking keeps,
	 * and the account is created or linked by CPF or RF as on the site.
	 *
	 * @param string               $calendar The calendar id.
	 * @param string               $day      The day, `Y-m-d`.
	 * @param string               $slot     A slot id from {@see self::slots()}.
	 * @param array<string, mixed> $person   `name`, `email`, `document` (digits) and `consent`.
	 * @return array{ref: string, status: string, code: string}|\WP_Error
	 */
	public function book( string $calendar, string $day, string $slot, array $person ) {
		$row = $this->bookable( $calendar );
		if ( null === $row || ! self::is_day( $day ) || 1 !== preg_match( self::SLOT_PATTERN, $slot, $match ) ) {
			return new \WP_Error( 'ffc_booking_unavailable', __( 'This time cannot be booked here.', 'ffcertificate' ) );
		}
		if ( true !== ( $person['consent'] ?? null ) ) {
			return new \WP_Error( 'consent_required', __( 'You must agree to the terms to book an appointment.', 'ffcertificate' ) );
		}

		$result = $this->handler()->process_appointment(
			array(
				'calendar_id'      => (int) $calendar,
				'appointment_date' => $day,
				'start_time'       => $match[1],
				'session_id'       => isset( $match[2] ) ? (int) $match[2] : 0,
				'name'             => sanitize_text_field( (string) ( $person['name'] ?? '' ) ),
				'email'            => \FreeFormCertificate\Core\DataSanitizer::normalize_email( sanitize_email( (string) ( $person['email'] ?? '' ) ) ),
				'cpf_rf'           => \FreeFormCertificate\Core\DataSanitizer::normalize_cpf_rf( (string) ( $person['document'] ?? '' ) ),
				'consent_given'    => 1,
				'consent_text'     => __( 'User consented to data collection for appointment booking at a WaitCast issuer.', 'ffcertificate' ),
				'user_ip'          => \FreeFormCertificate\Core\RequestInput::get_user_ip(),
				'user_agent'       => 'WaitCast issuer',
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$status = 'confirmed';
		if ( ! empty( $result['waitlisted'] ) ) {
			$status = 'waitlist';
		} elseif ( ! empty( $result['requires_approval'] ) ) {
			$status = 'pending';
		}
		// The receipt's address is the text of its QR, which the issuer shows.
		$code = (string) ( $result['receipt_url'] ?? '' );
		if ( '' === $code ) {
			$code = (string) ( $result['confirmation_token'] ?? '' );
		}
		return array(
			'ref'    => (string) ( $result['appointment_id'] ?? '' ),
			'status' => $status,
			'code'   => $code,
		);
	}

	/**
	 * The calendar row an issuer may book: active, shown and bookable to a
	 * visitor without an account.
	 *
	 * @param string $calendar The calendar id.
	 * @return array<string, mixed>|null
	 */
	private function bookable( string $calendar ): ?array {
		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $calendar ) ) {
			return null;
		}
		$row = $this->calendar_repository()->findById( (int) $calendar );
		if ( ! is_array( $row ) || 'active' !== ( $row['status'] ?? '' ) ) {
			return null;
		}
		if ( 'public' !== ( $row['visibility'] ?? 'public' ) || 'public' !== ( $row['scheduling_visibility'] ?? 'public' ) ) {
			return null;
		}
		return $row;
	}

	/**
	 * One slot of {@see AppointmentHandler::get_available_slots()} as WaitCast
	 * reads it, or null when it has no free place.
	 *
	 * @param array<string, mixed>                             $calendar The calendar row.
	 * @param array<string, mixed>                             $slot     The slot.
	 * @param array{id: int, name: string, deleted: bool}|null $session  The session it counts, if any.
	 * @return array{id: string, start: string, end: string, free: int, label?: string}|null
	 */
	private static function slot( array $calendar, array $slot, ?array $session ): ?array {
		$free  = (int) ( $slot['available'] ?? 0 );
		$start = SlotGrid::normalize( (string) ( $slot['time'] ?? '' ) );
		if ( $free <= 0 || null === $start ) {
			return null;
		}
		$end = isset( $slot['end'] ) ? SlotGrid::normalize( (string) $slot['end'] ) : SlotGrid::end_after( $start, (int) ( $calendar['slot_duration'] ?? 0 ) );
		if ( null === $end ) {
			return null;
		}
		$out = array(
			'id'    => substr( $start, 0, 5 ) . ( null === $session ? '' : '.' . $session['id'] ),
			'start' => substr( $start, 0, 5 ),
			'end'   => substr( $end, 0, 5 ),
			'free'  => $free,
		);
		if ( null !== $session && '' !== $session['name'] ) {
			$out['label'] = $session['name'];
		}
		return $out;
	}

	/**
	 * Whether a text is a real `Y-m-d` day.
	 *
	 * @param string $day The text.
	 * @return bool
	 */
	private static function is_day( string $day ): bool {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * The booking form's handler.
	 *
	 * @return AppointmentHandler
	 */
	private function handler(): AppointmentHandler {
		if ( null === $this->handler ) {
			$this->handler = new AppointmentHandler();
		}
		return $this->handler;
	}

	/**
	 * Why an appointment in a status other than confirmed gives no ticket.
	 *
	 * @param string $status The appointment's status.
	 * @return string
	 */
	private static function refusal( string $status ): string {
		switch ( $status ) {
			case 'pending':
				return __( 'This booking is waiting for approval.', 'ffcertificate' );
			case 'waitlist':
				return __( 'This booking is on the waiting list.', 'ffcertificate' );
			case 'cancelled':
				return __( 'This booking was cancelled.', 'ffcertificate' );
			case 'completed':
				return __( 'This booking was already attended.', 'ffcertificate' );
			case 'no_show':
				return __( 'This booking was marked as a no-show.', 'ffcertificate' );
			default:
				return __( 'This booking cannot be used now.', 'ffcertificate' );
		}
	}

	/**
	 * The appointment repository.
	 *
	 * @return AppointmentRepository
	 */
	private function appointment_repository(): AppointmentRepository {
		if ( null === $this->appointments ) {
			$this->appointments = new AppointmentRepository();
		}
		return $this->appointments;
	}

	/**
	 * The calendar repository.
	 *
	 * @return CalendarRepository
	 */
	private function calendar_repository(): CalendarRepository {
		if ( null === $this->calendars ) {
			$this->calendars = new CalendarRepository();
		}
		return $this->calendars;
	}
}
