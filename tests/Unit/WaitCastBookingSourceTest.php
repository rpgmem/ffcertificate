<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\SelfScheduling\WaitCastBookingSource;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * Personal-calendar appointments as WaitCast's `ffc` booking source (#3179):
 * what is claimed, what is refused and why, what a booking answers, and the
 * attendance written when WaitCast finishes the ticket.
 *
 * @covers \FreeFormCertificate\SelfScheduling\WaitCastBookingSource
 */
class WaitCastBookingSourceTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const TOKEN = 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';

	/** @var Mockery\MockInterface */
	private $appointments;

	/** @var Mockery\MockInterface */
	private $calendars;

	/** @var Mockery\MockInterface */
	private $handler;

	private WaitCastBookingSource $source;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_date' )->alias(
			static function ( string $format, ?int $ts = null ): string {
				return gmdate( $format, $ts ?? time() );
			}
		);

		$this->appointments = Mockery::mock( 'FreeFormCertificate\Repositories\AppointmentRepository' );
		$this->calendars    = Mockery::mock( 'FreeFormCertificate\Repositories\CalendarRepository' );
		$this->handler      = Mockery::mock( 'FreeFormCertificate\SelfScheduling\AppointmentHandler' );
		$this->source       = new WaitCastBookingSource( $this->appointments, $this->calendars, $this->handler );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A confirmed appointment row, with changes.
	 *
	 * @param array<string, mixed> $changes Column => value.
	 * @return array<string, mixed>
	 */
	private static function row( array $changes = array() ): array {
		return $changes + array(
			'id'               => '12',
			'calendar_id'      => '7',
			'user_id'          => '0',
			'name'             => 'Maria Silva',
			'status'           => 'confirmed',
			'appointment_date' => '2020-01-06',
			'start_time'       => '09:00:00',
		);
	}

	public function test_it_joins_waitcasts_action_and_registers_for_api_one_only(): void {
		Functions\expect( 'add_action' )->once()->with( WaitCastBookingSource::ACTION, array( $this->source, 'add' ), 10, 2 );
		$this->source->register();

		$registry = new class() {
			/** @var array<int, array{0: string, 1: array<string, mixed>}> */
			public array $added = array();

			public function add( string $id, array $source ): void {
				$this->added[] = array( $id, $source );
			}
		};
		$this->source->add( $registry, 1 );
		$this->source->add( $registry, 2 );
		$this->source->add( $registry, '1' );
		$this->source->add( 'not a registry', 1 );
		$this->source->add( new \stdClass(), 1 );

		$this->assertCount( 1, $registry->added, 'only contract version 1, given as an int, registers' );
		list( $id, $source ) = $registry->added[0];
		$this->assertSame( 'ffc', $id );
		$this->assertSame( 'Personal Calendars', $source['label'] );
		$this->assertSame( array( $this->source, 'calendars' ), $source['calendars'] );
		$this->assertSame( array( $this->source, 'resolve' ), $source['resolve'] );
		$this->assertSame( array( $this->source, 'attended' ), $source['attended'] );
		$this->assertSame( array( $this->source, 'absent' ), $source['absent'], 'a no-show reported by WaitCast reaches the appointment' );
		foreach ( array( 'terms', 'days', 'slots', 'book' ) as $call ) {
			$this->assertSame( array( $this->source, $call ), $source[ $call ], $call . ' is offered, so WaitCast books through this source' );
		}
	}

	public function test_calendars_are_the_active_ones_by_id_and_title(): void {
		$this->calendars->shouldReceive( 'getActiveCalendars' )->once()->andReturn(
			array(
				array( 'id' => '7', 'title' => 'Enrolment' ),
				array( 'id' => '0', 'title' => 'Broken' ),
				array( 'id' => '9', 'title' => '' ),
				array( 'id' => '3', 'title' => 'Records' ),
			)
		);
		$this->assertSame( array( '7' => 'Enrolment', '3' => 'Records' ), $this->source->calendars() );
	}

	public function test_only_an_appointment_token_is_claimed(): void {
		$this->appointments->shouldReceive( 'findByConfirmationToken' )->never();
		foreach ( array(
			'',
			'hello',
			'https://example.org/valid/#token=abcdef0123456789abcdef0123456789',
			'https://example.org/valid/#token=' . self::TOKEN . 'ff',
			'x' . self::TOKEN,
		) as $scanned ) {
			$this->assertNull( $this->source->resolve( $scanned, time() ), $scanned );
		}
	}

	public function test_a_confirmed_appointment_answers_its_booking_from_a_receipt_qr_or_a_bare_token(): void {
		$this->appointments->shouldReceive( 'findByConfirmationToken' )->twice()->with( self::TOKEN )->andReturn( self::row() );
		$expected = array(
			'ref'      => '12',
			'name'     => 'Maria Silva',
			'calendar' => '7',
			'day'      => '2020-01-06',
		);
		$this->assertSame( $expected, $this->source->resolve( ' https://example.org/valid/#token=' . strtoupper( self::TOKEN ) . ' ', time() ) );
		$this->assertSame( $expected, $this->source->resolve( self::TOKEN, time() ) );
	}

	public function test_a_booking_without_a_name_takes_its_accounts_display_name(): void {
		$user               = new \WP_User( 5 );
		$user->display_name = 'José Santos';
		Functions\expect( 'get_userdata' )->twice()->with( 5 )->andReturn( $user, false );
		$this->appointments->shouldReceive( 'findByConfirmationToken' )->andReturn( self::row( array( 'name' => null, 'user_id' => '5' ) ) );

		$booking = $this->source->resolve( self::TOKEN, time() );
		$this->assertIsArray( $booking );
		$this->assertSame( 'José Santos', $booking['name'] );

		$none = $this->source->resolve( self::TOKEN, time() );
		$this->assertInstanceOf( \WP_Error::class, $none );
		$this->assertSame( 'ffc_booking_no_name', $none->get_error_code() );
	}

	public function test_a_booking_of_an_account_names_it_and_one_without_leaves_it_out(): void {
		$this->appointments->shouldReceive( 'findByConfirmationToken' )->andReturn( self::row( array( 'user_id' => '5' ) ), self::row() );

		$booking = $this->source->resolve( self::TOKEN, time() );
		$this->assertIsArray( $booking );
		$this->assertSame( 5, $booking['user'] ?? null, 'The appointment\'s account travels with the booking.' );

		$guest = $this->source->resolve( self::TOKEN, time() );
		$this->assertIsArray( $guest );
		$this->assertArrayNotHasKey( 'user', $guest, 'An appointment with no account names none.' );
	}

	public function test_an_unknown_token_and_every_status_but_confirmed_are_refused_with_a_reason(): void {
		$this->appointments->shouldReceive( 'findByConfirmationToken' )->once()->andReturn( null );
		$missing = $this->source->resolve( self::TOKEN, time() );
		$this->assertInstanceOf( \WP_Error::class, $missing );
		$this->assertSame( 'ffc_booking_not_found', $missing->get_error_code() );

		$messages = array();
		foreach ( array( 'pending', 'waitlist', 'cancelled', 'completed', 'no_show', 'odd', '' ) as $status ) {
			$appointments = Mockery::mock( 'FreeFormCertificate\Repositories\AppointmentRepository' );
			$appointments->shouldReceive( 'findByConfirmationToken' )->andReturn( self::row( array( 'status' => $status ) ) );
			$refused = ( new WaitCastBookingSource( $appointments, $this->calendars ) )->resolve( self::TOKEN, time() );
			$this->assertInstanceOf( \WP_Error::class, $refused, $status );
			$this->assertSame( 'ffc_booking_' . ( '' === $status ? 'unknown' : $status ), $refused->get_error_code() );
			$messages[] = $refused->get_error_message();
		}
		$this->assertCount( 6, array_unique( $messages ), 'each known status says its own reason; the rest share one' );
	}

	public function test_attendance_is_marked_through_the_bookings_screens_rule(): void {
		$this->appointments->shouldReceive( 'findById' )->with( 12 )->andReturn( self::row() );
		$this->appointments->shouldReceive( 'findById' )->with( 13 )->andReturn( self::row( array( 'appointment_date' => '2099-01-01' ) ) );
		$this->appointments->shouldReceive( 'findById' )->with( 14 )->andReturn( self::row( array( 'status' => 'cancelled' ) ) );
		$this->appointments->shouldReceive( 'findById' )->with( 15 )->andReturn( null );
		$this->appointments->shouldReceive( 'markCompleted' )->once()->with( 12 )->andReturn( 1 );

		$this->source->attended( '12' );
		$this->source->attended( '13' );
		$this->source->attended( '14' );
		$this->source->attended( '15' );
		foreach ( array( '', '0', '012', '12a', '-1' ) as $ref ) {
			$this->source->attended( $ref );
		}
	}

	public function test_a_no_show_is_marked_through_the_bookings_screens_rule(): void {
		$this->appointments->shouldReceive( 'findById' )->with( 12 )->andReturn( self::row( array( 'appointment_date' => '2020-01-01' ) ) );
		$this->appointments->shouldReceive( 'findById' )->with( 13 )->andReturn( self::row( array( 'appointment_date' => '2099-01-01' ) ) );
		$this->appointments->shouldReceive( 'findById' )->with( 14 )->andReturn( self::row( array( 'appointment_date' => '2020-01-01', 'status' => 'completed' ) ) );
		$this->appointments->shouldReceive( 'findById' )->with( 15 )->andReturn( null );
		// Today, in a slot that starts at the day's last minute: it may be
		// marked attended, never a no-show before it starts. Only a run in
		// that very minute sees it started, so the clock is read around the call.
		$this->appointments->shouldReceive( 'findById' )->with( 16 )->andReturn( self::row( array( 'appointment_date' => gmdate( 'Y-m-d' ), 'start_time' => '23:59:00' ) ) );
		$this->appointments->shouldReceive( 'markNoShow' )->once()->with( 12 )->andReturn( 1 );
		$late = 0;
		$this->appointments->shouldReceive( 'markNoShow' )->with( 16 )->andReturnUsing(
			static function () use ( &$late ): int {
				++$late;
				return 1;
			}
		);
		$this->appointments->shouldNotReceive( 'markCompleted' );

		$this->source->absent( '12' );
		$this->source->absent( '13' );
		$this->source->absent( '14' );
		$this->source->absent( '15' );
		$before = gmdate( 'H:i' );
		$this->source->absent( '16' );
		$after = gmdate( 'H:i' );
		if ( '23:59' !== $before && '23:59' !== $after ) {
			$this->assertSame( 0, $late, 'a slot of today that has not started is not a no-show' );
		}
		foreach ( array( '', '0', '012', '12a', '-1' ) as $ref ) {
			$this->source->absent( $ref );
		}
	}

	/**
	 * A calendar row an issuer may book, with changes.
	 *
	 * @param array<string, mixed> $changes Column => value.
	 * @return array<string, mixed>
	 */
	private static function calendar( array $changes = array() ): array {
		return $changes + array(
			'id'                    => '7',
			'status'                => 'active',
			'visibility'            => 'public',
			'scheduling_visibility' => 'public',
			'requires_approval'     => '0',
			'slot_duration'         => '30',
		);
	}

	public function test_terms_offer_the_consent_and_say_whether_approval_is_needed(): void {
		$this->calendars->shouldReceive( 'findById' )->with( 7 )->andReturn( self::calendar(), self::calendar( array( 'requires_approval' => '1' ) ) );

		$terms = $this->source->terms( '7' );
		$this->assertIsArray( $terms );
		$this->assertStringContainsString( 'Privacy Policy', $terms['consent'] );
		$this->assertStringNotContainsString( '<', $terms['consent'], 'the consent is plain text' );
		$this->assertFalse( $terms['approval'] );
		$this->assertTrue( $this->source->terms( '7' )['approval'] );
	}

	public function test_a_calendar_an_issuer_cannot_book_has_no_terms(): void {
		$this->calendars->shouldReceive( 'findById' )->with( 7 )->andReturn(
			null,
			self::calendar( array( 'status' => 'inactive' ) ),
			self::calendar( array( 'visibility' => 'private' ) ),
			self::calendar( array( 'scheduling_visibility' => 'private' ) )
		);
		for ( $i = 0; $i < 4; $i++ ) {
			$this->assertNull( $this->source->terms( '7' ), 'case ' . $i );
		}
		foreach ( array( '', '0', '07', 'x', '7 ' ) as $id ) {
			$this->assertNull( $this->source->terms( $id ), 'a malformed id is never looked up: ' . $id );
		}
	}

	public function test_days_are_the_free_panels_days_with_a_place(): void {
		$this->calendars->shouldReceive( 'findById' )->with( 7 )->andReturn( self::calendar() );
		$this->handler->shouldReceive( 'month_panel' )->once()->with( Mockery::type( 'array' ), 7, '2030-01-01', '2030-01-31' )->andReturn(
			array(
				'days' => array(
					'2030-01-02' => array( 'free' => 3, 'slots' => 2 ),
					'2030-01-03' => array( 'free' => 0, 'slots' => 0 ),
				),
				'mine' => array(),
			)
		);
		$this->assertSame( array( '2030-01-02' => 3 ), $this->source->days( '7', '2030-01-01', '2030-01-31' ) );
		$this->assertSame( array(), $this->source->days( '7', '2030-02-31', '2030-03-01' ), 'not a real day' );
		$this->assertSame( array(), $this->source->days( '7', '2030-03-02', '2030-03-01' ), 'a range backwards' );
	}

	public function test_slots_keep_the_free_times_with_their_end(): void {
		$this->calendars->shouldReceive( 'findById' )->with( 7 )->andReturn( self::calendar() );
		$this->handler->shouldReceive( 'get_available_slots' )->once()->with( 7, '2030-01-02', null )->andReturn(
			array(
				array( 'time' => '09:00:00', 'available' => 2 ),
				array( 'time' => '09:30:00', 'available' => 0, 'waitlist_available' => true ),
				array( 'time' => '10:00:00', 'end' => '11:15:00', 'available' => 1 ),
				array( 'time' => '23:50:00', 'available' => 1 ),
			)
		);
		$this->assertSame(
			array(
				array( 'id' => '09:00', 'start' => '09:00', 'end' => '09:30', 'free' => 2 ),
				array( 'id' => '10:00', 'start' => '10:00', 'end' => '11:15', 'free' => 1 ),
			),
			$this->source->slots( '7', '2030-01-02' ),
			'a waitlist-only time and one ending after midnight are left out'
		);
	}

	public function test_slots_of_a_calendar_with_sessions_name_the_session(): void {
		$sessions = json_encode(
			array(
				array( 'id' => 1, 'name' => 'Morning' ),
				array( 'id' => 2, 'name' => 'Room B' ),
				array( 'id' => 3, 'name' => 'Old', 'deleted' => true ),
			)
		);
		$this->calendars->shouldReceive( 'findById' )->with( 7 )->andReturn( self::calendar( array( 'sessions' => $sessions ) ) );
		$this->handler->shouldReceive( 'get_available_slots' )->with( 7, '2030-01-02', 1 )->andReturn( array( array( 'time' => '09:00:00', 'available' => 1 ) ) );
		$this->handler->shouldReceive( 'get_available_slots' )->with( 7, '2030-01-02', 2 )->andReturn( new \WP_Error( 'x', 'y' ) );
		$this->assertSame(
			array( array( 'id' => '09:00.1', 'start' => '09:00', 'end' => '09:30', 'free' => 1, 'label' => 'Morning' ) ),
			$this->source->slots( '7', '2030-01-02' )
		);
	}

	/**
	 * The handler's arguments for the last booking.
	 *
	 * @var array<string, mixed>
	 */
	private array $booked = array();

	/**
	 * Expect one booking through the handler, answering with $result.
	 *
	 * @param mixed $result What process_appointment() answers.
	 */
	private function expectBooking( $result ): void {
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'sanitize_email' )->alias( 'trim' );
		Functions\when( 'wp_unslash' )->returnArg();
		$this->handler->shouldReceive( 'process_appointment' )->once()->andReturnUsing(
			function ( array $data ) use ( $result ) {
				$this->booked = $data;
				return $result;
			}
		);
	}

	public function test_a_booking_goes_through_the_booking_form_path_and_answers_the_receipt(): void {
		$this->calendars->shouldReceive( 'findById' )->with( 7 )->andReturn( self::calendar() );
		$this->expectBooking(
			array(
				'appointment_id'     => 41,
				'confirmation_token' => self::TOKEN,
				'requires_approval'  => false,
				'waitlisted'         => false,
				'receipt_url'        => 'https://example.org/valid/#token=' . self::TOKEN,
			)
		);
		$answer = $this->source->book(
			'7',
			'2030-01-02',
			'09:00.2',
			array( 'name' => 'Maria Silva', 'email' => 'Maria@Example.org', 'document' => '518.178.420-80', 'consent' => true )
		);
		$this->assertSame( array( 'ref' => '41', 'status' => 'confirmed', 'code' => 'https://example.org/valid/#token=' . self::TOKEN ), $answer );
		$this->assertSame( 7, $this->booked['calendar_id'] );
		$this->assertSame( '2030-01-02', $this->booked['appointment_date'] );
		$this->assertSame( '09:00', $this->booked['start_time'] );
		$this->assertSame( 2, $this->booked['session_id'] );
		$this->assertSame( '51817842080', $this->booked['cpf_rf'], 'the document reaches the handler as digits' );
		$this->assertSame( 1, $this->booked['consent_given'] );
		$this->assertArrayNotHasKey( 'user_id', $this->booked, 'an issuer books for nobody signed in' );
	}

	public function test_a_booking_waiting_for_approval_says_so(): void {
		$this->calendars->shouldReceive( 'findById' )->with( 7 )->andReturn( self::calendar() );
		$this->expectBooking( array( 'appointment_id' => 5, 'confirmation_token' => 'tok', 'requires_approval' => true, 'waitlisted' => false, 'receipt_url' => '' ) );
		$this->assertSame( array( 'ref' => '5', 'status' => 'pending', 'code' => 'tok' ), $this->source->book( '7', '2030-01-02', '09:00', array( 'consent' => true ) ) );
		$this->assertSame( 0, $this->booked['session_id'] );
	}

	public function test_a_booking_on_the_waitlist_says_so(): void {
		$this->calendars->shouldReceive( 'findById' )->with( 7 )->andReturn( self::calendar() );
		$this->expectBooking( array( 'appointment_id' => 6, 'requires_approval' => true, 'waitlisted' => true, 'receipt_url' => 'u' ) );
		$this->assertSame( 'waitlist', $this->source->book( '7', '2030-01-02', '09:00', array( 'consent' => true ) )['status'] );
	}

	public function test_the_handlers_refusal_is_answered_as_it_is(): void {
		$this->calendars->shouldReceive( 'findById' )->with( 7 )->andReturn( self::calendar() );
		$refusal = new \WP_Error( 'invalid_cpf_rf', 'CPF/RF must be 7 digits (RF) or 11 digits (CPF).' );
		$this->expectBooking( $refusal );
		$this->assertSame( $refusal, $this->source->book( '7', '2030-01-02', '09:00', array( 'consent' => true, 'document' => '1' ) ) );
	}

	public function test_a_booking_is_refused_before_the_handler_without_consent_or_with_a_bad_slot(): void {
		$this->calendars->shouldReceive( 'findById' )->with( 7 )->andReturn( self::calendar() );
		$this->handler->shouldReceive( 'process_appointment' )->never();
		$this->assertSame( 'consent_required', $this->source->book( '7', '2030-01-02', '09:00', array( 'consent' => 'yes' ) )->get_error_code() );
		foreach ( array( '9:00', '24:00', '09:00.', '09:00.0', '09:00.x', '' ) as $slot ) {
			$this->assertSame( 'ffc_booking_unavailable', $this->source->book( '7', '2030-01-02', $slot, array( 'consent' => true ) )->get_error_code(), $slot );
		}
		$this->assertSame( 'ffc_booking_unavailable', $this->source->book( '7', '2030-13-01', '09:00', array( 'consent' => true ) )->get_error_code() );
	}
}
