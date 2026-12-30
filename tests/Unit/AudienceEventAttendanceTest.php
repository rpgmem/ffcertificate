<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Audience\AudienceEventAttendance;
use PHPUnit\Framework\TestCase;

/**
 * Which attendance list a booking of an event in several spaces uses (#3348).
 *
 * @covers \FreeFormCertificate\Audience\AudienceEventAttendance
 */
class AudienceEventAttendanceTest extends TestCase {

	/**
	 * A booking row.
	 *
	 * @param int    $id    Booking ID.
	 * @param int    $group The event's first booking, or 0.
	 * @param string $scope The attendance scope.
	 * @param int    $space The booking's environment.
	 */
	private static function booking( int $id, int $group = 0, string $scope = 'space', int $space = 7 ): object {
		return (object) array(
			'id'               => $id,
			'group_id'         => 0 === $group ? null : (string) $group,
			'attendance_scope' => $scope,
			'environment_id'   => (string) $space,
		);
	}

	public function test_a_booking_alone_keeps_its_own_list(): void {
		$booking = self::booking( 5 );

		$this->assertFalse( AudienceEventAttendance::is_event_wide( $booking ) );
		$this->assertFalse( AudienceEventAttendance::is_follower( $booking ) );
		$this->assertSame( 5, AudienceEventAttendance::list_of( $booking ) );
		$this->assertNull( AudienceEventAttendance::entry_of( $booking ) );
	}

	public function test_an_event_counted_per_space_keeps_one_list_per_space(): void {
		$booking = self::booking( 6, 5, 'space' );

		$this->assertFalse( AudienceEventAttendance::is_event_wide( $booking ) );
		$this->assertFalse( AudienceEventAttendance::is_follower( $booking ) );
		$this->assertSame( 6, AudienceEventAttendance::list_of( $booking ) );
		$this->assertNull( AudienceEventAttendance::entry_of( $booking ) );
	}

	public function test_an_event_scope_without_a_group_is_a_list_of_its_own(): void {
		$booking = self::booking( 6, 0, 'event' );

		$this->assertFalse( AudienceEventAttendance::is_event_wide( $booking ) );
		$this->assertSame( 6, AudienceEventAttendance::list_of( $booking ) );
	}

	public function test_every_space_of_an_event_wide_list_writes_to_the_first_booking(): void {
		$first = self::booking( 5, 5, 'event', 7 );
		$other = self::booking( 6, 5, 'event', 8 );

		$this->assertTrue( AudienceEventAttendance::is_event_wide( $first ) );
		$this->assertFalse( AudienceEventAttendance::is_follower( $first ) );
		$this->assertTrue( AudienceEventAttendance::is_follower( $other ) );
		$this->assertSame( 5, AudienceEventAttendance::list_of( $first ) );
		$this->assertSame( 5, AudienceEventAttendance::list_of( $other ) );
		$this->assertSame( 7, AudienceEventAttendance::entry_of( $first ) );
		$this->assertSame( 8, AudienceEventAttendance::entry_of( $other ) );
	}

	public function test_each_booking_reads_what_its_list_holds(): void {
		$lists = AudienceEventAttendance::lists_of(
			array(
				self::booking( 5, 5, 'event' ),
				self::booking( 6, 5, 'event' ),
				self::booking( 9 ),
				self::booking( 10 ),
			)
		);

		$this->assertSame(
			array(
				5 => 5,
				6 => 5,
				9 => 9,
				10 => 10,
			),
			$lists
		);
		$this->assertSame(
			array(
				5 => 3,
				6 => 3,
				9 => 1,
			),
			AudienceEventAttendance::per_booking(
				$lists,
				array(
					5 => 3,
					9 => 1,
				)
			)
		);
	}
}
