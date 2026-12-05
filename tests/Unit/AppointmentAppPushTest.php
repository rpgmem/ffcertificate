<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\AppPush;
use FreeFormCertificate\SelfScheduling\AppointmentAppPush;
use PHPUnit\Framework\TestCase;

/**
 * The personal-calendar notices in the installed app (#3152): the person
 * booked hears of an approval, a cancellation or a promotion, never of what
 * they did themselves.
 *
 * @covers \FreeFormCertificate\SelfScheduling\AppointmentAppPush
 * @covers \FreeFormCertificate\Core\AppPush
 */
class AppointmentAppPushTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_each_event_reaches_the_app_under_the_appointments_switch(): void {
		Functions\when( 'has_action' )->justReturn( 10 );
		$tags = array();
		Actions\expectDone( 'site_pwa_push' )
			->times( 3 )
			->whenHappen(
				function ( $ids, $message, $kind ) use ( &$tags ): void {
					$this->assertSame( array( 7 ), $ids );
					$this->assertSame( AppPush::APPOINTMENT_REMINDER, $kind, 'one switch for the whole area' );
					$tags[] = $message['tag'];
				}
			);

		foreach ( array( 'confirmed', 'cancelled', 'promoted' ) as $event ) {
			$this->assertSame( 1, AppointmentAppPush::notify( array( array( 'user_id' => '7' ) ), $event ) );
		}

		$this->assertSame( array( 'ffc_appointment_reminder-approved', 'ffc_appointment_reminder-cancelled', 'ffc_appointment_reminder-promoted' ), $tags );
	}

	public function test_the_acting_account_and_a_guest_are_left_out_and_a_run_is_one_send(): void {
		Functions\when( 'has_action' )->justReturn( 10 );
		Actions\expectDone( 'site_pwa_push' )
			->once()
			->with( array( 5, 9 ), \Mockery::type( 'array' ), AppPush::APPOINTMENT_REMINDER );

		$rows = array( array( 'user_id' => 1 ), array( 'user_id' => 5 ), array( 'user_id' => 0 ), array(), array( 'user_id' => 9 ), array( 'user_id' => 5 ) );
		$this->assertSame( 2, AppointmentAppPush::notify( $rows, 'cancelled' ) );
	}

	public function test_booking_and_waitlist_events_and_a_site_without_the_app_send_nothing(): void {
		Actions\expectDone( 'site_pwa_push' )->never();

		$this->assertSame( 0, AppointmentAppPush::notify( array( array( 'user_id' => 7 ) ), 'cancelled' ), 'nothing listens' );

		Functions\when( 'has_action' )->justReturn( 10 );
		$this->assertSame( 0, AppointmentAppPush::notify( array( array( 'user_id' => 7 ) ), 'created' ), 'the person just booked it' );
		$this->assertSame( 0, AppointmentAppPush::notify( array( array( 'user_id' => 7 ) ), 'waitlisted' ) );
		$this->assertSame( 0, AppointmentAppPush::notify( array( array( 'user_id' => 1 ) ), 'confirmed' ), 'only the actor' );
	}
}
