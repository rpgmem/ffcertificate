<?php
/**
 * WaitCast booking source
 *
 * Offers personal-calendar appointments to WaitCast (rpgmem/waitcast#56), so
 * the QR on a booking's receipt, read at a WaitCast issuer, gives a service
 * ticket under the booked name, and finishing that ticket at a desk marks the
 * appointment attended (#3179).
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
	 * Constructor.
	 *
	 * @param AppointmentRepository|null $appointments Appointment repository.
	 * @param CalendarRepository|null    $calendars    Calendar repository.
	 */
	public function __construct( ?AppointmentRepository $appointments = null, ?CalendarRepository $calendars = null ) {
		$this->appointments = $appointments;
		$this->calendars    = $calendars;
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
