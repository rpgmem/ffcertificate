<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\API\UserCalendarFile;

/**
 * The app's "Add to calendar" download (#3160): the files it builds for an
 * appointment and an event booking, the ownership and status gates in
 * front of them, and the nonce bound to the kind and the id.
 *
 * The builders take the rows already read, so the IcsGenerator and the
 * appointment's own .ics are the real ones; the handler's refusals end in
 * a throwing wp_die() stub, so no test reaches its headers or `exit`.
 *
 * @covers \FreeFormCertificate\API\UserCalendarFile
 */
class UserCalendarFileTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'get_bloginfo' )->justReturn( 'Site' );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'America/Sao_Paulo' ) );
		Functions\when( 'home_url' )->justReturn( 'https://example.test' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'absint' )->alias( static fn ( $v ) => abs( (int) $v ) );
		Functions\when( 'wp_parse_url' )->alias( static fn ( $url, $part = -1 ) => parse_url( $url, $part ) );
		Functions\when( 'get_option' )->justReturn( array( 'main_address' => 'Main hall' ) );
	}

	protected function tearDown(): void {
		$_GET = array();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A confirmed appointment of user 100.
	 *
	 * @param array<string, mixed> $over Overrides.
	 * @return array<string, mixed>
	 */
	private function appointment( array $over = array() ): array {
		return $over + array(
			'id'               => 12,
			'user_id'          => '100',
			'calendar_id'      => 3,
			'status'           => 'confirmed',
			'appointment_date' => '2026-12-20',
			'start_time'       => '09:00:00',
			'end_time'         => '09:30:00',
		);
	}

	/**
	 * A booking row as the user's list returns it.
	 *
	 * @param array<string, mixed> $over Overrides.
	 * @return array<string, mixed>
	 */
	private function booking( array $over = array() ): array {
		return $over + array(
			'id'               => 40,
			'status'           => 'active',
			'booking_date'     => '2026-12-21',
			'end_date'         => null,
			'start_time'       => '14:00:00',
			'end_time'         => '16:00:00',
			'description'      => 'Planning meeting',
			'environment_name' => 'Room 2',
			'schedule_name'    => 'Teachers',
		);
	}

	public function test_the_owner_gets_the_confirmed_appointment_with_the_dashboard_uid(): void {
		$ics = UserCalendarFile::appointment_file( $this->appointment(), array( 'title' => 'Library' ), 100 );

		$this->assertIsString( $ics );
		$this->assertStringContainsString( 'UID:ffc-apt-12@example.test', $ics );
		$this->assertStringContainsString( 'DTSTART;TZID=America/Sao_Paulo:20261220T090000', $ics );
		$this->assertStringContainsString( 'DTEND;TZID=America/Sao_Paulo:20261220T093000', $ics );
		$this->assertStringContainsString( 'SUMMARY:Library', $ics );
		$this->assertStringContainsString( 'LOCATION:Main hall', $ics );
	}

	public function test_another_user_or_an_unconfirmed_appointment_gets_nothing(): void {
		$this->assertNull( UserCalendarFile::appointment_file( $this->appointment(), array(), 200 ), 'another user' );
		$this->assertNull( UserCalendarFile::appointment_file( $this->appointment( array( 'status' => 'pending' ) ), array(), 100 ), 'pending' );
		$this->assertNull( UserCalendarFile::appointment_file( $this->appointment( array( 'status' => 'cancelled' ) ), array(), 100 ), 'cancelled' );
		$this->assertNull( UserCalendarFile::appointment_file( $this->appointment(), array(), 0 ), 'signed out' );
	}

	public function test_a_booking_of_the_user_is_published_with_its_place(): void {
		$ics = UserCalendarFile::booking_file( array( $this->booking( array( 'id' => 39 ) ), $this->booking() ), 40 );

		$this->assertIsString( $ics );
		$this->assertStringContainsString( 'METHOD:PUBLISH', $ics );
		$this->assertStringContainsString( 'UID:ffc-booking-40@example.test', $ics );
		$this->assertStringContainsString( 'DTSTART;TZID=America/Sao_Paulo:20261221T140000', $ics );
		$this->assertStringContainsString( 'DTEND;TZID=America/Sao_Paulo:20261221T160000', $ics );
		$this->assertStringContainsString( 'SUMMARY:Planning meeting', $ics );
		$this->assertStringContainsString( 'LOCATION:Room 2', $ics );
	}

	public function test_a_daily_range_repeats_over_its_booked_days(): void {
		$ics = UserCalendarFile::booking_file(
			array(
				$this->booking(
					array(
						'end_date'      => '2026-12-23',
						'time_mode'     => 'daily',
						'skipped_dates' => '["2026-12-22"]',
					)
				),
			),
			40
		);

		$this->assertIsString( $ics );
		$this->assertStringContainsString( 'RRULE:FREQ=DAILY;UNTIL=', $ics );
		$this->assertStringContainsString( 'EXDATE;TZID=America/Sao_Paulo:20261222T140000', $ics );
	}

	public function test_an_all_day_booking_takes_the_whole_day_and_its_place_names_an_untitled_one(): void {
		$ics = UserCalendarFile::booking_file( array( $this->booking( array( 'is_all_day' => 1, 'description' => '' ) ) ), 40 );

		$this->assertIsString( $ics );
		$this->assertStringContainsString( 'DTSTART;TZID=America/Sao_Paulo:20261221T000000', $ics );
		$this->assertStringContainsString( 'DTEND;TZID=America/Sao_Paulo:20261221T235900', $ics );
		$this->assertStringContainsString( 'SUMMARY:Room 2', $ics );
	}

	public function test_a_booking_not_among_the_users_or_cancelled_gets_nothing(): void {
		$this->assertNull( UserCalendarFile::booking_file( array( $this->booking( array( 'id' => 39 ) ) ), 40 ), 'not the user\'s' );
		$this->assertNull( UserCalendarFile::booking_file( array( $this->booking( array( 'status' => 'cancelled' ) ) ), 40 ), 'cancelled' );
		$this->assertNull( UserCalendarFile::build( 'other', 40, 100 ), 'unknown kind' );
		$this->assertNull( UserCalendarFile::build( UserCalendarFile::KIND_BOOKING, 0, 100 ), 'no id' );
	}

	public function test_the_link_carries_a_nonce_bound_to_the_kind_and_the_id(): void {
		Functions\when( 'admin_url' )->alias( static fn ( $path ) => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn ( array $args, string $url ) => $url . '?' . http_build_query( $args ) );
		Functions\expect( 'wp_create_nonce' )->once()->with( 'ffc_user_calendar_ics_booking_40' )->andReturn( 'abc' );

		$this->assertSame(
			'https://example.test/wp-admin/admin-post.php?action=ffc_user_calendar_ics&kind=booking&id=40&_wpnonce=abc',
			UserCalendarFile::url( UserCalendarFile::KIND_BOOKING, 40 )
		);
	}

	public function test_the_handler_refuses_a_nonce_of_another_record_with_403(): void {
		$_GET = array(
			'kind'     => 'appointment',
			'id'       => '12',
			'_wpnonce' => 'nonce-of-booking-12',
		);
		Functions\expect( 'wp_verify_nonce' )->once()->with( 'nonce-of-booking-12', 'ffc_user_calendar_ics_appointment_12' )->andReturn( false );
		Functions\expect( 'get_current_user_id' )->never();
		Functions\when( 'wp_die' )->alias(
			static function ( $message, $title, $args ) {
				throw new \RuntimeException( (string) $args['response'] );
			}
		);

		$this->expectExceptionMessage( '403' );
		UserCalendarFile::handle();
	}

	public function test_the_handler_refuses_an_unknown_kind_before_the_nonce(): void {
		$_GET = array(
			'kind'     => 'call',
			'id'       => '12',
			'_wpnonce' => 'x',
		);
		Functions\expect( 'wp_verify_nonce' )->never();
		Functions\when( 'wp_die' )->alias(
			static function ( $message, $title, $args ) {
				throw new \RuntimeException( (string) $args['response'] );
			}
		);

		$this->expectExceptionMessage( '403' );
		UserCalendarFile::handle();
	}

	public function test_registering_hooks_the_signed_in_admin_post_action_only(): void {
		Functions\expect( 'add_action' )->once()->with( 'admin_post_ffc_user_calendar_ics', array( UserCalendarFile::class, 'handle' ) );

		UserCalendarFile::register();
		$this->addToAssertionCount( 1 );
	}
}
