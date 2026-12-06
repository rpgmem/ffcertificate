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
		$this->source       = new WaitCastBookingSource( $this->appointments, $this->calendars );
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
}
